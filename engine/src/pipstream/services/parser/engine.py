"""Rule-based signal parser (no LLM/ML, per Telegram API terms).

Pipeline for one post:
  normalise -> ignore patterns -> prefilter -> per-channel templates -> classify
  (open / follow-up / options / info / noise) -> extract -> validate -> confidence.

Every channel has a ParserProfile (stored in `parser_profiles.config`, editable from the
Core API "parse preview" endpoint). Profiles add aliases, words and exact regex templates
on top of the generic extractor below.
"""
from __future__ import annotations

import re
from dataclasses import dataclass, field
from functools import cached_property
from importlib import resources
from pathlib import Path

import yaml
from pydantic import field_validator, BaseModel, Field

from ...common.events import EntrySpec, OptionsSpec, ParsedSignal, SignalRejected, SignalSource

NUM = r"\d+(?:\.\d+)?"


# --------------------------------------------------------------------------- catalog

class SymbolInfo(BaseModel):
    kind: str
    pip: float
    point: float
    contract_size: float = 1.0
    aliases: list[str] = Field(default_factory=list)


class SymbolCatalog:
    def __init__(self, symbols: dict[str, SymbolInfo]):
        self.symbols = symbols

    @classmethod
    def load(cls, path: str | None = None) -> "SymbolCatalog":
        if path:
            data = yaml.safe_load(Path(path).read_text())
        else:
            data = yaml.safe_load(resources.files("pipstream.services.parser")
                                  .joinpath("default_symbols.yaml").read_text())
        return cls({k: SymbolInfo(**v) for k, v in data["symbols"].items()})

    def info(self, symbol: str) -> SymbolInfo | None:
        return self.symbols.get(symbol)

    def alias_map(self, extra: dict[str, str] | None = None) -> dict[str, str]:
        m: dict[str, str] = {}
        for canon, info in self.symbols.items():
            m[canon] = canon
            for a in info.aliases:
                m[a.upper()] = canon
        for a, canon in (extra or {}).items():
            m[a.upper()] = canon.upper()
        return m


# --------------------------------------------------------------------------- profile

class ParserTemplate(BaseModel):
    """Exact regex for a channel's house format. Named groups used:
    symbol, side, entry, entry_from, entry_to, sl, tp1..tp6."""
    name: str
    pattern: str


class ParserProfile(BaseModel):
    id: str = "default"
    version: int = 1
    min_confidence: float = 0.8
    require_sl: bool = False
    symbol_aliases: dict[str, str] = Field(default_factory=dict)
    ignore_patterns: list[str] = Field(default_factory=list)
    templates: list[ParserTemplate] = Field(default_factory=list)
    buy_words: list[str] = Field(default_factory=lambda: ["BUY", "LONG"])
    sell_words: list[str] = Field(default_factory=lambda: ["SELL", "SHORT"])
    followups_without_reply: bool = False  # trust "move SL to BE" posted without a reply
    read_photos: bool = True  # read signals posted as pictures (OCR)
    photo_min_confidence: float | None = None  # how clearly a picture must read; None = PS_OCR_MIN_CONFIDENCE
    max_text_len: int = 600
    # the channel's own words, on top of the built-in ones (matched as whole words, any case)
    partial_words: list[str] = Field(default_factory=list)    # close half ("bank some", "pay yourself")
    breakeven_words: list[str] = Field(default_factory=list)  # SL to entry ("protect the trade")
    close_words: list[str] = Field(default_factory=list)      # close everything ("we're out")
    # pip size per symbol when the channel counts differently, e.g. {"XAUUSD": 1.0} for "$1 = 1 pip"
    pip_sizes: dict[str, float] = Field(default_factory=dict)

    @field_validator("pip_sizes", mode="before")
    @classmethod
    def _empty_list_is_empty_map(cls, v):
        # PHP stores an empty map as [] (json_encode of array()); treat it, and null, as none
        return {} if v in ([], None, "") else v

    @field_validator("partial_words", "breakeven_words", "close_words", mode="before")
    @classmethod
    def _null_list(cls, v):
        return [] if v is None else v


@dataclass
class ParseResult:
    signal: ParsedSignal | None = None
    rejected: SignalRejected | None = None
    issues: list[str] = field(default_factory=list)


# --------------------------------------------------------------------------- helpers

_EMOJI_OR_SYMBOLS = re.compile(r"[^\w\s.,:;/@%$&|\-+()=~#'\n]")


def normalise(text: str) -> str:
    t = text.upper()
    t = t.replace("–", "-").replace("—", "-").replace("−", "-")
    t = re.sub(r"(?<=\d),(?=\d{3}\b)", "", t)          # 2,348.50 -> 2348.50
    t = _EMOJI_OR_SYMBOLS.sub(" ", t)
    t = re.sub(r"\b([A-Z]{3})\s*/\s*([A-Z]{3})\b", r"\1\2", t)  # XAU/USD -> XAUUSD
    t = re.sub(r"\b(BUY|SELL)[_\-]?(LIMIT|STOP)\b", r"\1 \2", t)  # BUYSTOP / SELL_LIMIT (EA output) -> BUY STOP
    t = re.sub(r"\((?:SL|S/L|TP|T/P|EP|ENTRY)\)", " ", t)  # "Stop Loss (SL) : 1.0880" -> "Stop Loss : 1.0880"
    t = re.sub(r"[ \t]+", " ", t)
    return t.strip()


