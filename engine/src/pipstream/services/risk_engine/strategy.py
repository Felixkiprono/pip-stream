"""The "Bank half, protect the rest" strategy, a per-rule switch (copy_rules.limits):

  strategy       "bank_half" turns it on; anything else = the channel's plan is followed as posted
  use_tps        keep the channel's take profits on the trades (off: they are left out)
  hold_hours     close what is still open this long after entry (default 4, 0 = never)
  enter_on_now   enter at market on "BUY NOW", without a stop loss until the alert gives one; off = a
                 limit order at the alert's price
  no_stop_minutes  close a trade that still has no stop loss this long after entry (default 3, 0 = never)
  step_pips      after the first half, half of the rest closes every this many pips (default 50, 0 = off)
  step_last      close the last trade at its step too, instead of letting it run
  cut_pips       (step_pips off) how much further price must be before a later "take profit" post halves again

Each time profit is taken (the channel's post, or the customer's own "Take half"), half of what is
left closes and the SL of the rest moves to the entry. A signal is opened as trades that halve
(0.08 lots = 0.04 + 0.02 + 0.01 + 0.01), so a cut always closes whole trades. The last one runs until
the SL, the channel's close or the time limit.

Only the superadmin and customers with users.algo_access may run it (see allowed_only). For everybody
else a rule is the plain copier, whatever its limits say.

The decisions live here; service.py does the I/O."""
from __future__ import annotations

import math
import re
from datetime import datetime

from ...common.events import ParsedSignal, SymbolSpec

BANK_HALF = "bank_half"
CONNECTORS = ("paper", "ea_bridge")  # they report which orders still wait for their price
MIN_LEGS = 2             # at least one part to bank and one to run
MAX_LEGS = 6             # five cuts; what is left by then is 1/32 of the trade
CUT_PIPS = 20.0          # channels repeat "+60 pips, secure 50%": less progress than this is the same update
STEP_PIPS = 50.0         # Felix, Dec 24: once the first half is banked, take half of the rest every 50 pips
NO_STOP_MINUTES = 3.0    # the alert follows "BUY NOW" within seconds; without a usable stop loss by then, out
MAX_STOP = 0.01          # an alert's stop further than 1% from the entry is a typing mistake ("4233" for 4133)
IN_FLIGHT_S = 60         # a trade told to close this recently is on its way out, not still running
ENTRY_WAIT_S = 15 * 60   # an entry order that has not filled by then is cancelled
HOLD_HOURS = 4.0
NEAR_PIPS = 3            # this close to the alert's price is that price: brokers refuse an order so near
PROFIT_POST = re.compile(r"\d\s*\+?\s*pips?\b", re.I)
ANOTHER = re.compile(r"\b(?:ANOTHER|MORE|AGAIN|REMAINING|REST)\b", re.I)


def on(rule: dict) -> bool:
    return (rule.get("limits") or {}).get("strategy") == BANK_HALF


def allowed_only(rule: dict) -> dict:
    """The rule as this customer may use it: without the strategy unless they have access to it."""
    if not on(rule) or rule.get("algo_access"):
        return rule
    return {**rule, "limits": {k: v for k, v in rule["limits"].items() if k != "strategy"}}


def is_profit_post(sig: ParsedSignal) -> bool:
    """"+40 pips running, secure your 50 percent and move to BE": the channel is taking profit, also
    when the post reads as only a stop loss move."""
    return sig.kind == "modify" and sig.move_sl_to_entry and bool(PROFIT_POST.search(sig.raw_text))


def ours(limits: dict, opened_at: float) -> bool:
    """Was a trade opened while the strategy was on? Its clock leaves every other trade alone. When the
    strategy is taken away from a customer (strategy_ended), the trades it opened keep their clock."""
    if opened_at < float(limits.get("strategy_since") or 0):
        return False
    return limits.get("strategy") == BANK_HALF or opened_at < float(limits.get("strategy_ended") or 0)


def no_stop_seconds(limits: dict | None) -> float:
    v = (limits or {}).get("no_stop_minutes")
    return float(NO_STOP_MINUTES if v is None else v) * 60


def no_tps(rule: dict) -> bool:
    return on(rule) and not (rule.get("limits") or {}).get("use_tps")


def hold_seconds(limits: dict | None) -> float:
    h = (limits or {}).get("hold_hours")
    return float(HOLD_HOURS if h is None else h) * 3600


def cut_pips(limits: dict | None) -> float:
    v = (limits or {}).get("cut_pips")
    return CUT_PIPS if v is None else float(v)


def step_pips(limits: dict | None) -> float:
    """After the first half: another half every this many pips (0 = on the channel's later posts instead)."""
    v = (limits or {}).get("step_pips")
    return STEP_PIPS if v is None else float(v)


def halves(total: float, spec: SymbolSpec) -> list[float]:
    """0.08 -> [0.04, 0.02, 0.01, 0.01]: closing them in order halves what is left every time. A size
    that does not divide evenly closes the smaller part, never more than half."""
    step = spec.volume_step
    left, smallest, out = round(total / step), math.ceil(spec.volume_min / step - 1e-9), []
    while len(out) < MAX_LEGS - 1 and left // 2 >= smallest:
        out.append(left // 2)
        left -= left // 2
    return [round(n * step, 8) for n in [*out, left]]


def half_of(positions: list[dict]) -> list[dict]:
    """The trades to close now: up to half of the open volume, at least one, never the last one."""
    if len(positions) < 2:
        return []
    ordered = sorted(positions, key=lambda p: -float(p["volume"]))
    room, out = sum(float(p["volume"]) for p in positions) / 2 + 1e-9, []
    for p in ordered:
        if float(p["volume"]) <= room:
            out.append(p)
            room -= float(p["volume"])
    return out or [ordered[-1]]


def prepare(sig: ParsedSignal, rule: dict) -> ParsedSignal:
    """The signal as the strategy trades it: without the channel's TPs unless the customer keeps them."""
    if sig.kind != "open" or not no_tps(rule):
        return sig
    return sig.model_copy(update={"tps": [], "tp_pips": [], "runner": True})


def entry_order(sig: ParsedSignal, rule: dict, quote: float | None, pip: float) -> tuple[str, float | None]:
    """(order type, price): the alert's own price or better. Price already there: at market."""
    e = sig.entry
    if e is not None and e.type == "stop":
        return "stop", e.price
    price = e.reference_price() if e else None
    if price is None:
        return "market", None
    if quote is not None and (quote - price) * (1 if sig.side == "buy" else -1) <= NEAR_PIPS * pip:
        return "market", None
    return "limit", round(price, 6)


def market_open(symbol: str, now: datetime) -> bool:
    """False from Friday 21:00 to Sunday 22:00 UTC, when only crypto and synthetics trade."""
    if re.match(r"(BTC|ETH|R_|1HZ|BOOM|CRASH|JUMP|STEP|VOL)", symbol.upper()):
        return True
    d, h = now.weekday(), now.hour
    return not (d == 5 or (d == 4 and h >= 21) or (d == 6 and h < 22))
