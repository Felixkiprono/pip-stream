"""The "Bank half, protect the rest" strategy on the practice account, with posts worded like a real
gold channel's, and the follow-up fixes every customer gets (typo stops, cutloss, reply chains)."""
from __future__ import annotations

import asyncio
import json
from datetime import datetime, timedelta, timezone

import pytest

from pipstream.common.events import Event, TgMessage, Topic
from pipstream.services.risk_engine import service as risk_service

from .conftest import wait_for
from .test_split_signals_e2e import CH, CHAT, limits, post, stack  # noqa: F401  (stack is the fixture)

LOCK = "Yummy 😋\n+60pips running now ✅\n\nScalpers, lock in half your profits and shift to BE+ as we head toward our first checkpoint."
SECURE = "+90pips running now ✅\n\nScalpers, secure 50% profit and adjust your SL accordingly."


def alert(side="SELL", price="4126", sl="4133.00", tp1="4111.00", tp2="4100.00") -> str:
    return (f"SIGNAL ALERT\n\nASSET   :XAUUSD\n\nORDER TYPE: {side} XAUUSD\n\nPRICE @{price}\n\nSL : {sl}\n\n"
            f"TP : {tp1}\nTP : {tp2}\nTP : Open\n\nApply Proper Money Management")


@pytest.fixture
async def engine(stack, monkeypatch):  # noqa: F811
    """The stack with the strategy on (0.02 lots, entry at the alert's price)."""
    made = []
    init = risk_service.RiskEngine.__init__

    def spy(self, c):
        init(self, c)
        made.append(self)
    monkeypatch.setattr(risk_service.RiskEngine, "__init__", spy)
    db, r = stack["db"], stack["redis"]

    await db.execute("alter table users add column if not exists algo_access boolean not null default false")
    await db.execute("update users set algo_access = true")

    async def rule(lots=0.02, **lim):
        lim = {"strategy": "bank_half", **lim}
        await db.execute("update copy_rules set fixed_lots=$1, limits=(limits - 'enter_on_now') || $2 where id='rule_fx_paper'", lots, lim)
    await rule()

    async def price(q):
        await r.set("ps:quote:XAUUSD", str(q))

    async def rows(msg=None):
        return [dict(x) for x in await db.fetch(
            "select * from positions where channel_id=$1 and ($2::bigint is null or source_message_id=$2) "
            "order by source_message_id, tp_index, opened_at", CH, msg)]

    async def until(fn, timeout=12):
        async def ok():
            return fn(await rows())
        await wait_for(ok, timeout=timeout)

    async def told(name):
        async def ok():
            return any(x["limit"] == name for x in await limits(r))
        await wait_for(ok, timeout=12)

    async def edit(msg, text, version=1):
        m = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=msg, text=text, edit_version=version)
        ev = Event(topic=Topic.TG_MESSAGE_EDITED, trace_id=f"tr_{msg}_{version}", producer="intake", payload=m.model_dump(mode="json"))
        await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_EDITED}", {"e": ev.model_dump_json()})

    return dict(db=db, r=r, rule=rule, price=price, rows=rows, until=until, told=told, edit=edit,
                post=lambda msg, text, reply=None: post(r, msg, text, reply))


def is_open(rows):
    return [x for x in rows if x["status"] == "open"]


async def waiting(e) -> list[str]:
    return json.loads(await e["r"].get("ps:acct:ba_paper:waiting") or "{}").get("tickets", [])


async def filled(e, n=2):
    """Two trades are open and none of them still waits for its price."""
    async def ok():
        return len(is_open(await e["rows"]())) == n and not await waiting(e)
    await wait_for(ok, timeout=15)


async def test_bank_half_once_then_the_rest_runs_from_entry(engine):
    e = engine
    await e["price"](4126)
    await e["post"](100, "XAUUSD SELL NOW")          # not entered: the alert's price is what counts
    await e["told"]("levels_to_follow")
    await e["post"](101, alert())
    await filled(e)
    two = await e["rows"]()
    assert [float(x["volume"]) for x in two] == [0.01, 0.01]
    assert all(float(x["sl"]) == 4133 and x["tp"] is None for x in two)  # the channel's SL, no TPs

    await e["price"](4120)
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: len(is_open(rows)) == 1 and float(is_open(rows)[0]["sl"]) == 4126)  # exactly entry

    # the channel repeats itself, answering its own update: the rest keeps running
    await e["price"](4117)
    await e["post"](103, SECURE, 102)
    await e["told"]("already_banked")
    await e["post"](104, SECURE, 101)
    await asyncio.sleep(1)
    (rest,) = is_open(await e["rows"]())
    assert float(rest["volume"]) == 0.01 and float(rest["sl"]) == 4126

    # price comes back: the rest closes at entry, only the banked half counts
    await e["price"](4126)
    await e["until"](lambda rows: not is_open(rows), 15)
    assert sum(float(x["profit"]) for x in await e["rows"]()) == pytest.approx(6.0)


