"""A trading day on gold, as a trader would check a copier: real channel posts, a moving price,
and for every scenario the trades that should exist, how each one ends, and its profit.

Paper account (fills at the posted price; closes at SL/TP when price reaches them, like a broker),
lot 0.03 split 3 x 0.01 (TP1 / TP2 / runner), 0.01 lot = $1 per $1 of gold.
Set SIM_REPORT=path.md to also write the day as a table."""
from __future__ import annotations

import asyncio
import os
from datetime import datetime, timedelta, timezone

import pytest

from pipstream.common.events import Event, TgMessage, Topic

from .conftest import wait_for
from .test_split_signals_e2e import CH, CHAT, limits, post, stack  # noqa: F401  (stack is the fixture)

ROWS: list[tuple[str, str, str, str]] = []


def alert(side: str, price: float, sl: float, tp1: float, tp2: float) -> str:
    return (f"SIGNAL ALERT\n\nASSET :XAUUSD\nORDER TYPE: {side} XAUUSD\nPRICE @{price}\nSL : {sl}\n\n"
            f"TP : {tp1}\nTP : {tp2}\nTP : Open\n\nApply Proper Money Management")


async def price(r, p: float) -> None:
    await r.set("ps:quote:XAUUSD", str(p))


async def trades(db, msg: int) -> list[dict]:
    return [dict(x) for x in await db.fetch(
        "select tp_index, status, open_price, sl, tp, close_price, profit from positions "
        "where channel_id=$1 and source_message_id=$2 order by tp_index", CH, msg)]


async def closed(db, msg: int, n: int, timeout: float = 25) -> list[dict]:
    async def done():
        return sum(t["status"] == "closed" for t in await trades(db, msg)) >= n
    await wait_for(done, timeout=timeout)
    return await trades(db, msg)


async def opened(db, msg: int, n: int = 3) -> list[dict]:
    await wait_for(lambda: db.fetchval("select count(*) = $1 from positions where source_message_id=$2", n, msg),
                   timeout=15)
    return await trades(db, msg)


async def skipped(r, reason: str) -> None:
    async def seen():
        return any(x.get("limit") == reason for x in await limits(r))
    await wait_for(seen, timeout=15)


def pnl(ts: list[dict]) -> float:
    return round(sum(float(t["profit"] or 0) for t in ts), 2)


def row(name: str, posts: str, expect: str, got: str) -> None:
    ROWS.append((name, posts, expect, got))