def _expand_shorthand(a: float, b_str: str) -> float:
    """'2348-50' -> 2350 (second bound written with only the last digits)."""
    b = float(b_str)
    if b < a / 10 and "." not in b_str:
        a_int = str(int(a))
        if len(b_str) < len(a_int):
            return float(a_int[: len(a_int) - len(b_str)] + b_str)
    return b


_FOLLOW_BE = re.compile(r"\b(?:MOVE|SET|PUT|SHIFT)?\s*(?:SL|S/L|STOP\s*LOSS|STOPLOSS)\s*(?:TO|AT|@)?\s*"
                        r"(?:ENTRY|BE|B/E|BREAK\s*EVEN|BREAKEVEN|COST)\b|\bBREAK\s*EVEN\b|\bBREAKEVEN\b"
                        r"|\b(?:MOVE|SET|PUT|SHIFT)\s*(?:IT\s*)?(?:TO|AT)\s*(?:ENTRY|COST)\b"
                        r"|\b(?:MOVE|SET|PUT|SHIFT)\s*(?:IT\s*)?(?:TO|AT)?\s*(?:BE|B/E)\b"
                        r"|\bBE\s*\+|\bRISK\s*FREE\b")
# "BE+": entry plus a small buffer in profit (the account's be_plus_pips)
_BE_PLUS = re.compile(r"\b(?:BE|B/E|BREAK\s*EVEN|BREAKEVEN|ENTRY)\s*\+")
# who a channel talks to in the middle of an instruction: "Adjust your SL Ledgers to 4120"
_WHO = r"(?:(?:LEDGERS?|GUYS|FAM|TEAM|TRADERS|EVERYONE)\s+)?"
_OF = r"(?:YOUR|THE|OUR|THEIR)?\s*"
_FOLLOW_NEW_SL = re.compile(rf"\b(?:(?:MOVE|SET|NEW|ADJUST|CHANGE|TRAIL|UPDATE)\s*{_OF}(?:SL|S/L|STOP\s*LOSS)\s*{_WHO}(?:TO|AT|@|:)?"
                            rf"|(?:SL|S/L|STOP\s*LOSS)\s+(?:NOW\s+)?(?:TO|@)|\bSTOPS?\s*LOSS\s+IS(?:\s+NOW)?)\s*({NUM})")
# "Change TP3 to 2680": the 3 is the target's index, not the price
_FOLLOW_NEW_TP = re.compile(rf"\b(?:NEW|MOVE|SET|ADJUST|CHANGE|UPDATE)\s*{_OF}(?:TP|T/P|TAKE\s*PROFIT)\s*([1-6](?![\d.]))?\s*{_WHO}(?:TO\s+BE|TO|AT|@|:)?\s*({NUM})(?!\d|\s*(?:TO|AT|@)\b)")
# a whole post that is just a new level: "SL -> 4930" (the arrow is stripped to "-"), "TP3 to 4997".
# A TP needs "to" or a dash, so a "TP1 4318 ✅" result post is not read as a change.
_BARE_NEW_SL = re.compile(rf"^(?:SL|S/L|STOP\s*LOSS)\s*(?:-|TO|:|=|@)?\s*(?:TO\s*)?({NUM})$")
_BARE_NEW_TP = re.compile(rf"^(?:TP|T/P)\s*([1-6])?\s*(?:-|TO)\s*({NUM})$")
_FOLLOW_PARTIAL = re.compile(rf"\b(?:CLOSE|TAKE|SECURE|LOCK(?:\s*IN)?|BOOK|BANK)\s*(?:{_OF}(?:(?:AN)?OTHER\s+|REMAINING\s+)?(HALF|PARTIALS?)|({NUM})\s*%)")
# an instruction to close, not the word in passing ("the trades close at TP2"): close/exit followed
# by what to close or "now", or a line that starts with it
_FOLLOW_CLOSE = re.compile(r"\b(?:CLOSE|EXIT)\s+(?:ALL|NOW|FULL|TRADES?|IT|POSITIONS?|EARLY|YOUR|EVERYTHING|"
                           r"(?:THE|THIS|OUR)\s+(?:TRADES?|POSITIONS?|RUNNERS?|ORDERS?)|RUNNERS?|REMAINING|OUT|HERE|MANUALLY)\b"
                           r"|(?:^|\n|[.!✅🔥]\s*)(?:CLOSE|EXIT)\b(?!\s+(?:AT|TO|ABOVE|BELOW|NEAR|AROUND)\b)"
                           r"|\bCUT\s*-?\s*LOSS(?:ES)?\b|\bJUST\s+CLOSE\b|\bCLOE\s+NOW\b|\bSET\s*UP\s+(?:HAS\s+)?FAILED\b")
# "Cutloss ledgers": a stop called by the channel itself. Followed without a reply too when the post is
# short enough to be nothing else (it goes to the channel's latest open signal).
_CUTLOSS = re.compile(r"\bCUT\s*-?\s*LOSS\b")
_CUTLOSS_MAX_LEN = 60
# "If price breaks the 5min FVG you can close": a plan for later, not an order to close now
_CONDITIONAL = re.compile(r"\b(?:IF|ONCE|WHEN|UNLESS|IN\s+CASE)\s+(?:THE\s+|THIS\s+)?(?:PRICE|MARKET|GOLD|XAUUSD|CANDLE|IT)\b"
                          r"|\bIF\s+(?:YOU\s*'?\s*(?:RE|ARE)|YOUR)\s+(?:TOO\s+)?(?:IMPATIENT|SCARED)\b")