async def test_entry_order_waits_and_fills_at_the_alerts_price(engine):
    e = engine
    await e["price"](4123)                            # 30 pips below where the channel sells
    await e["post"](101, alert())
    await e["until"](lambda rows: len(rows) == 2)

    async def both_wait():
        return len(await waiting(e)) == 2
    await wait_for(both_wait, timeout=12)
    await e["price"](4126.4)
    await filled(e)
    assert {float(x["open_price"]) for x in await e["rows"]()} == {4126.0}


async def test_entry_never_reached_is_cancelled_when_the_channel_banks(engine):
    e = engine
    await e["price"](4123)
    await e["post"](101, alert())
    await e["until"](lambda rows: len(rows) == 2)
    await e["price"](4117)
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: rows == [])         # taken back, and no fake trade in the history
    assert float(await e["r"].get("ps:paper:ba_paper:balance")) == 10_000


@pytest.fixture
async def clock(stack, keys, acl_redis, test_db):  # noqa: F811
    """A second risk engine whose strategy clock the test turns by hand."""
    from pipstream.common.service import build_context, close_context
    from pipstream.common.settings import Settings
    c = await build_context("risk", Settings(redis_url=acl_redis["url"]("risk"), database_url=test_db, **keys))
    engine = risk_service.RiskEngine(c)

    async def at(minutes: float):
        await engine.strategy_once(datetime.now(timezone.utc) + timedelta(minutes=minutes))
    yield at
    await close_context(c)


async def test_clock_cancels_an_old_entry_order(engine, clock):
    e = engine
    await e["price"](4123)
    await e["post"](101, alert())
    await e["until"](lambda rows: len(rows) == 2)
    await clock(14)
    await asyncio.sleep(1)
    assert len(await e["rows"]()) == 2
    await clock(16)
    await e["until"](lambda rows: rows == [])


async def test_clock_closes_the_rest_after_hold_hours(engine, clock, monkeypatch):
    monkeypatch.setattr(risk_service.strategy, "market_open", lambda *_: True)
    e = engine
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["price"](4120)
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: len(is_open(rows)) == 1)
    await clock(239)
    await asyncio.sleep(1)
    assert len(is_open(await e["rows"]())) == 1
    await clock(241)
    await e["until"](lambda rows: not is_open(rows))
    assert sum(float(x["profit"]) for x in await e["rows"]()) == pytest.approx(12.0)


async def test_clock_leaves_trades_from_before_the_strategy(engine, clock, monkeypatch):
    monkeypatch.setattr(risk_service.strategy, "market_open", lambda *_: True)
    e = engine
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["rule"](strategy_since=datetime.now(timezone.utc).timestamp() + 60)
    await clock(600)
    await asyncio.sleep(1)
    assert len(is_open(await e["rows"]())) == 2


async def test_enter_on_now_and_keep_the_channels_targets(engine):
    """Both options on: in at market on the first post, two trades, TP1 and TP2 from the alert."""
    e = engine
    await e["rule"](enter_on_now=True, use_tps=True)
    await e["price"](4125)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2 and {x["sl"] for x in rows} == {None})
    await e["post"](101, alert())
    await e["until"](lambda rows: [x["tp"] and float(x["tp"]) for x in rows] == [4111, 4100])
    # TP1 takes the first half; a later "secure 50%" must not touch the second
    await e["price"](4111)
    await e["until"](lambda rows: len(is_open(rows)) == 1, 15)
    await e["post"](102, SECURE, 101)
    await e["until"](lambda rows: float(is_open(rows)[0]["sl"]) == 4125)
    assert len(is_open(await e["rows"]())) == 1


async def test_cutloss_through_a_chain_of_replies(engine):
    e = engine
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["post"](102, "Hold steady fam", 101)      # chatter in between
    await e["post"](103, "Cutloss ledgers broke my sellzone", 102)
    await e["until"](lambda rows: rows and not is_open(rows))


async def test_a_reply_about_a_finished_trade_never_touches_another(engine):
    e = engine
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["post"](102, "Close now ledgers", 101)
    await e["until"](lambda rows: len(rows) == 2 and not is_open(rows))
    await e["post"](110, alert(sl="4134.00"))
    await e["until"](lambda rows: len(is_open(rows)) == 2)
    await e["post"](111, "Cutloss ledgers", 102)      # about the first trade
    await e["told"]("no_open_positions")
    assert len(is_open(await e["rows"]())) == 2


