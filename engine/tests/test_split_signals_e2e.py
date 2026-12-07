"""Signals in pieces, end to end on the practice account (Gold Hunter ICT's real post sequence):

  "XAUUSD BUY NOW"                    -> 3 x 0.01 bought at once, safety SL 100 pips, no TPs
  SIGNAL ALERT (SL 3483, TP 3511 / 3520 / Open), 40 s later
                                      -> nothing new opened; SL/TPs set on the 3 trades (runner last)
  "+95pips ... lock in half your profits and shift to BE+"
                                      -> TP1 trade closed, the other two to entry + 10 pips
  "Close your runners now" (a reply to the alert)
                                      -> the rest closed (the alert's id leads to the NOW trades)

Also: no alert within the wait -> trades stay on the safety SL and the customer is told
(levels_missing); with "Enter on NOW" off the first post is skipped and the alert opens as before."""
from __future__ import annotations

import asyncio
import json
import os
from pathlib import Path

import pytest
from redis.asyncio import Redis

from pipstream.apps import executor as executor_app
from pipstream.apps import intake as intake_app
from pipstream.apps import risk as risk_app
from pipstream.common.db import create_pool, migrate
from pipstream.common.events import Event, TgMessage, Topic
from pipstream.common.service import build_context, close_context
from pipstream.common.settings import Settings
from pipstream.devtools.seed import seed

from .conftest import wait_for

ROOT = Path(__file__).resolve().parents[1]
CH, CHAT = "ch_fx_demo", -1001000000002
ALERT = ("SIGNAL ALERT\n\nASSET :XAUUSD\nORDER TYPE: BUY XAUUSD\nPRICE @3492\nSL : 3483.00\n\nTP : 3511.00\n"
         "TP : 3520.00\nTP : Open\n\nApply Proper Money Management")
LOCK = ("Yummmmmy 😋\n+95pips running now ✅\n\nScalpers, lock in half your profits and shift to BE+ as we head "
        "toward our first checkpoint.\nHold steady, fam we're gliding smooth! ☺️📈💙")


@pytest.fixture
async def stack(acl_redis, test_db, keys, tmp_path):
    for k in [k for k in os.environ if k.startswith(("PS_MT5_", "PS_DERIV_"))]:
        os.environ.pop(k)
    replay = tmp_path / "posts.jsonl"
    replay.write_text("")
    pool = await create_pool(test_db)
    await migrate(pool)
    await seed(pool, str(ROOT / "config/pipstream.yaml"), keys["executor_public_key"])
    await pool.execute("update copy_rules set fixed_lots = 0.03, tp_split = 'equal', "
                       "limits = limits || '{\"enter_on_now\": true}' where id = 'rule_fx_paper'")
    await pool.execute("update parser_profiles set config = config || '{\"followups_without_reply\": true}' "
                       "where id = 'pp_generic'")
    admin = Redis.from_url(acl_redis["url"]("admin"), decode_responses=True)
    await admin.flushall()
    ctxs, tasks = [], []

    async def start(name, main):
        c = await build_context(name, Settings(
            redis_url=acl_redis["url"](name), database_url=test_db, router_snapshot_interval_s=1,
            ingestor_source="replay", ingestor_replay_file=str(replay), risk_now_wait_s=4, **keys))
        ctxs.append(c)
        tasks.append(asyncio.create_task(main(c), name=name))

    await start("risk", risk_app.main)
    await start("executor", executor_app.main)
    await wait_for(lambda: admin.exists("ps:acct:ba_paper:info"), timeout=10)
    await start("intake", lambda c: intake_app.main(c, http=False))
    yield {"db": pool, "redis": admin}
    for c in ctxs:
        c.stop.set()
        c.bus.stop()
    await asyncio.wait(tasks, timeout=5)
    for t in tasks:
        if t.done() and not t.cancelled() and t.exception():
            raise t.exception()
        t.cancel()
    for c in ctxs:
        await close_context(c)
    await pool.close()
    await admin.aclose()