_FOLLOW_CANCEL = re.compile(r"\b(?:CANCEL+|DELETE|REMOVE)\s+(?:THE\s+|ALL\s+|OUR\s+|THIS\s+|THAT\s+|YOUR\s+)*"
                            r"(?:PENDING|(?:BUY\s+|SELL\s+)?(?:LIMITS?|STOPS?\b(?!\s*LOSS))|ORDERS?|ENTR(?:Y|IES)|SIGNAL|SETUP)"
                            r"|\b(?:ORDERS?|SIGNAL|SETUP|LIMITS?|PENDING)\s+(?:IS\s+|HAS\s+BEEN\s+)?CANCEL+ED\b"
                            r"|\bPENDING\b.*\bCANCEL")
# common typos of the direction words ("SEL GOLD NOW", "SLL GOLD"); never "SL" (stop loss)
_SIDE_TYPOS = {"buy": ["BUUY", "BUYY", "BYU", "LONGING", "BUYING"], "sell": ["SEL", "SLL", "SELLL", "SEEL", "SHORTING", "SELLING"]}
# "USE 0.05", "LOT 0.02", "LOTS: 0.1": the lot size the channel asks for
_LOT_USE = re.compile(rf"\b(?:USE|LOTS?|LOT\s*SIZE|VOLUME)\s*[:=]?\s*({NUM})\s*(?:LOTS?\b)?|(?<![\d.])({NUM})\s*LOTS?\b")
# a bare "PROFITS" / "TAKE PROFITS" post: bank the trade
_N_POSITIONS = re.compile(r"\b(\d{1,2})\s*(?:X\s*)?(?:POSITIONS?|TRADES?|ENTRIES|ORDERS?)\b")
_PROFITS_ONLY = re.compile(r"^\W*(?:(?:TAKE|BOOK|SECURE|CLOSE)\s+(?:THE\s+|ALL\s+|YOUR\s+)*)?PROFIT[SA]?\W*$")
_PROFIT_ONLY = re.compile(r"\b(?:PROFIT(?:ABLE|ING)?\s+(?:POSITIONS?|TRADES?|ORDERS?)|(?:POSITIONS?|TRADES?)\s+(?:IN|ON)\s+PROFITS?"
                          r"|(?:POSITIONS?|TRADES?)\s+THAT\s+ARE\s+(?:IN\s+)?PROFIT|GREEN\s+(?:POSITIONS?|TRADES?))\b")
_ALL_SIGNALS = re.compile(r"\b(?:CLOSE|EXIT)\s+(?:ALL|EVERYTHING)\b")
_INFO = re.compile(r"\b(HIT|SMASHED|RUNNING|BOOKED|SECURED|CONGRATS|CONGRATULATIONS|RESULTS?|REPORT)\b"
                   r"|\+\s*\d+\s*PIPS?\b|\bON\s+SIGHT\b")
_OPTIONS_DIR = re.compile(r"\b(RISE|FALL|CALL|PUT|HIGHER|LOWER)\b")
_OPTIONS_DUR = re.compile(rf"\b({NUM})\s*(TICKS?|T|SECONDS?|SECS?|S|MINUTES?|MINS?|M|HOURS?|H|DAYS?|D)\b")
_STAKE = re.compile(rf"(?:STAKE|AMOUNT|RISK)\s*[:=]?\s*\$?\s*({NUM})|\$\s*({NUM})")
_SL = re.compile(rf"(?:\b(?:SL|S/L|STOP\s*LOSS|STOPLOSS)|(?<!BUY )(?<!SELL )\bSTOP)\s*[:=@-]?\s*({NUM})\s*(PIPS?)?")
# "TP1: x", "TP 2: x", "TP 1 ➜ x" (arrow stripped to a space), "TP 3 - x" carry an index;
# "TP 2360" does not (the digit is the start of the price).
_TP = re.compile(rf"\b(?:TP|T/P|TAKE\s*PROFIT|TARGETS?)(?:\d|\s+\d(?=\s*[:=).]\s|\s*-?\s+\d))?\s*[:=@-]?\s*"
                 rf"((?:{NUM})(?:\s*(?:/|,|\||&|AND|-)\s*{NUM})*)\s*(PIPS?)?")
# "TP: Open" / "TP3 - open": a leg with no target (a runner)
_TP_OPEN = re.compile(r"\b(?:TP|T/P|TAKE\s*PROFIT|TARGET)\s*\d?\s*[:=@-]?\s*OPEN\b")
# what may stand next to symbol + direction in a "XAUUSD BUY NOW" post (levels follow later)
_HEAD_FILLER = re.compile(rf"\b(?:NOW|MARKET|CMP|ASAP|INSTANT|INSTANTLY|IMMEDIATELY|EXECUTION|EXECUTE|ORDER|ENTER|"
                          rf"ENTRY|PRICE|AT|SIGNAL|ALERT|NEW|TRADE|AGAIN|HIGH\s+RISK|SCALP(?:ING)?)\b|@|{NUM}")
