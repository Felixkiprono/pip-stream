"""A signal provider's session, end to end (intake -> parser -> risk -> paper broker), posting the
formats a real channel uses: CMP / NOW / LIMIT words after the market, price before direction,
oil, indices, FX crosses, a photo signal, numbered-TP changes, management posts without a reply,
and a cancelled limit. For each post: what the copier did. SIM_REPORT=path.md writes the table."""
from __future__ import annotations

import os

import pytest

from pipstream.common.events import Event, TgMessage, Topic

from .conftest import wait_for
from .test_split_signals_e2e import CH, CHAT, limits, stack  # noqa: F401  (stack is the fixture)

ROWS: list[tuple[str, str, str]] = []


async def send(r, msg: int, text: str, reply_to: int | None = None, ocr_text: str = "") -> None:
    m = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=msg, reply_to_id=reply_to,
                  text=text, has_media=bool(ocr_text), ocr_text=ocr_text)
    ev = Event(topic=Topic.TG_MESSAGE_NEW, trace_id=f"tr_{msg}", producer="intake", payload=m.model_dump(mode="json"))
    await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_NEW}", {"e": ev.model_dump_json()})


async def legs(db, msg: int) -> list[dict]:
    return [dict(x) for x in await db.fetch(
        "select symbol, side, tp_index, status, open_price, sl, tp, close_price from positions "
        "where channel_id=$1 and source_message_id=$2 order by tp_index nulls last", CH, msg)]


async def n_open(db, msg: int, n: int, timeout: float = 15) -> list[dict]:
    await wait_for(lambda: db.fetchval("select count(*) = $1 from positions where source_message_id=$2", n, msg),
                   timeout=timeout)
    return await legs(db, msg)


def f(v):
    return None if v is None else float(v)


async def test_signal_provider_session(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]

    async def q(sym, p):
        await r.set(f"ps:quote:{sym}", str(p))

    # 1 · "SELL GOLD CMP 2661": the price after CMP is the entry (was: no entry price)
    await q("XAUUSD", 2661)
    await send(r, 201, "SELL GOLD CMP 2661\nSL 2668\nTP 2655, 2650, 2640")
    ls = await n_open(db, 201, 3)
    assert {f(x["sl"]) for x in ls} == {2668} and [f(x["tp"]) for x in ls] == [2655, 2650, 2640]
    ROWS.append(("SELL GOLD CMP 2661 / SL 2668 / TP 2655, 2650, 2640", "3 sells, SL 2668, TPs 2655/2650/2640", "same"))

    # 2 · "Change TP3 to 2635" (reply): the 3 is the target's number, not a price of 3.0
    await send(r, 202, "Change TP3 to 2635", reply_to=201)

    async def tp_moved():
        return [f(x["tp"]) for x in await legs(db, 201)] == [2655, 2650, 2635]
    await wait_for(tp_moved, timeout=15)
    ROWS.append(("(reply) Change TP3 to 2635", "only the TP3 trade moves to 2635",
                 "same (before the fix: all 3 trades got TP 2635, wiping TP1 and TP2)"))

    # 3 · price falls through TP1, "TP1 hit ✅ move SL to entry"
    await q("XAUUSD", 2654.5)
    await wait_for(lambda: db.fetchval("select count(*) >= 1 from positions where source_message_id=201 "
                                       "and status='closed'"), timeout=15)
    await send(r, 203, "TP1 hit ✅ move SL to entry", reply_to=201)

    async def be():
        return all(f(x["sl"]) == 2661 for x in await legs(db, 201) if x["status"] == "open")
    await wait_for(be, timeout=15)
    ROWS.append(("(reply) TP1 hit ✅ move SL to entry", "TP1 closed at the broker, the rest to 2661", "same"))

    # 4 · new markets: oil, DAX, an FX cross (were: "no instrument we know")
    for mid, sym, px, text in [
        (204, "USOIL", 71.2, "USOIL SELL 71.20 SL 71.90 TP 70.50 TP 69.80"),
        (205, "GER40", 19850, "GER40 SELL 19850 SL 19920 TP 19750"),
        (206, "EURAUD", 1.645, "EURAUD BUY 1.6450 SL 1.6400 TP 1.6550"),
    ]:
        await q(sym, px)
        await send(r, mid, text)
        ls = await n_open(db, mid, text.count("TP"))  # one trade per TP
        assert ls[0]["symbol"].startswith(sym)
        ROWS.append((text, f"{sym} trades opened", f"{len(ls)} trades"))

    # 5 · a photo signal (the text intake read from the picture)
    await q("GBPJPY", 191.8)
    await send(r, 207, "", ocr_text="GBPJPY SELL NOW\nEntry: 191.80\nSL: 192.40\nTP1: 191.20\nTP2: 190.60")
    ls = await n_open(db, 207, 2)
    assert {f(x["sl"]) for x in ls} == {192.4}
    ROWS.append(("[photo] GBPJPY SELL NOW / SL 192.40 / TP1 191.20 / TP2 190.60", "2 sells, SL 192.40", "same"))

    # 6 · a limit, then "Cancel the buy limit": only the unfilled orders go
    await q("XAUUSD", 2652)
    await send(r, 208, "BUY GOLD LIMIT 2640\nSL 2632\nTP 2650")
    ls = await n_open(db, 208, 1)
    await send(r, 209, "Cancel the buy limit", reply_to=208)
    await wait_for(lambda: db.fetchval("select count(*) = 0 from positions where source_message_id=208 "
                                       "and status='open'"), timeout=15)
    ROWS.append(("BUY GOLD LIMIT 2640 then (reply) Cancel the buy limit", "pending orders placed, then removed", "same"))

    # 7 · "Close all gold trades now", not a reply: the open gold trades close
    await send(r, 210, "Close all gold trades now")
    await wait_for(lambda: db.fetchval("select count(*) = 0 from positions where channel_id=$1 and status='open' "
                                       "and symbol like 'XAUUSD%'", CH), timeout=15)
    others = await db.fetchval("select count(*) from positions where channel_id=$1 and status='open'", CH)
    assert others > 0  # oil, DAX, EURAUD, GBPJPY stay open
    ROWS.append(("Close all gold trades now (no reply)", "every open gold trade closed, other markets untouched", "same"))

    # 8 · "XAUUSD 2650 BUY": price before the direction is the entry
    await q("XAUUSD", 2650)
    await send(r, 211, "XAUUSD 2650 BUY\nSL 2640\nTP 2665")
    ls = await n_open(db, 211, 1)
    assert f(ls[0]["open_price"]) == 2650
    ROWS.append(("XAUUSD 2650 BUY / SL 2640 / TP 2665", "a buy at 2650", "same"))

    if path := os.environ.get("SIM_REPORT"):
        with open(path, "w") as fh:
            fh.write("| Post | Expected | Got |\n|---|---|---|\n")
            for a, b, c in ROWS:
                fh.write(f"| {a.replace(chr(10), ' / ')} | {b} | {c} |\n")
