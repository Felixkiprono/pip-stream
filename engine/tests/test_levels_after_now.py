""" "XAUUSD BUY NOW", then a post with only the SL and TPs: they belong together, and nothing else does."""
import asyncio

import pytest

from pipstream.common.events import SignalSource
from pipstream.services.parser.engine import SignalParser, SymbolCatalog

from .conftest import wait_for
from .test_split_signals_e2e import CH, legs, limits, post, stack  # noqa: F401

P = SignalParser(SymbolCatalog.load())
LEVELS = "SL 3483\nTP1 3511\nTP2 3520"


@pytest.mark.parametrize("text", [LEVELS, "🛑 SL: 3483\n✅ TP1: 3511\n✅ TP2: 3520", "Stop loss 3483 / Take profit 3511",
                                  "SL @3483\nTP @3511", "Entry 3492\nSL 3483\nTP 3511\nTP2 open", "SL 90 pips TP 200 pips"])
def test_levels_only(text):
    assert P.levels_only(text)


@pytest.mark.parametrize("text", ["SL 3483", "TP1 3511 ✅ TP2 3520 ✅", "TP1 3511 hit, SL 3483", "SL 3483 TP 3511 EURUSD", "SL 374=38\nTP 3511",
                                  "Move SL to 3483, TP 3511", "Yesterday: SL 3483 TP 3511", "SL 3483 TP 3511 SL 3480", "Good morning"])
def test_not_levels_only(text):
    assert not P.levels_only(text)


def test_alone_it_says_why():
    r = P.parse(LEVELS, channel_id="c", source=SignalSource(message_id=1)).rejected
    assert r.reason == "levels_only"


async def reason(db, msg):
    await wait_for(lambda: db.fetchval("select count(*) > 0 from signals where message_id=$1", msg), timeout=10)
    return await db.fetchval("select coalesce(reason, kind) from signals where message_id=$1", msg)


async def opened(db, msg, n=3):
    await wait_for(lambda: db.fetchval("select count(*) = $2 from positions where source_message_id=$1", msg, n), timeout=15)


async def test_levels_complete_the_now_trades(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 1, "XAUUSD BUY NOW")
    await opened(db, 1)
    await post(r, 2, "Good luck everyone")   # chatter in between changes nothing
    await post(r, 3, LEVELS)

    async def done():
        return [(float(x["sl"]), float(x["tp"] or 0)) for x in await legs(db, 1)] == [(3483, 3511), (3483, 3520), (3483, 3520)]
    await wait_for(done, timeout=15)
    # used once: the same kind of post again is not another trade
    await post(r, 4, "SL 3484\nTP1 3512\nTP2 3521")
    assert await reason(db, 4) == "levels_only"
    await asyncio.sleep(1)
    assert await done() and await db.fetchval("select count(*) from positions") == 3
    # and replies to the levels reach the trades
    await post(r, 5, "Close all now", 3)
    await wait_for(lambda: db.fetchval("select bool_and(status = 'closed') from positions"), timeout=15)


async def test_waiting_customers_get_the_trade_when_the_levels_come(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]
    await db.execute("update copy_rules set limits = limits - 'enter_on_now' where id = 'rule_fx_paper'")
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 1, "XAUUSD BUY NOW")
    assert await reason(db, 1) == "open"
    await post(r, 2, LEVELS)
    await opened(db, 2, 2)
    assert [(float(x["sl"]), float(x["tp"])) for x in await legs(db, 2)] == [(3483, 3511), (3483, 3520)]


async def test_a_late_post_counts_only_as_a_reply(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]   # this stack waits 4 seconds
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 1, "XAUUSD BUY NOW")
    await opened(db, 1)
    await asyncio.sleep(4.5)
    await post(r, 2, LEVELS)
    assert await reason(db, 2) == "levels_only"
    await post(r, 3, LEVELS, 1)
    assert await reason(db, 3) == "open"
    await wait_for(lambda: db.fetchval("select bool_and(sl = 3483) from positions"), timeout=15)


async def test_never_guesses(stack):  # noqa: F811
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 1, LEVELS)                          # nothing before it
    assert await reason(db, 1) == "levels_only"
    await post(r, 2, "XAUUSD SELL NOW")
    assert await reason(db, 2) == "open"
    await post(r, 3, LEVELS)                          # a buy's levels after a sell
    assert (await reason(db, 3)).startswith("low_confidence")
    await post(r, 4, "EURUSD BUY NOW")
    assert await reason(db, 4) == "open"
    await post(r, 5, "SL 3500\nTP 3470")              # gold or euro?
    assert await reason(db, 5) == "levels_only"
    await post(r, 6, "SL 3500\nTP 3470", 1)           # a reply to something else
    assert await reason(db, 6) == "levels_only"
    await post(r, 7, "Close all gold trades now")     # the channel moved on
    assert await reason(db, 7) == "close"
    await post(r, 8, "SL 3500\nTP 3470")
    assert await reason(db, 8) == "levels_only"
    await asyncio.sleep(1)
    assert not await db.fetchval("select count(*) from positions where sl in (3483, 3500)")
    assert await limits(r) is not None and CH