_ENTRY_KW = re.compile(rf"\b(?:ENTRY|ENTER|OPEN|PRICE|ZONE)\s*(?:PRICE|ZONE|AT|POINT|LEVEL)?\s*[:=@]?\s*\(?\s*({NUM})"
                       rf"(?:\s*(?:-|/|~|TO)\s*({NUM}))?")


# what brokers add to symbol names: XAUUSDm (Exness), EURUSD.pro, GBPUSD-ECN, US30.cash, XAUUSD#, NAS100+
_BROKER_SUFFIX = r"(?:M|MICRO|MINI|PRO|ECN|RAW|STD|CASH|[.\-_#+][A-Z]{0,5})?"


class SignalParser:
    def __init__(self, catalog: SymbolCatalog):
        self.catalog = catalog

    # ---------------------------------------------------------------- public
    def parse(self, text: str, *, channel_id: str, source: SignalSource,
              profile: ParserProfile | None = None) -> ParseResult:
        profile = profile or ParserProfile()
        norm = normalise(text)
        lots = None
        if lm := _LOT_USE.search(norm):
            try:
                lv = float(lm.group(1) or lm.group(2))
                lots = lv if 0 < lv <= 100 else None
            except ValueError:
                lots = None
            if lots:
                norm = (norm[:lm.start()] + " " + norm[lm.end():]).strip()
        n_pos = None
        if (pm := _N_POSITIONS.search(norm)) and 1 <= int(pm.group(1)) <= 10:
            n_pos = int(pm.group(1))
            norm = (norm[:pm.start()] + " " + norm[pm.end():]).strip()

        def reject(reason: str, conf: float = 0.0, issues: list[str] | None = None) -> ParseResult:
            return ParseResult(rejected=SignalRejected(channel_id=channel_id, source=source, reason=reason,
                                                       confidence=round(conf, 3), raw_text=text),
                               issues=issues or [])

        if not norm:
            return reject("empty")
        for pat in profile.ignore_patterns:
            if re.search(pat, norm, re.I):
                return reject("ignored_pattern")

        aliases = self.catalog.alias_map(profile.symbol_aliases)
        symbols = self._find_symbols(norm, aliases)
        sides = self._find_sides(norm, profile)
        has_num = bool(re.search(r"\d", norm))
        fw = self._followup_words(norm, profile)
        followup_word = bool(fw["be"] or fw["close"] or fw["partial"] or fw["cancel"] or _FOLLOW_NEW_SL.search(norm)
                             or _FOLLOW_NEW_TP.search(norm) or _BARE_NEW_SL.match(norm) or _BARE_NEW_TP.match(norm))

        # "XAUUSD 🟢 4310 SL 4300 TP 4320": no direction word (it was an emoji or an arrow), but the
        # levels say it: a stop below the entry and a target above is a buy. Only when they agree.
        side_from_levels = None
        if not sides and len(symbols) == 1 and not followup_word and not _INFO.search(norm):
            side_from_levels = self._side_from_levels(norm, aliases)
            if side_from_levels:
                sides = [side_from_levels[0]]
                norm = side_from_levels[1]

        # "XAUUSD BUY NOW": symbol and direction only; SL/TP come in a later post
        if (len(symbols) == 1 and sides and len(set(sides)) == 1 and not followup_word
                and self._is_head(norm, aliases, profile)):
            sig = self._head(norm, text, channel_id, source, profile, symbols[0], sides[0])
            return self._finish(sig, ["levels_to_follow"], profile, reject, lots, n_pos)

        # fast prefilter: needs (direction + number) or a follow-up phrase
        if not ((sides and has_num) or followup_word or (_OPTIONS_DIR.search(norm) and has_num)):
            return reject("info_update" if _INFO.search(norm) else "levels_only" if self._bare_levels(norm) else "noise_prefilter")

        # 1) channel templates (exact house formats)
        for tpl in profile.templates:
            m = re.search(tpl.pattern, norm, re.I | re.S)
            if m:
                res = self._from_template(m, tpl.name, norm, text, channel_id, source, profile, aliases)
                if res:
                    return self._finish(res[0], res[1], profile, reject, lots, n_pos)

        has_levels = bool(_SL.search(norm) or _TP.search(norm))
        # 2) a new trade wins over follow-up words ("... close at TP")
        if sides and symbols and (has_levels or not followup_word):
            if len(set(sides)) > 1:
                return reject("conflicting_sides", 0.2)
            sig, issues = self._extract_open(norm, text, channel_id, source, profile, symbols, sides[0])
            if side_from_levels:
                issues.append("side_from_levels")
                sig.confidence = round(max(sig.confidence - 0.05, 0.0), 3)
            return self._finish(sig, issues, profile, reject, lots, n_pos)

        # 3) follow-ups (modify / close) for an earlier signal
        if followup_word:
            if fw["close"] and not (fw["partial"] or fw["be"] or fw["cancel"]) and _CONDITIONAL.search(norm):
                return reject("conditional_close", 0.5)
            sig, issues = self._extract_followup(norm, text, channel_id, source, profile, symbols, fw)
            if sig:
                return self._finish(sig, issues, profile, reject, lots, n_pos)

        # 4) Deriv-style options
        if _OPTIONS_DIR.search(norm) and _OPTIONS_DUR.search(norm):
            sig, issues = self._extract_options(norm, text, channel_id, source, profile, symbols)
            if sig:
                return self._finish(sig, issues, profile, reject, lots, n_pos)

        if _INFO.search(norm):
            return reject("info_update")
        if sides and not symbols:
            return reject("no_symbol", 0.3)
        return reject("unclassified", 0.1)

    # ---------------------------------------------------------------- signals in pieces
    @staticmethod
    def _bare_levels(norm: str) -> bool:
        """One stop loss, at least one target, maybe an entry price, and not a single other word."""
        if len(_SL.findall(norm)) != 1 or not (_TP.search(norm) or _TP_OPEN.search(norm)):
            return False
        rest = norm
        for pat in (_TP_OPEN, _TP, _SL, _ENTRY_KW):
            rest = pat.sub(" ", rest)
        return not re.search(r"\w", rest)

    def levels_only(self, text: str) -> bool:
        """ "SL 3750.5 / TP1 3762.5 / TP2 3766.5": the levels of a "BUY NOW" posted just before."""
        return self._bare_levels(normalise(text))

    def complete(self, text: str, symbol: str, side: str, *, channel_id: str, source: SignalSource,
                 profile: ParserProfile | None = None) -> ParseResult:
        """Read a levels-only post as the full alert of the "BUY NOW" it belongs to."""
        profile = profile or ParserProfile()
        word = (profile.buy_words if side == "buy" else profile.sell_words)[0]
        res = self.parse(f"{symbol} {word}\n{text}", channel_id=channel_id, source=source, profile=profile)
        for x in (res.signal, res.rejected):
            if x is not None:
                x.raw_text = text
        return res

    # ---------------------------------------------------------------- finish
    def _finish(self, sig: ParsedSignal, issues: list[str], profile: ParserProfile, reject, lots=None, n_pos=None) -> ParseResult:
        if lots and sig.kind == "open":
            sig.lots = lots
        if n_pos and sig.kind == "open":
            sig.positions = n_pos
        if "missing_sl" in issues and profile.require_sl:
            return reject("missing_sl", sig.confidence, issues)
        if sig.confidence < profile.min_confidence:
            return reject("low_confidence:" + ",".join(issues), sig.confidence, issues)
        return ParseResult(signal=sig, issues=issues)

    # ---------------------------------------------------------------- finders
    @staticmethod
    def _find_symbols(norm: str, aliases: dict[str, str]) -> list[str]:
        found: list[tuple[int, str]] = []
        taken: list[tuple[int, int]] = []
        for alias in sorted(aliases, key=len, reverse=True):
            pat = r"(?<![A-Z0-9_])" + re.escape(alias).replace(r"\ ", r"\s*") + \
                (_BROKER_SUFFIX if len(alias) >= 4 and " " not in alias else "") + r"(?![A-Z0-9_])"
            for m in re.finditer(pat, norm):
                if any(m.start() < e and m.end() > s for s, e in taken):
                    continue
                taken.append((m.start(), m.end()))
                found.append((m.start(), aliases[alias]))
        out: list[str] = []
        for _, canon in sorted(found):
            if canon not in out:
                out.append(canon)
        return out

    @staticmethod
    def _find_sides(norm: str, profile: ParserProfile) -> list[str]:
        out: list[tuple[int, str]] = []
        for side, words in (("buy", [*profile.buy_words, *_SIDE_TYPOS["buy"]]),
                            ("sell", [*profile.sell_words, *_SIDE_TYPOS["sell"]])):
            for w in dict.fromkeys(words):
                for m in re.finditer(rf"(?<![A-Z]){re.escape(w.upper())}(?![A-Z])", norm):
                    out.append((m.start(), side))
        return [s for _, s in sorted(out)]

    @staticmethod
    def _phrase(norm: str, words: list[str]) -> bool:
        for w in words:
            w = normalise(w)
            if w and re.search(r"(?<![A-Z0-9])" + re.escape(w).replace(r"\ ", r"\s+") + r"(?![A-Z0-9])", norm):
                return True
        return False

    def _followup_words(self, norm: str, profile: ParserProfile) -> dict:
        return {"partial": _FOLLOW_PARTIAL.search(norm) or self._phrase(norm, profile.partial_words),
                "be": bool(_FOLLOW_BE.search(norm)) or self._phrase(norm, profile.breakeven_words),
                "close": bool(_FOLLOW_CLOSE.search(norm) or _PROFITS_ONLY.search(norm)) or self._phrase(norm, profile.close_words),
                "cancel": bool(_FOLLOW_CANCEL.search(norm))}

    @staticmethod
    def _side_from_levels(norm: str, aliases: dict[str, str]) -> tuple[str, str] | None:
        """(side, the post with that side written after the symbol) when the post has a symbol, an
        entry price, an SL and a TP as prices and SL < entry < TP (buy) or TP < entry < SL (sell)."""
        sl_m, tp_m = _SL.search(norm), _TP.search(norm)
        if not sl_m or not tp_m or sl_m.group(2) or tp_m.group(2):
            return None  # pips say nothing about the direction
        sym = None
        for alias in sorted(aliases, key=len, reverse=True):
            m = re.search(r"(?<![A-Z0-9_])" + re.escape(alias).replace(r"\ ", r"\s*") +
                          (_BROKER_SUFFIX if len(alias) >= 4 and " " not in alias else "") + r"(?![A-Z0-9_])", norm)
            if m and (sym is None or m.start() < sym.start()):
                sym = m
        if sym is None:
            return None
        first_level = min(sl_m.start(), tp_m.start())
        em = _ENTRY_KW.search(norm)
        if em and em.start() < first_level:
            entry = float(em.group(1))
        else:
            nm = re.search(NUM, norm[sym.end():first_level]) if sym.end() < first_level else None
            if nm is None:
                return None
            entry = float(nm.group(0))
        sl = float(sl_m.group(1))
        tps = [float(n) for t in _TP.finditer(norm) for n in re.findall(NUM, t.group(1))]
        if not tps or entry <= 0 or any(abs(v - entry) / entry > 0.2 for v in [sl, *tps]):
            return None
        if sl < entry and all(t > entry for t in tps):
            side = "buy"
        elif sl > entry and all(t < entry for t in tps):
            side = "sell"
        else:
            return None
        return side, norm[:sym.end()] + " " + side.upper() + norm[sym.end():]

    @staticmethod
    def _is_head(norm: str, aliases: dict[str, str], profile: ParserProfile) -> bool:
        """Only a symbol, a direction, "now"-type words and at most one price: no levels at all."""
        if _SL.search(norm) or _TP.search(norm) or _TP_OPEN.search(norm) or _OPTIONS_DUR.search(norm):
            return False
        if len(re.findall(NUM, norm)) > 1:
            return False
        rest = norm
        for word in sorted([*aliases, *profile.buy_words, *profile.sell_words, *_SIDE_TYPOS["buy"], *_SIDE_TYPOS["sell"]],
                           key=len, reverse=True):
            rest = re.sub(r"(?<![A-Z0-9_])" + re.escape(word.upper()).replace(r"\ ", r"\s*") + r"(?![A-Z0-9_])", " ", rest)
        rest = _HEAD_FILLER.sub(" ", rest)
        return not re.sub(r"[\s.,:;/|\-+()=~#'&$%]", "", rest)

    def _pip(self, symbol: str, profile: ParserProfile) -> tuple[float, float | None]:
        """(pip size to use, the channel's own size when it differs from the catalog)."""
        info = self.catalog.info(symbol)
        own = profile.pip_sizes.get(symbol) or {k.upper(): v for k, v in profile.pip_sizes.items()}.get(symbol)
        if own:
            return float(own), float(own)
        return (info.pip if info else 0.0001), None

    def _head(self, norm, text, channel_id, source, profile, symbol, side) -> ParsedSignal:
        m = re.search(NUM, norm)
        entry = EntrySpec(type="market", price=float(m.group(0)) if m else None)
        return ParsedSignal(channel_id=channel_id, source=source, kind="open", symbol=symbol, side=side, entry=entry,
                            levels_pending=True, pip=self._pip(symbol, profile)[1], confidence=0.9,
                            parser_profile=profile.id, raw_text=text)

    # ---------------------------------------------------------------- open
    def _extract_open(self, norm, text, channel_id, source, profile, symbols, side):
        issues: list[str] = []
        conf = 1.0
        symbol = symbols[0]
        if len(symbols) > 1:
            issues.append("multiple_symbols")
            conf -= 0.5
        pip, own_pip = self._pip(symbol, profile)

        entry = self._entry(norm, profile, side)
        ref = entry.reference_price()
        if entry.type == "market" and ref is None:
            issues.append("no_entry_price")
            conf -= 0.05

        sl, sl_pips = None, None
        m = _SL.search(norm)
        if m and re.match(r"\s*[=*#]\s*\d", norm[m.end(1):]):
            # a garbled stop ("SL : 374=38"): never guess a number from it
            issues.append("sl_unreadable")
            conf -= 0.5
        elif m:
            sl, sl_pips, flag = self._level(float(m.group(1)), bool(m.group(2)), ref, side, pip, is_sl=True)
            if flag:
                issues.append(flag)
                conf -= 0.1
        else:
            issues.append("missing_sl")
            conf -= 0.25

        tps: list[float] = []
        tp_pips: list[float] = []
        runner = bool(_TP_OPEN.search(norm))
        for tm in _TP.finditer(_TP_OPEN.sub(" ", norm)):  # "TP3: OPEN" is a runner, not 3 pips
            for n in re.findall(NUM, tm.group(1)):
                v, vp, flag = self._level(float(n), bool(tm.group(2)), ref, side, pip, is_sl=False)
                if v is not None and v not in tps:
                    tps.append(v)
                if vp is not None:
                    tp_pips.append(vp)
                if flag and flag not in issues:
                    issues.append(flag)
                    conf -= 0.05
        if not tps and not tp_pips and not runner:
            issues.append("missing_tp")
            conf -= 0.1

        conf -= self._validate_levels(side, ref, sl, tps, issues)
        if len(text) > profile.max_text_len:
            issues.append("long_text")
            conf -= 0.15

        sig = ParsedSignal(channel_id=channel_id, source=source, kind="open", symbol=symbol, side=side,
                           entry=entry, sl=sl, tps=tps, sl_pips=sl_pips, tp_pips=tp_pips, runner=runner, pip=own_pip,
                           confidence=round(max(conf, 0.0), 3), parser_profile=profile.id, raw_text=text)
        return sig, issues

    def _entry(self, norm: str, profile: ParserProfile, side: str) -> EntrySpec:
        m = _ENTRY_KW.search(norm)
        if m:
            a = float(m.group(1))
            # "ORDER TYPE: SELL LIMIT XAUUSD / PRICE @4065-4068": an order at the first price of the zone
            words = "|".join(re.escape(w.upper()) for w in (profile.buy_words if side == "buy" else profile.sell_words))
            if order := re.search(rf"(?<![A-Z])(?:{words})\s+(LIMIT|STOP)\b(?!\s*LOSS)", norm):
                return EntrySpec(type=order.group(1).lower(), price=a)
            if m.group(2):
                return EntrySpec(type="range", **{"from": a, "to": _expand_shorthand(a, m.group(2))})
            return EntrySpec(type="market", price=a)
        words = [*(profile.buy_words if side == "buy" else profile.sell_words), *_SIDE_TYPOS[side]]
        alt = "|".join(re.escape(w.upper()) for w in sorted(set(words), key=len, reverse=True))
        kinds = r"LIMIT|STOP|NOW|MARKET|CE|CMP"
        # "BUY LIMIT GOLD 2640", "SELL GOLD CMP 2661", "SELL GOLD NOW 2660", "Buy gold around 2650"
        m = re.search(rf"(?<![A-Z])(?:{alt})(?![A-Z])\s*({kinds})?\s*(?:[A-Z][A-Z0-9_.\-#+]*\s+)?({kinds})?\s*"
                      rf"(?:@|AT|FROM|:|AROUND|NEAR|ABOUT|ZONE)?\s*[:@]?\s*({NUM})(?:\s*(?:-|/|~|TO)\s*({NUM}))?", norm)
        # avoid picking the SL/TP number when the price is missing ("BUY GOLD SL 2340")
        if m:
            between = norm[m.start():m.start(3)]
            if re.search(r"\b(SL|TP|STOP\s*LOSS|TAKE)\b", between):
                m = None
        if not m:
            # "XAUUSD 2650 BUY": the price written before the direction
            pm = re.search(rf"(?<![\w.])({NUM})\s+(?:{alt})(?![A-Z])", norm)
            if pm and not re.search(r"\b(SL|TP|STOP|LOSS|PROFIT|TARGETS?|PIPS?)\W*$", norm[max(0, pm.start() - 14):pm.start()]):
                return EntrySpec(type="market", price=float(pm.group(1)))
            return EntrySpec(type="market")
        kind = (m.group(1) or m.group(2) or "").strip()
        a = float(m.group(3))
        if m.group(4):
            return EntrySpec(type="range", **{"from": a, "to": _expand_shorthand(a, m.group(4))})
        if kind in ("LIMIT", "STOP"):
            return EntrySpec(type=kind.lower(), price=a)
        return EntrySpec(type="market", price=a)

    @staticmethod
    def _level(v: float, explicit_pips: bool, ref: float | None, side: str, pip: float, *, is_sl: bool):
        """Return (price, pips, issue). Converts pip distances to prices when anchored."""
        looks_like_pips = explicit_pips or (ref is not None and abs(v - ref) / ref > 0.5)
        if not looks_like_pips:
            return v, None, None
        flag = None if explicit_pips else "implicit_pips"
        if ref is None:
            return None, v, flag
        sign = -1 if (side == "buy") == is_sl else 1
        return round(ref + sign * v * pip, 6), None, flag

    @staticmethod
    def _validate_levels(side, ref, sl, tps, issues) -> float:
        penalty = 0.0
        anchor = ref
        if anchor is None and sl is not None and tps:
            anchor = None  # can still compare sl vs tp
            if (side == "buy" and sl >= tps[0]) or (side == "sell" and sl <= tps[0]):
                issues.append("sl_tp_inverted")
                penalty += 0.6
            return penalty
        if anchor is None:
            return 0.0
        if sl is not None and ((side == "buy" and sl >= anchor) or (side == "sell" and sl <= anchor)):
            issues.append("sl_wrong_side")
            penalty += 0.6
        elif sl is not None and tps and abs(sl - anchor) > max(0.01 * anchor, 3 * min(abs(t - anchor) for t in tps)):
            # "SELL 4126, SL 4233": one mistyped digit. A stop more than 1% away and over three times as
            # far as the first target is not a plan anyone trades; never risk an account on it.
            issues.append("sl_too_far")
            penalty += 0.6
        bad_tp = [t for t in tps if (side == "buy" and t <= anchor) or (side == "sell" and t >= anchor)]
        if bad_tp:
            issues.append("tp_wrong_side")
            penalty += 0.4
        return penalty

    # ---------------------------------------------------------------- follow-ups
    def _extract_followup(self, norm, text, channel_id, source, profile, symbols, fw=None):
        fw = fw or self._followup_words(norm, profile)
        issues: list[str] = []
        # not a reply: trusted when the channel is set so, or the post names the market ("close all gold
        # trades now" goes to the latest gold signal); a bare "close all" or "move SL to BE" is not
        named = bool(symbols)
        cut = bool(_CUTLOSS.search(norm)) and len(norm) <= _CUTLOSS_MAX_LEN
        conf = 0.95 if source.reply_to_id else (0.85 if profile.followups_without_reply or named or cut else 0.6)
        if not source.reply_to_id:
            issues.append("no_reply_anchor")
        kw = dict(channel_id=channel_id, source=source, symbol=symbols[0] if symbols else None,
                  parser_profile=profile.id, raw_text=text)
        be, be_plus = bool(fw["be"]), bool(_BE_PLUS.search(norm))
        if fw["cancel"]:  # only orders that never filled; a running trade is left alone
            return ParsedSignal(kind="close", close_fraction=1.0, cancel_pending=True, confidence=conf, **kw), issues
        if fw["partial"]:  # "lock in half and shift to BE+" does both: close part, then move the rest
            m = fw["partial"] if isinstance(fw["partial"], re.Match) else None
            pct = re.search(rf"({NUM})\s*%", norm)
            frac = (0.5 if m.group(1) else float(m.group(2)) / 100.0) if m else \
                (float(pct.group(1)) / 100.0 if pct else 0.5)
            return ParsedSignal(kind="close", close_fraction=min(frac, 1.0), move_sl_to_entry=be, be_plus=be and be_plus,
                                confidence=conf, **kw), issues
        if be:
            return ParsedSignal(kind="modify", move_sl_to_entry=True, be_plus=be_plus, confidence=conf, **kw), issues
        m_sl = _FOLLOW_NEW_SL.search(norm) or _BARE_NEW_SL.match(norm)
        m_tp = _FOLLOW_NEW_TP.search(norm) or _BARE_NEW_TP.match(norm)
        if m_sl or m_tp:
            return ParsedSignal(kind="modify", new_sl=float(m_sl.group(1)) if m_sl else None,
                                new_tp=float(m_tp.group(2)) if m_tp else None,
                                new_tp_index=int(m_tp.group(1)) if m_tp and m_tp.group(1) else None,
                                confidence=conf, **kw), issues
        if fw["close"]:
            prof = bool(_PROFIT_ONLY.search(norm))
            return ParsedSignal(kind="close", close_fraction=1.0, profit_only=prof,
                                all_signals=bool(_ALL_SIGNALS.search(norm)) and not source.reply_to_id,
                                confidence=conf, **kw), issues
        return None, issues

    # ---------------------------------------------------------------- options
    def _extract_options(self, norm, text, channel_id, source, profile, symbols):
        issues: list[str] = []
        conf = 0.95
        d = _OPTIONS_DIR.search(norm).group(1)
        contract = "rise" if d in ("RISE", "CALL", "HIGHER") else "fall"
        dm = _OPTIONS_DUR.search(norm)
        unit_word = dm.group(2)
        unit = {"T": "t", "S": "s", "M": "m", "H": "h", "D": "d"}[unit_word[0]]
        if unit_word.startswith("MIN"):
            unit = "m"
        stake = None
        if sm := _STAKE.search(norm):
            stake = float(sm.group(1) or sm.group(2))
        if not symbols:
            return None, ["no_symbol"]
        sym = symbols[0]
        info = self.catalog.info(sym)
        if info and info.kind != "synthetic":
            issues.append("options_on_non_synthetic")
            conf -= 0.2
        return ParsedSignal(channel_id=channel_id, source=source, kind="options", symbol=sym,
                            side="buy" if contract == "rise" else "sell",
                            options=OptionsSpec(contract=contract, duration=int(float(dm.group(1))),
                                                duration_unit=unit, stake=stake),
                            confidence=conf, parser_profile=profile.id, raw_text=text), issues

    # ---------------------------------------------------------------- templates
    def _from_template(self, m: re.Match, name, norm, text, channel_id, source, profile, aliases):
        g = {k: v for k, v in m.groupdict().items() if v}
        sym_raw = (g.get("symbol") or "").upper().replace("/", "")
        symbol = aliases.get(sym_raw, sym_raw or None)
        side_raw = (g.get("side") or "").upper()
        side = "buy" if side_raw in [w.upper() for w in profile.buy_words] else \
            "sell" if side_raw in [w.upper() for w in profile.sell_words] else None
        if not symbol or not side:
            return None
        if "entry_from" in g and "entry_to" in g:
            a = float(g["entry_from"])
            entry = EntrySpec(type="range", **{"from": a, "to": _expand_shorthand(a, g["entry_to"])})
        elif "entry" in g:
            entry = EntrySpec(type="market", price=float(g["entry"]))
        else:
            entry = EntrySpec(type="market")
        tps = [float(g[f"tp{i}"]) for i in range(1, 7) if f"tp{i}" in g]
        sl = float(g["sl"]) if "sl" in g else None
        issues: list[str] = [] if sl is not None else ["missing_sl"]
        conf = 0.99 - (0.25 if sl is None else 0)
        conf -= self._validate_levels(side, entry.reference_price(), sl, tps, issues)
        sig = ParsedSignal(channel_id=channel_id, source=source, kind="open", symbol=symbol, side=side,
                           entry=entry, sl=sl, tps=tps, confidence=round(max(conf, 0), 3),
                           runner=bool(_TP_OPEN.search(norm)), pip=self._pip(symbol, profile)[1],
                           parser_profile=profile.id, template=name, raw_text=text)
        return sig, issues