async def test_typo_stop_is_not_used_and_the_correction_joins(engine):
    """SL 4233 for a sell at 4126 is not used; the corrected alert goes onto the same trades instead of
    opening a second set."""
    e = engine
    await e["rule"](enter_on_now=True)
    await e["price"](4126)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert(sl="4233.00"))
    await asyncio.sleep(1)
    assert {x["sl"] for x in await e["rows"]()} == {None}
    await e["edit"](101, alert(sl="4133.00"))
    await e["until"](lambda rows: {float(x["sl"] or 0) for x in rows} == {4133})
    assert len(await e["rows"]()) == 2


async def test_bank_post_answering_an_unreadable_alert_reaches_the_now_trades(engine):
    e = engine
    await e["rule"](enter_on_now=True)
    await e["price"](4126)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert(sl="4033.00"))         # wrong side: not readable
    await asyncio.sleep(1)
    await e["price"](4120)
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: len(is_open(rows)) == 1 and float(is_open(rows)[0]["sl"]) == 4126)


async def test_corrected_alert_replaces_a_waiting_order(engine):
    e = engine
    await e["price"](4123)
    await e["post"](101, alert())
    await e["until"](lambda rows: len(rows) == 2)
    await e["edit"](101, alert(price="4128", sl="4135.00"))
    await e["until"](lambda rows: len(rows) == 2 and {float(x["sl"]) for x in rows} == {4135}
                     and {float(x["open_price"]) for x in rows} == {4128})


async def test_a_size_that_cannot_be_halved_is_not_traded(engine):
    e = engine
    await e["rule"](lots=0.01)
    await e["price"](4126)
    await e["post"](101, alert())
    await e["told"]("strategy_size")
    assert await e["rows"]() == []


async def test_new_levels_that_make_no_sense_change_nothing(engine):
    e = engine
    await e["rule"](use_tps=True)
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["post"](102, "Adjust your TP to 412", 101)
    await e["told"]("tp_too_far")
    await e["post"](103, "Move SL to 4233", 101)
    await e["told"]("sl_too_far")
    assert [(float(x["sl"]), float(x["tp"])) for x in await e["rows"]()] == [(4133, 4111), (4133, 4100)]


async def test_a_stop_far_from_the_entry_is_not_used(engine):
    """Price ran away between "SELL NOW" and the alert: its SL is $53 from our entry."""
    e = engine
    await e["rule"](enter_on_now=True)
    await e["price"](4080)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert())
    await asyncio.sleep(1.5)
    assert {x["sl"] for x in await e["rows"]()} == {None}


async def test_alert_with_every_price_off_by_a_thousand_changes_nothing(engine):
    e = engine
    await e["rule"](enter_on_now=True, use_tps=True)
    await e["price"](3126)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert())
    await asyncio.sleep(1.5)
    assert [(x["status"], x["sl"], x["tp"]) for x in await e["rows"]()] == [("open", None, None)] * 2


async def test_strategy_off_keeps_the_channels_plan_and_banks_once(engine):
    """Off: three trades with TP1, TP2 and a runner as before; a repeated "secure 50%" banks only once."""
    e = engine
    await e["db"].execute("update copy_rules set fixed_lots=0.03, limits = limits - 'strategy' where id='rule_fx_paper'")
    await e["price"](4126)
    await e["post"](101, alert())
    await e["until"](lambda rows: [x["tp"] and float(x["tp"]) for x in rows] == [4111, 4100, None])
    await e["price"](4120)
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: len(is_open(rows)) == 2 and {float(x["sl"]) for x in is_open(rows)} == {4125})
    await e["post"](103, SECURE, 102)
    await e["told"]("already_banked")
    assert len(is_open(await e["rows"]())) == 2
    await e["post"](104, "Close another half", 101)
    await e["until"](lambda rows: len(is_open(rows)) == 1)


# ---------------------------------------------------------------- halving, the stop and the clock
def open_lots(rows):
    return sorted((float(x["volume"]) for x in is_open(rows)), reverse=True)