async def post(r: Redis, msg: int, text: str, reply_to: int | None = None) -> None:
    m = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=msg,
                  reply_to_id=reply_to, text=text)
    ev = Event(topic=Topic.TG_MESSAGE_NEW, trace_id=f"tr_{msg}", producer="intake",
               payload=m.model_dump(mode="json"))
    await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_NEW}", {"e": ev.model_dump_json()})


async def legs(db, msg: int):
    return [dict(x) for x in await db.fetch(
        "select tp_index, status, volume, open_price, sl, tp, profit from positions "
        "where channel_id=$1 and source_message_id=$2 order by tp_index", CH, msg)]


async def limits(r: Redis) -> list[dict]:
    return [json.loads(f["e"])["payload"] for _id, f in await r.xrange("ps:stream:risk.limit_hit")]


async def test_buy_now_then_alert_then_lock_half(stack):
    db, r = stack["db"], stack["redis"]

    # 3:00:00 "XAUUSD BUY NOW": bought straight away, safety SL 100 pips below
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 901, "XAUUSD BUY NOW")
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=901"), timeout=15)
    ls = await legs(db, 901)
    assert [float(x["volume"]) for x in ls] == [0.01, 0.01, 0.01]
    assert {float(x["sl"]) for x in ls} == {3481.8} and all(x["tp"] is None for x in ls)

    # 3:00:40 the SIGNAL ALERT completes those trades; nothing new is opened
    await r.set("ps:quote:XAUUSD", "3494.9")
    await post(r, 902, ALERT)

    async def completed():
        return {float(x["sl"]) for x in await legs(db, 901)} == {3483.0}
    await wait_for(completed, timeout=15)
    await asyncio.sleep(0.5)
    ls = await legs(db, 901)
    assert [None if x["tp"] is None else float(x["tp"]) for x in ls] == [3511.0, 3520.0, None]  # TP1, TP2, runner
    assert await db.fetchval("select count(*) from positions where symbol like 'XAUUSD%'") == 3

    # 3:18 "lock in half your profits and shift to BE+": TP1 trade banked, the rest at entry + 10 pips
    await r.set("ps:quote:XAUUSD", "3501.3")
    await post(r, 903, LOCK)

    async def locked():
        ls = await legs(db, 901)
        return ls[0]["status"] == "closed" and {float(x["sl"]) for x in ls[1:]} == {3492.8}
    await wait_for(locked, timeout=15)
    assert float((await legs(db, 901))[0]["profit"]) == pytest.approx(9.5)

    # "Close your runners now", as a reply to the alert: reaches the NOW trades
    await r.set("ps:quote:XAUUSD", "3527.8")
    await post(r, 904, "TP2 smashed ✅ +360pips 🔥\nClose your runners now, well done fam", reply_to=902)
    await wait_for(lambda: db.fetchval("select bool_and(status = 'closed') from positions where source_message_id=901"),
                   timeout=15)
    total = await db.fetchval("select sum(profit) from positions where source_message_id=901")
    assert float(total) == pytest.approx(9.5 + 36.0 * 2)
    assert not any(p["limit"] == "levels_missing" for p in await limits(r))


async def test_no_alert_keeps_safety_sl_and_tells_the_customer(stack):
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 911, "XAUUSD BUY NOW")
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=911"), timeout=15)

    async def told():
        return [p for p in await limits(r) if p["limit"] == "levels_missing"]
    await wait_for(told, timeout=20)
    (note,) = await told()
    assert "3481.8" in note["detail"] and note["user_id"] == "usr_owner"
    ls = await legs(db, 911)
    assert all(x["status"] == "open" and float(x["sl"]) == 3481.8 for x in ls)  # kept on the safety SL


