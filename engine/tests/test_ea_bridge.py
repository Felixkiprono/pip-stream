"""EA bridge connector: commands go out on the account's stream, answers come back as keys."""
import asyncio
import json
from datetime import timedelta

import pytest

from pipstream.common.events import TradeIntent, utcnow
from pipstream.services.execution_router.connectors import registry
from pipstream.services.execution_router.connectors.base import Connector, ConnectorError
from pipstream.services.execution_router.connectors.ea_bridge import MAGIC

from .conftest import wait_for


def intent(**kw):
    d = dict(idempotency_key="k", user_id="u", broker_account_id="b1", copy_rule_id="r", connector="ea_bridge",
             mode="live", action="open", signal_id="s", channel_id="c", source_message_id=7, symbol="XAUUSDm",
             side="buy", volume=0.1, sl=2340.0, tp=2360.0, tp_index=1, expires_at=utcnow() + timedelta(seconds=5))
    d.update(kw)
    return TradeIntent(**d)


class FakeRedis:
    def __init__(self):
        self.kv, self.streams = {}, {}

    async def get(self, k):
        return self.kv.get(k)

    async def set(self, k, v, ex=None):
        self.kv[k] = v

    async def xadd(self, k, fields, maxlen=None, approximate=True):
        self.streams.setdefault(k, []).append(fields)
        return "1-0"


class FakeEA:
    """Plays the web app + EA: picks up commands and answers them."""

    def __init__(self, r: FakeRedis, answer=None):
        self.r, self.seen = r, 0
        self.answer = answer or (lambda c: {"ok": True, "ticket": "5001", "price": 2349.4, "volume": c.get("volume")})

    async def run(self):
        for _ in range(200):
            cmds = self.r.streams.get("ps:acct:b1:ea:cmd", [])
            for f in cmds[self.seen:]:
                c = json.loads(f["c"])
                self.r.kv[f"ps:eares:b1:r:{c['id']}"] = json.dumps(self.answer(c))
            self.seen = len(cmds)
            await asyncio.sleep(0.01)


def online(r, now=1000.0):
    r.kv["ps:eares:b1:seen"] = str(now)


def make(r, now=1000.0, **kw):
    clock = {"t": now}

    async def sleep(s):
        clock["t"] += s
        await asyncio.sleep(0.002)

    c = registry.create("ea_bridge", redis=r, account_id="b1", prefix="ps", sleep=sleep, clock=lambda: clock["t"], **kw)
    return c, clock


async def test_open_modify_close_round_trip():
    r = FakeRedis()
    online(r)
    c, _ = make(r)
    assert isinstance(c, Connector)
    await c.connect({})
    ea = asyncio.create_task(FakeEA(r).run())
    res = await c.open(intent())
    assert res.ok and res.ticket == "5001" and res.price == 2349.4
    cmd = json.loads(r.streams["ps:acct:b1:ea:cmd"][0]["c"])
    assert cmd["action"] == "open" and cmd["side"] == "buy" and cmd["symbol"] == "XAUUSDm" and cmd["sl"] == 2340.0
    assert cmd["expires_ms"] > 1000 * 1000

    assert (await c.modify("5001", sl=2349.4, tp=None)).ok
    m = json.loads(r.streams["ps:acct:b1:ea:cmd"][1]["c"])
    assert m == {**m, "action": "modify", "ticket": "5001", "sl": 2349.4, "tp": None}
    res = await c.close("5001", volume=0.05)
    assert res.ok and res.ticket == "5001"
    assert json.loads(r.streams["ps:acct:b1:ea:cmd"][2]["c"])["volume"] == 0.05
    ea.cancel()


async def test_broker_rejection_is_reported():
    r = FakeRedis()
    online(r)
    c, _ = make(r)
    ea = asyncio.create_task(FakeEA(r, lambda cmd: {"ok": False, "error": "not enough money", "retcode": 10019}).run())
    res = await c.open(intent())
    assert not res.ok and res.error == "not enough money"
    ea.cancel()


async def test_offline_terminal_fails_fast_and_sends_nothing():
    r = FakeRedis()
    c, _ = make(r)
    with pytest.raises(ConnectorError, match="never checked in"):
        await c.open(intent())
    online(r, now=900.0)  # 100 s ago
    with pytest.raises(ConnectorError, match="offline"):
        await c.open(intent())
    assert r.streams == {}


async def test_no_answer_times_out_and_retry_does_not_double():
    r = FakeRedis()
    online(r)
    c, clock = make(r, ttl_s=1.0)
    i = intent()
    with pytest.raises(ConnectorError, match="did not answer"):
        await c.open(i)
    assert len(r.streams["ps:acct:b1:ea:cmd"]) == 1