async def test_the_whole_trade_from_now_to_the_last_piece(engine):
    """0.08 lots: in on "SELL NOW" without a stop, the alert's SL, half on the profit post with the SL to
    entry, then half of the rest every 50 pips, and the last piece back at entry."""
    e = engine
    await e["rule"](lots=0.08, enter_on_now=True)
    await e["price"](4125)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: open_lots(rows) == [0.04, 0.02, 0.01, 0.01] and {x["sl"] for x in rows} == {None})
    await e["post"](101, alert())
    await e["until"](lambda rows: {float(x["sl"] or 0) for x in rows} == {4133} and {x["tp"] for x in rows} == {None})

    await e["price"](4119)                            # +60 pips
    await e["post"](102, LOCK, 101)
    await e["until"](lambda rows: open_lots(rows) == [0.02, 0.01, 0.01] and {float(x["sl"]) for x in is_open(rows)} == {4125})
    await e["until"](lambda rows: sorted(float(x["tp"] or 0) for x in is_open(rows)) == [0, 4109, 4114])

    # from here only price counts: no post closes more, or moves the stop
    await e["price"](4115)
    await e["post"](103, "+100 pips, secure another half", 102)
    await e["told"]("already_banked")
    await e["post"](104, "Move SL to 4120", 101)
    await e["told"]("sl_kept")
    await e["edit"](101, alert(sl="4135.00"))
    await asyncio.sleep(1)
    assert open_lots(await e["rows"]()) == [0.02, 0.01, 0.01]
    assert {float(x["sl"]) for x in is_open(await e["rows"]())} == {4125}

    await e["price"](4114)
    await e["until"](lambda rows: open_lots(rows) == [0.01, 0.01], 15)
    await e["price"](4109)
    await e["until"](lambda rows: open_lots(rows) == [0.01], 15)
    await e["price"](4125)
    await e["until"](lambda rows: not is_open(rows), 15)
    # 0.04 at 60 pips, 0.02 at 110, 0.01 at 160, 0.01 at entry
    assert sum(float(x["profit"]) for x in await e["rows"]()) == pytest.approx(24 + 22 + 16)


async def test_profit_post_that_reads_as_a_stop_move_takes_half(engine):
    e = engine
    await e["rule"](lots=0.04)
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e, 3)
    await e["price"](4122)
    await e["post"](102, "+40pips running now\n\nScalpers can secure their 50 percent profit and move with BE+", 101)
    await e["until"](lambda rows: open_lots(rows) == [0.01, 0.01] and {float(x["sl"]) for x in is_open(rows)} == {4126})


async def test_no_usable_stop_closes_the_trade_after_three_minutes(engine, clock):
    e = engine
    await e["rule"](enter_on_now=True)
    await e["price"](4126)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert(sl="4233.00"))
    await asyncio.sleep(1)
    await clock(2.5)
    await asyncio.sleep(1)
    assert len(is_open(await e["rows"]())) == 2
    await clock(3.5)
    await e["told"]("no_stop_closed")
    await e["until"](lambda rows: rows and not is_open(rows))


async def test_a_trade_with_a_stop_is_left_alone_by_that_clock(engine, clock):
    e = engine
    await e["rule"](enter_on_now=True)
    await e["price"](4126)
    await e["post"](100, "XAUUSD SELL NOW")
    await e["until"](lambda rows: len(rows) == 2)
    await e["post"](101, alert())
    await e["until"](lambda rows: {float(x["sl"] or 0) for x in rows} == {4133})
    await clock(10)
    await asyncio.sleep(1)
    assert len(is_open(await e["rows"]())) == 2


async def test_take_half_by_hand(engine):
    e = engine
    await e["rule"](lots=0.04)
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e, 3)
    await e["price"](4121)
    row = is_open(await e["rows"]())[0]
    ev = Event(topic=Topic.USER_COMMAND, trace_id="tr_half", producer="web", payload={
        "command_id": "cmd_half", "user_id": row["user_id"], "action": "take_half", "position_id": row["id"]})
    for _ in range(2):  # delivered twice: one half
        await e["r"].xadd(f"ps:stream:{Topic.USER_COMMAND}", {"e": ev.model_dump_json()})
    await e["until"](lambda rows: open_lots(rows) == [0.01, 0.01] and {float(x["sl"]) for x in is_open(rows)} == {4126})
    await e["until"](lambda rows: sorted(float(x["tp"] or 0) for x in is_open(rows)) == [0, 4116])


# ---------------------------------------------------------------- who may use it
async def test_everyone_else_is_a_plain_copier(engine):
    """The strategy is in this customer's settings, but they have no access: the channel's plan is copied."""
    e = engine
    await e["db"].execute("update users set algo_access = false")
    await e["rule"](lots=0.03)
    await e["price"](4126)
    await e["post"](101, alert())
    await e["until"](lambda rows: [x["tp"] and float(x["tp"]) for x in rows] == [4111, 4100, None])


async def test_taking_the_strategy_away_keeps_the_clock_of_its_open_trades(engine, clock, monkeypatch):
    monkeypatch.setattr(risk_service.strategy, "market_open", lambda *_: True)
    e = engine
    await e["price"](4126)
    await e["post"](101, alert())
    await filled(e)
    await e["db"].execute("update users set algo_access = false")
    await e["db"].execute("update copy_rules set limits = (limits - 'strategy') || $1 where id='rule_fx_paper'",
                          {"strategy_ended": datetime.now(timezone.utc).timestamp()})
    await asyncio.sleep(0.1)
    await e["post"](110, alert(sl="4134.00"))
    await e["until"](lambda rows: len(rows) == 4)
    await clock(241)
    await e["until"](lambda rows: {x["source_message_id"] for x in is_open(rows)} == {110})