async def test_enter_on_now_off_waits_for_the_alert(stack):
    db, r = stack["db"], stack["redis"]
    await db.execute("update copy_rules set limits = limits - 'enter_on_now' where id = 'rule_fx_paper'")
    await r.set("ps:quote:XAUUSD", "3494.9")
    await post(r, 921, "XAUUSD BUY NOW")

    async def skipped():
        return any(p["limit"] == "levels_to_follow" for p in await limits(r))
    await wait_for(skipped, timeout=15)
    assert await db.fetchval("select count(*) from positions") == 0

    await post(r, 922, ALERT)  # opens as before: one leg per TP plus the runner
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=922"), timeout=15)
    ls = await legs(db, 922)
    assert [None if x["tp"] is None else float(x["tp"]) for x in ls] == [3511.0, 3520.0, None]
    assert {float(x["sl"]) for x in ls} == {3483.0}


async def test_alert_identical_to_an_earlier_one_still_completes_the_now_trades(stack):
    """The channel reposts the same alert numbers after a NOW post: the duplicate guard must not
    throw away the SL/TP update (it used to skip it as "repeat signal")."""
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "3491.8")
    await post(r, 950, ALERT)  # copied normally: 3 trades
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=950"), timeout=15)
    await post(r, 951, "XAUUSD BUY NOW")
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=951"), timeout=15)
    await post(r, 952, ALERT)  # same numbers as 950, within the duplicate window

    async def completed():
        return {float(x["sl"]) for x in await legs(db, 951)} == {3483.0}
    await wait_for(completed, timeout=15)
    assert await db.fetchval("select count(*) from positions where symbol like 'XAUUSD%'") == 6


async def test_trader_safety_late_post_price_through_sl_and_open_signal_limit(stack):
    """What a trader expects from an automated copier:
    - a signal that reaches us minutes late (restart, backlog) is not traded at today's price;
    - a signal whose SL price already went through is not opened;
    - "at most N trades open" counts signals: a TP1/TP2/runner split is one trade."""
    from datetime import datetime, timedelta, timezone
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "3491.8")

    old = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=960, text=ALERT,
                    posted_at=datetime.now(timezone.utc) - timedelta(minutes=12))
    ev = Event(topic=Topic.TG_MESSAGE_NEW, trace_id="tr_960", producer="intake", payload=old.model_dump(mode="json"))
    await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_NEW}", {"e": ev.model_dump_json()})
    await wait_for(lambda: _has_limit(r, "stale_signal"), timeout=15)

    await r.set("ps:quote:XAUUSD", "3482.0")  # below the alert's SL 3483
    await post(r, 961, ALERT.replace("3511.00", "3512.00"))
    await wait_for(lambda: _has_limit(r, "price_beyond_sl"), timeout=15)
    assert await db.fetchval("select count(*) from positions") == 0

    await r.set("ps:quote:XAUUSD", "3491.8")
    await stack["db"].execute("update copy_rules set limits = limits || '{\"max_open_trades\": 2}' where id = 'rule_fx_paper'")
    await stack["redis"].xadd("ps:stream:config.changed", {"e": Event(topic=Topic.CONFIG_CHANGED, trace_id="t", producer="laravel",
                              payload={"entity": "copy_rule", "entity_id": "rule_fx_paper"}).model_dump_json()})
    await asyncio.sleep(0.5)
    await post(r, 962, ALERT.replace("3511.00", "3513.00"))   # 3 legs = 1 signal
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=962"), timeout=15)
    await post(r, 963, ALERT.replace("3511.00", "3514.00"))   # 2nd signal: still allowed
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=963"), timeout=15)
    await post(r, 964, ALERT.replace("3511.00", "3515.00"))   # 3rd signal: over the limit of 2
    await wait_for(lambda: _has_limit(r, "max_open_trades"), timeout=15)
    assert await db.fetchval("select count(*) from positions where source_message_id=964") == 0


async def _has_limit(r: Redis, name: str) -> bool:
    return any(x.get("limit") == name for x in await limits(r))