async def test_state_specs_positions():
    r = FakeRedis()
    online(r)
    r.kv["ps:eares:b1:state"] = json.dumps({"balance": 1000, "equity": 990.5, "currency": "USD", "positions": [
        {"ticket": "5001", "symbol": "XAUUSDm", "side": "buy", "volume": 0.1, "open_price": 2349.4, "sl": 2340,
         "tp": 2360, "profit": -9.5, "magic": MAGIC},
        {"ticket": "77", "symbol": "EURUSDm", "side": "sell", "volume": 1, "open_price": 1.1, "magic": 0}]})
    r.kv["ps:eares:b1:specs"] = json.dumps({
        "XAUUSDm": {"point": 0.001, "tick_size": 0.001, "tick_value": 0.1, "contract_size": 100,
                    "volume_min": 0.01, "volume_max": 200, "volume_step": 0.01},
        "BTCUSDm": {"point": 0.01, "tick_size": 0.01, "tick_value": 0.01}})
    c, _ = make(r)
    pos = await c.positions()
    assert [p.ticket for p in pos] == ["5001"]  # the customer's own trade is left alone
    info = await c.account_info(["XAUUSD"])
    assert info.balance == 1000 and list(info.symbols) == ["XAUUSDm"]
    assert (await c.health()).ok


async def test_only_the_executor_can_queue_ea_commands(acl_redis):
    """The web app reads commands and writes answers; it can never create a command."""
    from redis.asyncio import Redis
    from redis.exceptions import NoPermissionError

    ex = Redis.from_url(acl_redis["url"]("executor"), decode_responses=True)
    web = Redis.from_url(acl_redis["url"]("laravel"), decode_responses=True)
    key = "ps:acct:bk9:ea:cmd"
    await ex.xadd(key, {"c": "{}"}, maxlen=500, approximate=True)
    assert len(await web.xrevrange(key, "+", "-", count=5)) == 1
    with pytest.raises(NoPermissionError):
        await web.xadd(key, {"c": "{}"})
    await web.set("ps:eares:bk9:r:abc", "{}")
    assert await ex.get("ps:eares:bk9:r:abc") == "{}"
    with pytest.raises(NoPermissionError):
        await ex.set("ps:eares:bk9:r:abc", "x")  # the executor only reads answers
    await ex.aclose()
    await web.aclose()


async def test_connection_test_and_demo_test_order(acl_redis, test_db, keys):
    """'Test connection' + 'Test order' from the app, run by the executor against a stand-in EA."""
    import time as _time

    from redis.asyncio import Redis

    from pipstream.common.db import create_pool, migrate
    from pipstream.common.service import build_context, close_context
    from pipstream.common.settings import Settings
    from pipstream.services.execution_router.service import ExecutionRouter

    pool = await create_pool(test_db)
    await migrate(pool)
    await pool.execute("insert into connectors (name, kind) values ('ea_bridge', 'cfd') on conflict do nothing")
    await pool.execute("insert into users (id, email, name) values ('u1', 'a@b.c', 'A')")
    await pool.execute("insert into broker_accounts (id, user_id, connector, label) values ('bk1', 'u1', 'ea_bridge', 'MT5')")

    web = Redis.from_url(acl_redis["url"]("laravel"), decode_responses=True)  # plays the web app + EA
    await web.set("ps:eares:bk1:seen", str(_time.time()))
    state = {"balance": 10000, "equity": 10000, "currency": "USD", "trade_allowed": True, "demo": True, "positions": []}
    await web.set("ps:eares:bk1:state", json.dumps(state))
    await web.set("ps:eares:bk1:specs", json.dumps({"EURUSDm": {"point": 0.00001, "tick_size": 0.00001, "tick_value": 1,
                                                                "volume_min": 0.01, "volume_step": 0.01}}))
    seen_cmds = []

    async def ea():
        done = set()
        while True:
            for _id, f in reversed(await web.xrevrange("ps:acct:bk1:ea:cmd", "+", "-", count=20)):
                c = json.loads(f["c"])
                if c["id"] in done:
                    continue
                done.add(c["id"])
                seen_cmds.append(c)
                await web.set("ps:eares:bk1:seen", str(_time.time()))
                await web.set(f"ps:eares:bk1:r:{c['id']}", json.dumps(
                    {"ok": True, "ticket": "9001" if c["action"] == "open" else c.get("ticket"), "price": 1.0851}))
            await asyncio.sleep(0.02)

    s = Settings(redis_url=acl_redis["url"]("executor"), database_url=test_db, **keys)
    c = await build_context("executor", s)
    task = asyncio.create_task(ea())
    try:
        router = ExecutionRouter(c)
        await router.run_test("bk1", "t1", order=False)
        out = json.loads(await web.get("ps:acct:bk1:test:t1"))
        assert out["state"] == "done" and out["ok"], out
        assert [s["name"] for s in out["steps"]] == ["Terminal answered", "Account", "Algo Trading on"]
        assert seen_cmds[0]["action"] == "ping"

        await router.run_test("bk1", "t2", order=True)
        out = json.loads(await web.get("ps:acct:bk1:test:t2"))
        assert out["ok"], out
        assert [c["action"] for c in seen_cmds[1:]] == ["ping", "open", "close"]
        assert seen_cmds[2]["symbol"] == "EURUSDm" and seen_cmds[2]["volume"] == 0.01

        # real-money accounts never get a test order
        await web.set("ps:eares:bk1:state", json.dumps({**state, "demo": False}))
        await router.run_test("bk1", "t3", order=True)
        out = json.loads(await web.get("ps:acct:bk1:test:t3"))
        assert not out["ok"] and "demo accounts only" in out["steps"][-1]["detail"]
        assert [c["action"] for c in seen_cmds].count("open") == 1
    finally:
        task.cancel()
        await close_context(c)
        await web.aclose()
        await pool.close()


