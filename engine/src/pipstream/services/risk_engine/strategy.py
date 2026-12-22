"""The "Bank half, protect the rest" strategy, a per-rule switch (copy_rules.limits):

  strategy       "bank_half" turns it on; anything else = the channel's plan is followed as posted
  use_tps        keep the channel's take profits on the trades (off: they are left out)
  hold_hours     close what is still open this long after entry (default 4, 0 = never)
  enter_on_now   enter at market on "BUY NOW"; off = a limit order at the alert's price

The decisions live here; service.py does the I/O."""
from __future__ import annotations

import re
from datetime import datetime

from ...common.events import ParsedSignal

BANK_HALF = "bank_half"
CONNECTORS = ("paper", "ea_bridge")  # they report which orders still wait for their price
LEGS = 2                 # two equal trades: one is banked, one runs
ENTRY_WAIT_S = 15 * 60   # an entry order that has not filled by then is cancelled
HOLD_HOURS = 4.0
NEAR_PIPS = 3            # this close to the alert's price is that price: brokers refuse an order so near
ANOTHER = re.compile(r"\b(?:ANOTHER|MORE|AGAIN|REMAINING|REST)\b", re.I)


def on(rule: dict) -> bool:
    return (rule.get("limits") or {}).get("strategy") == BANK_HALF


def no_tps(rule: dict) -> bool:
    return on(rule) and not (rule.get("limits") or {}).get("use_tps")


def hold_seconds(limits: dict | None) -> float:
    h = (limits or {}).get("hold_hours")
    return float(HOLD_HOURS if h is None else h) * 3600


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
