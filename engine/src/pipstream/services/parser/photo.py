"""Signals posted as pictures: the caption and the text OCR read from the picture (see
services/ingestor/ocr.py) go through the same rule-based parser as any post, with stricter rules
because a misread digit is a wrong trade:

- A caption that is a signal on its own wins; the picture is then just the chart.
- From a picture only a NEW trade is taken, and only a complete one: symbol, side, SL and at
  least one TP. Management posts ("close half", "SL to BE") and "BUY NOW, levels to follow" read
  from a picture are held for review: chart labels and P/L screenshots say "close" and "BUY" too.
- The picture must read clearly: OCR confidence (weighted to the numbers and BUY/SELL/SL/TP)
  at or above the channel's photo_min_confidence, else PS_OCR_MIN_CONFIDENCE (0.75). Text that
  arrives without a score (ocr_confidence None) is held to the other rules only.

Everything held lands in the signals table as rejected with a reason starting "photo_", so it
shows in Admin -> Review with the text that was read, next to the parser's other rejects
("photo:<reason>" when the parser itself turned the text down, e.g. photo:noise_prefilter).
"""
from __future__ import annotations

import re

from ...common.events import SignalRejected, SignalSource
from .engine import ParseResult, ParserProfile, SignalParser

# Lines that are an app's own buttons, not the post: the Telegram long-press menu in a screenshot
# of a chat (Reply / Copy / Pin / Forward / Delete / Select) and the MetaTrader mobile tab bar
# (Quotes / Chart / Trade / History / Settings). Only whole lines, so "Trade closed" stays.
_APP_CHROME = re.compile(
    r"^\W*(?:REPLY|COPY|COPY\s+LINK|COPY\s+TEXT|PIN|UNPIN|FORWARD|DELETE|SELECT|EDIT|REPORT|TRANSLATE|SAVE|SHARE|"
    r"SAVE\s+TO\s+(?:GALLERY|DOWNLOADS)|QUOTES|CHART|TRADE|HISTORY|SETTINGS|MESSAGES|NEWS|MAILBOX|JOURNAL)\W*$",
    re.I)


def drop_app_chrome(text: str) -> str:
    """The text read from a screenshot without the app's own menu and tab-bar lines."""
    return "\n".join(ln for ln in text.splitlines() if not _APP_CHROME.match(ln.strip()))


def parse_post(parser: SignalParser, text: str, *, ocr_text: str | None, ocr_confidence: float | None,
               channel_id: str, source: SignalSource, profile: ParserProfile,
               default_min_confidence: float = 0.75) -> ParseResult:
    ocr_text = drop_app_chrome(ocr_text) if ocr_text else ocr_text
    if not ocr_text or not profile.read_photos:
        return parser.parse(text, channel_id=channel_id, source=source, profile=profile)
    caption = text.strip()
    cap_res = None
    if caption:
        cap_res = parser.parse(text, channel_id=channel_id, source=source, profile=profile)
        if cap_res.signal and not cap_res.signal.levels_pending:
            return cap_res  # the caption is the signal; the picture is a chart of it
    conf = round(ocr_confidence, 3) if ocr_confidence is not None else None  # None: not scored
    combined = f"{caption}\n{ocr_text.strip()}".strip()

    def hold(reason: str, sig_conf: float = 0.0, issues: list[str] | None = None) -> ParseResult:
        return ParseResult(rejected=SignalRejected(channel_id=channel_id, source=source, reason=reason,
                                                   confidence=round(sig_conf, 3), raw_text=combined,
                                                   from_photo=True, ocr_confidence=conf), issues=issues or [])

    if not ocr_text.strip():
        return cap_res if cap_res and caption else hold("photo_no_text")
    res = parser.parse(combined, channel_id=channel_id, source=source, profile=profile)
    if res.signal is None:
        return hold(f"photo:{res.rejected.reason}", res.rejected.confidence, res.issues)  # the parser's own reason
    sig, issues = res.signal, list(res.issues)
    if sig.kind != "open":
        return hold("photo_followup", sig.confidence, issues)
    if sig.levels_pending:
        return hold("photo_levels_to_follow", sig.confidence, issues)
    if sig.sl is None and sig.sl_pips is None:
        return hold("photo_missing_sl", sig.confidence, issues)
    if not (sig.tps or sig.tp_pips or sig.runner):
        return hold("photo_missing_tp", sig.confidence, issues)
    need = profile.photo_min_confidence if profile.photo_min_confidence is not None else default_min_confidence
    if conf is not None and conf < need:
        return hold("photo_low_confidence", sig.confidence, issues + [f"ocr_{conf:.2f}<{need:.2f}"])
    sig = sig.model_copy(update={"from_photo": True, "ocr_confidence": conf, "raw_text": combined})
    return ParseResult(signal=sig, issues=issues + ["from_photo"])