async def test_router_retries_followups_but_never_opens_when_terminal_was_offline(acl_redis, test_db, keys):
    """Terminal offline: a modify is sent again once it is back; an open fails at once and is never re-sent."""
    import time as _time

    from redis.asyncio import Redis

    from pipstream.common.db import create_pool, migrate
    from pipstream.common.events import Event, Topic
    from pipstream.common.service import build_context, close_context
    from pipstream.common.settings import Settings
    from pipstream.common.signing import IntentSigner
    from pipstream.services.execution_router.service import ExecutionRouter

    pool = await create_pool(test_db)
    await migrate(pool)
    await pool.execute("insert into connectors (name, kind) values ('ea_bridge', 'cfd') on conflict do nothing")
    await pool.execute("insert into users (id, email, name) values ('u1', 'a@b.c', 'A')")
    await pool.execute("insert into broker_accounts (id, user_id, connector, label) values ('b1', 'u1', 'ea_bridge', 'MT5')")
    web = Redis.from_url(acl_redis["url"]("laravel"), decode_responses=True)
    await web.set("ps:eares:b1:seen", str(_time.time() - 600))  # offline for 10 minutes
    seen = []

    async def ea():
        done = set()
        while True:
            if await web.get("ps:eares:x:online") == "1":
                await web.set("ps:eares:b1:seen", str(_time.time()))
            for _id, f in reversed(await web.xrevrange("ps:acct:b1:ea:cmd", "+", "-", count=20)):
                c = json.loads(f["c"])
                if c["id"] not in done:
                    done.add(c["id"])
                    seen.append(c["action"])
                    await web.set(f"ps:eares:b1:r:{c['id']}", json.dumps({"ok": True, "ticket": c.get("ticket")}))
            await asyncio.sleep(0.02)

    s = Settings(redis_url=acl_redis["url"]("executor"), database_url=test_db, router_followup_retry_s="0.4,0.4,0.4",
                 **keys)
    c = await build_context("executor", s)
    task = asyncio.create_task(ea())
    signer = IntentSigner(keys["intent_signing_key"])
    try:
        router = ExecutionRouter(c)
        for i in (intent(user_id="u1", idempotency_key="m1", action="modify", ticket="77", sl=2349.0),
                  intent(user_id="u1", idempotency_key="o1")):
            i = signer.sign(i.model_copy(update={"expires_at": signer.expiry()}))
            await router.handle(Event(topic=Topic.TRADE_INTENT, trace_id="tr", producer="risk",
                                      payload=i.model_dump(mode="json")))
        opened = await pool.fetchrow("select status, error from orders where action='open'")
        assert opened["status"] == "failed" and "offline" in opened["error"]
        assert await pool.fetchval("select count(*) from orders where action='modify'") == 0  # waiting to retry
        await web.set("ps:eares:x:online", "1")

        async def modified():
            return await pool.fetchval("select status from orders where action='modify'")
        assert await wait_for(modified, timeout=5) == "executed"
        assert seen == ["modify"]  # the open never reached the terminal
    finally:
        task.cancel()
        await close_context(c)
        await web.aclose()
        await pool.close()