async def test_a_trading_day(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]

    # 1 · Clean BUY alert, gold rallies: TP1 then TP2 hit at the broker, runner closed by the channel
    await price(r, 3492)
    await post(r, 101, alert("BUY", 3492, 3483, 3496, 3500))
    ts = await opened(db, 101)
    assert [float(t["sl"]) for t in ts] == [3483] * 3 and [t["tp"] and float(t["tp"]) for t in ts] == [3496, 3500, None]
    await price(r, 3496.2)
    ts = await closed(db, 101, 1)
    assert ts[0]["status"] == "closed" and float(ts[0]["profit"]) == pytest.approx(4.0)        # TP1 at 3496
    await price(r, 3500.5)
    ts = await closed(db, 101, 2)
    assert float(ts[1]["profit"]) == pytest.approx(8.0)                                         # TP2 at 3500
    await price(r, 3507)
    await post(r, 102, "TP2 smashed ✅ +150pips 🔥\nClose your runners now")
    ts = await closed(db, 101, 3)
    assert float(ts[2]["profit"]) == pytest.approx(15.0)                                        # runner at 3507
    row("Clean BUY, TP1 + TP2 hit, runner closed by channel", "alert · price 3496 → 3500 → 3507 · 'close your runners'",
        "+4 · +8 · +15 = **+$27**", f"**+${pnl(ts):g}**")

    # 2 · Clean SELL, gold reverses through the SL: all three legs stopped
    await price(r, 3510)
    await post(r, 103, alert("SELL", 3510, 3516, 3505, 3500))
    await opened(db, 103)
    await price(r, 3516.4)
    ts = await closed(db, 103, 3)
    assert pnl(ts) == pytest.approx(-18.0)
    row("Clean SELL, price reverses to SL", "alert · price 3516", "−6 × 3 = **−$18**", f"**{pnl(ts):+g}**".replace("+-", "−"))

    # 3 · BUY NOW, the alert 40 s later, then "lock half, BE+", price pulls back to the BE+ stop
    await price(r, 3520)
    await post(r, 104, "XAUUSD BUY NOW")
    ts = await opened(db, 104)
    assert {float(t["sl"]) for t in ts} == {3510.0} and all(t["tp"] is None for t in ts)        # safety SL 100 pips
    await post(r, 105, alert("BUY", 3520, 3512, 3526, 3532))
    await wait_for(lambda: _sls(db, 104, {3512.0}), timeout=15)
    assert await db.fetchval("select count(*) from positions where source_message_id=105") == 0  # nothing new opened
    await price(r, 3524)
    await post(r, 106, "+40pips running… lock in half your profits and shift to BE+")
    ts = await closed(db, 104, 1)
    assert float(ts[0]["profit"]) == pytest.approx(4.0)                                         # half (1 of 3) banked
    await wait_for(lambda: _sls(db, 104, {3521.0}, open_only=True), timeout=15)                   # entry + 10 pips
    await price(r, 3520.8)
    ts = await closed(db, 104, 3)
    assert pnl(ts) == pytest.approx(6.0)                                                        # +4, +1, +1
    row("BUY NOW → alert → lock half + BE+ → pullback", "'BUY NOW' · alert · price 3524 · lock half · price 3520.8",
        "3 buys on a $10 safety SL, alert sets SL/TPs, 1 banked +4, 2 stopped at entry+$1 = **+$6**", f"**+${pnl(ts):g}**")

    # 4 · SELL NOW and the alert never comes: customer warned, safety SL takes the loss
    await price(r, 3530)
    await post(r, 107, "XAUUSD SELL NOW")
    ts = await opened(db, 107)
    assert {float(t["sl"]) for t in ts} == {3540.0}
    await skipped(r, "levels_missing")
    await price(r, 3540.3)
    ts = await closed(db, 107, 3)
    assert pnl(ts) == pytest.approx(-30.0)
    row("SELL NOW, alert never comes, price rises", "'SELL NOW' · (nothing) · price 3540",
        "⏳ warning after the wait, safety SL $10 × 3 = **−$30**", f"**{pnl(ts):+g}**, warning sent".replace("+-", "−"))

    # 5 · A post that reaches us 12 minutes late is not traded
    await price(r, 3500)
    old = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=108,
                    text=alert("BUY", 3500, 3494, 3505, 3510), posted_at=datetime.now(timezone.utc) - timedelta(minutes=12))
    await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_NEW}", {"e": Event(topic=Topic.TG_MESSAGE_NEW, trace_id="tr_108",
                 producer="intake", payload=old.model_dump(mode="json")).model_dump_json()})
    await skipped(r, "stale_signal")
    row("Signal delivered 12 min late (restart / backlog)", "alert posted 12 min ago", "skipped, customer told why", "skipped ✅")

    # 6 · Price already through the SL when the alert arrives
    await price(r, 3493)
    await post(r, 109, alert("BUY", 3500, 3494, 3505, 3511))
    await skipped(r, "price_beyond_sl")
    row("Alert arrives after price went through its SL", "alert SL 3494 · price 3493", "skipped", "skipped ✅")

    # 7 · Posts that must never trade
    for i, t in enumerate(["🔥 Another 500 pips this week! Join VIP now 🔥",
                           "Gold analysis: we may see a buy from 3480 if price holds, wait for confirmation",
                           "Results this week: 12 wins 2 losses. SL hit on Tuesday.",
                           "Hold, don't close yet", "We close at TP2 today"]):
        await post(r, 110 + i, t)
    await asyncio.sleep(2)
    assert await db.fetchval("select count(*) from positions where source_message_id between 110 and 114") == 0
    assert await db.fetchval("select count(*) from positions where status='open'") == 0
    row("Promo, analysis, results, 'hold', 'we close at TP2'", "5 posts", "nothing traded or closed", "nothing ✅")

    # 8 · The channel reposts the same alert: copied once
    await price(r, 3480)
    await post(r, 120, alert("BUY", 3480, 3472, 3486, 3492))
    await opened(db, 120)
    await post(r, 121, alert("BUY", 3480, 3472, 3486, 3492))
    await skipped(r, "duplicate_signal")
    assert await db.fetchval("select count(*) from positions where source_message_id=121") == 0
    row("Same alert posted twice", "alert · same alert", "3 trades, repeat skipped", "3 trades, repeat skipped ✅")

    # 9 · "Close all" closes everything from the channel's latest signal at the market
    await price(r, 3483)
    await post(r, 122, "Close all trades now")
    ts = await closed(db, 120, 3)
    assert pnl(ts) == pytest.approx(9.0)
    row("'Close all trades now'", "price 3483", "3 × +$3 = **+$9**", f"**+${pnl(ts):g}**")

    total = await db.fetchval("select coalesce(sum(profit),0) from positions")
    row("**Day total**", "", "**−$6**", f"**{float(total):+g}**".replace("+-", "−"))
    assert float(total) == pytest.approx(27 - 18 + 6 - 30 + 9)
    if path := os.environ.get("SIM_REPORT"):
        lines = ["| Scenario | What happened | Expected | Result |", "|---|---|---|---|"]
        lines += [f"| {a} | {b} | {c} | {d} |" for a, b, c, d in ROWS]
        with open(path, "w") as f:
            f.write("\n".join(lines) + "\n")


async def _sls(db, msg: int, want: set[float], open_only: bool = False) -> bool:
    q = "select sl from positions where source_message_id=$1" + (" and status='open'" if open_only else "")
    return {float(x["sl"]) for x in await db.fetch(q, msg)} == want