async def test_open_reports_caveat_when_broker_refused_the_stops():
    """MT4 opens first and adds SL/TP after; a refused SL comes back ok with an error text."""
    r = FakeRedis()
    online(r)
    c, _ = make(r)
    ea = asyncio.create_task(FakeEA(r, answer=lambda cmd: {
        "ok": True, "ticket": "5001", "price": 2349.4, "volume": 0.1, "retcode": 130,
        "error": "opened, but SL/TP not set: invalid stops (SL/TP too close or wrong side)"}).run())
    res = await c.open(intent())
    ea.cancel()
    assert res.ok and res.ticket == "5001" and res.error is None
    assert "SL/TP not set" in res.raw["warning"]


@pytest.mark.parametrize("second_try_ok", [True, False])
async def test_router_never_claims_a_stop_loss_the_broker_refused(acl_redis, test_db, keys, second_try_ok):
    """Stops refused on open: the router tries them once more; still refused, the trade is reported
    open with no SL/TP and the reason, so the customer is told it is unprotected."""
    import time as _time

    from redis.asyncio import Redis

    from pipstream.common.db import create_pool, migrate
    from pipstream.common.events import Event, Topic
    from pipstream.common.service import build_context, close_context
    from pipstream.common.settings import Settings
    from pipstream.common.signing import IntentSigner
    from pipstream.services.execution_router.service import ExecutionRouter

    acct = f"bst{int(second_try_ok)}"
    pool = await create_pool(test_db)
    await migrate(pool)
    await pool.execute("insert into connectors (name, kind) values ('ea_bridge', 'cfd') on conflict do nothing")
    await pool.execute("insert into users (id, email, name) values ('u1', 'a@b.c', 'A') on conflict do nothing")
    await pool.execute("insert into broker_accounts (id, user_id, connector, label) values ($1, 'u1', 'ea_bridge', 'MT4') "
                       "on conflict do nothing", acct)
    web = Redis.from_url(acl_redis["url"]("laravel"), decode_responses=True)
    seen = []

    async def ea():
        done = set()
        while True:
            await web.set(f"ps:eares:{acct}:seen", str(_time.time()))
            for _id, f in reversed(await web.xrevrange(f"ps:acct:{acct}:ea:cmd", "+", "-", count=20)):
                c = json.loads(f["c"])
                if c["id"] in done:
                    continue
                done.add(c["id"])
                seen.append(c)
                if c["action"] == "open":
                    res = {"ok": True, "ticket": "4401", "price": 2349.4, "volume": 0.1, "retcode": 130,
                           "error": "opened, but SL/TP not set: invalid stops (SL/TP too close or wrong side)"}
                else:
                    res = {"ok": second_try_ok, "ticket": c.get("ticket"), "retcode": 0 if second_try_ok else 130,
                           "error": "" if second_try_ok else "invalid stops (SL/TP too close or wrong side)"}
                await web.set(f"ps:eares:{acct}:r:{c['id']}", json.dumps(res))
            await asyncio.sleep(0.02)

    s = Settings(redis_url=acl_redis["url"]("executor"), database_url=test_db, **keys)
    c = await build_context("executor", s)
    task = asyncio.create_task(ea())
    signer = IntentSigner(keys["intent_signing_key"])
    got = []
    real_publish = c.bus.publish

    async def spy(topic, payload, **kw):
        got.append((topic, payload))
        return await real_publish(topic, payload, **kw)

    c.bus.publish = spy
    try:
        router = ExecutionRouter(c)
        i = intent(user_id="u1", broker_account_id=acct, idempotency_key=f"o-stops-{second_try_ok}")
        i = signer.sign(i.model_copy(update={"expires_at": signer.expiry()}))
        await router.handle(Event(topic=Topic.TRADE_INTENT, trace_id="tr", producer="risk", payload=i.model_dump(mode="json")))
        assert [x["action"] for x in seen] == ["open", "modify"]
        assert seen[1]["ticket"] == "4401" and seen[1]["sl"] == 2340.0 and seen[1]["tp"] == 2360.0
        topic, tr = [g for g in got if g[0] in (Topic.TRADE_EXECUTED, Topic.TRADE_FAILED)][-1]
        assert topic == Topic.TRADE_EXECUTED and tr.ticket == "4401"
        if second_try_ok:
            assert (tr.sl, tr.tp, tr.error) == (2340.0, 2360.0, None)
        else:
            assert tr.sl is None and tr.tp is None and "SL/TP not set" in tr.error
    finally:
        task.cancel()
        await close_context(c)
        await web.aclose()
        await pool.close()
