"""The whole system with the real EA: a Telegram post goes through the engine, Redis and the real web app
(`/ea/v1/sync`, php artisan serve) into the EA's own code (resources/ea/PipStream.mq4 and .mq5), which trades at
a simulated broker (tests/mt). These are the cases of the MT4 demo checklist, on both platforms, plus several
members copying one channel side by side. Needs php with vendor/ installed and g++."""
from __future__ import annotations

import asyncio
import base64
import hashlib
import json
import os
import re
import secrets
import shutil
import subprocess
from pathlib import Path
from urllib.parse import urlparse

import pytest
from redis.asyncio import Redis

from pipstream.apps import executor as executor_app
from pipstream.apps import intake as intake_app
from pipstream.apps import risk as risk_app
from pipstream.common.db import create_pool
from pipstream.common.events import Event, TgMessage, Topic
from pipstream.common.service import build_context, close_context
from pipstream.common.settings import Settings
from pipstream.devtools.seed import seed

from .conftest import _free_port, wait_for
from .mt.terminal import Terminal, build
from .test_split_signals_e2e import CH, CHAT, ROOT, post

WEB = ROOT.parent
GOLD = "XAUUSDm"
BUY, SELL, BUY_LIMIT, SELL_LIMIT, BUY_STOP, SELL_STOP = range(6)
pytestmark = pytest.mark.skipif(not (shutil.which("php") and shutil.which("g++") and (WEB / "vendor").is_dir()),
                                reason="needs php, vendor/ and g++")


class Member:
    """One customer: an account in PipStream and a MetaTrader linked to it."""

    def __init__(self, world: "World", name: str, term: Terminal):
        self.w, self.id, self.term = world, f"ba_{name}", term

    async def rows(self, msg: int | None = None) -> list[dict]:
        return [dict(r) for r in await self.w.db.fetch(
            "select * from positions where broker_account_id=$1 and ($2::bigint is null or source_message_id=$2) "
            "order by source_message_id, tp_index, opened_at", self.id, msg)]

    async def until(self, fn, timeout: float = 15) -> list[dict]:
        """Wait until the live orders in the terminal look right, and return them."""
        seen: list = []

        async def ok():
            seen[:] = await self.term.orders()
            return fn(seen)
        try:
            await wait_for(ok, timeout=timeout)
        except AssertionError:
            raise AssertionError(f"{self.id}: terminal has {seen}, refused {await self.w.refused()}") from None
        return seen

    async def booked(self, fn, timeout: float = 15) -> list[dict]:
        """The same for what PipStream has recorded."""
        seen: list = []

        async def ok():
            seen[:] = await self.rows()
            return fn(seen)
        try:
            await wait_for(ok, timeout=timeout)
        except AssertionError:
            raise AssertionError(f"{self.id}: PipStream has {seen}") from None
        return seen

    async def quiet(self, secs: float = 2.5) -> list[dict]:
        """Give a post that must do nothing the time to do something."""
        await asyncio.sleep(secs)
        return await self.term.orders()


class World:
    db = redis = None

    def __init__(self):
        self.members: dict[str, Member] = {}
        self.msg = 100

    def on(self) -> list[Member]:
        return [m for m in self.members.values() if hasattr(m.term, "p")]

    async def post(self, text: str, reply: int | None = None) -> int:
        self.msg += 1
        await post(self.redis, self.msg, text, reply)
        return self.msg

    async def edit(self, msg: int, text: str) -> None:
        m = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=msg, text=text, edit_version=1)
        ev = Event(topic=Topic.TG_MESSAGE_EDITED, trace_id=f"tr_{msg}_e", producer="intake", payload=m.model_dump(mode="json"))
        await self.redis.xadd(f"ps:stream:{Topic.TG_MESSAGE_EDITED}", {"e": ev.model_dump_json()})

    async def refused(self) -> list[str]:
        out = []
        for t in ("risk.limit_hit", "signal.rejected", "trade.failed"):
            for _i, f in await self.redis.xrange(f"ps:stream:{t}"):
                p = json.loads(f["e"])["payload"]
                out.append(str(p.get("limit") or p.get("reason") or p.get("error")))
        return out

    async def says(self, *words: str) -> None:
        async def ok():
            return any(word in x for x in await self.refused() for word in words)
        try:
            await wait_for(ok, timeout=15)
        except AssertionError:
            raise AssertionError(f"none of {words} in {await self.refused()}") from None

    async def quote(self, bid: float, symbol: str = GOLD, spread: float = 0.3) -> None:
        for m in self.on():
            await m.term.quote(symbol, bid, spread)

    async def fresh(self) -> None:
        """Wait until the engine sees the terminals' prices of right now."""
        for m in self.on():
            want = (await m.term.do())["quotes"][GOLD]

            async def ok():
                have = json.loads(await self.redis.get(f"ps:quote:acct:{m.id}") or "{}").get(GOLD)
                return have is not None and abs(have - want) < 1e-6
            await wait_for(ok, timeout=10)


@pytest.fixture
async def world(acl_redis, passwords, test_db, keys, tmp_path):
    for k in [k for k in os.environ if k.startswith(("PS_MT5_", "PS_DERIV_"))]:
        os.environ.pop(k)
    u = urlparse(test_db)
    env = {**os.environ, "APP_ENV": "local", "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
           "APP_DEBUG": "true", "DB_CONNECTION": "pgsql", "DB_HOST": u.hostname, "DB_PORT": str(u.port), "DB_DATABASE": u.path[1:],
           "DB_USERNAME": u.username, "DB_PASSWORD": u.password or "", "REDIS_HOST": "127.0.0.1", "REDIS_PORT": str(acl_redis["port"]),
           "PS_REDIS_PASSWORD_LARAVEL": passwords["laravel"], "CACHE_STORE": "redis", "SESSION_DRIVER": "array",
           "QUEUE_CONNECTION": "sync", "MAIL_MAILER": "array", "LOG_CHANNEL": "stderr", "PHP_CLI_SERVER_WORKERS": "4"}
    admin = Redis.from_url(acl_redis["url"]("admin"), decode_responses=True)
    await admin.flushall()
    r = await asyncio.to_thread(subprocess.run, ["php", "artisan", "migrate", "--force"], cwd=WEB, env=env, capture_output=True, text=True)
    assert r.returncode == 0, r.stdout[-2000:] + r.stderr[-2000:]
    pool = await create_pool(test_db)
    await seed(pool, str(ROOT / "config/pipstream.yaml"), keys["executor_public_key"])
    await pool.execute("insert into connectors (name, kind) values ('ea_bridge', 'cfd') on conflict do nothing")
    await pool.execute("update copy_rules set enabled = false")
    await pool.execute("update parser_profiles set config = config || '{\"followups_without_reply\": true}' where id = 'pp_generic'")
    port = _free_port()
    log = open(tmp_path / "web.log", "w")
    web = subprocess.Popen(["php", "artisan", "serve", "--no-reload", f"--port={port}"], cwd=WEB, env=env, stdout=log,
                           stderr=log, start_new_session=True)

    async def up():
        try:
            _r, s = await asyncio.open_connection("127.0.0.1", port)
            s.close()
            return True
        except OSError:
            return False
    await wait_for(up)

    w = World()
    w.db, w.redis = pool, admin
    replay = tmp_path / "posts.jsonl"
    replay.write_text("")
    ctxs, tasks = [], []

    async def join(name: str, platform: str = "mt4", lots: float = 0.03, algo: bool = False, start: bool = True, **limits) -> Member:
        key = "psk_" + secrets.token_hex(20)
        await pool.execute("insert into users (id, email, name, role, algo_access) values ($1, $2, $1, 'customer', $3)",
                           f"usr_{name}", f"{name}@example.com", algo)
        await pool.execute("insert into billing_subscriptions (id, user_id, plan_id, status, provider) "
                           "values ($1, $2, 'experiment', 'trialing', 'seed')", f"bsub_{name}", f"usr_{name}")
        await pool.execute("insert into subscriptions (user_id, channel_id) values ($1, $2)", f"usr_{name}", CH)
        await pool.execute("insert into broker_accounts (id, user_id, connector, label, symbol_map) values ($1, $2, 'ea_bridge', $1, $3)",
                           f"ba_{name}", f"usr_{name}", {"_platform": platform, "_ea_key_hash": hashlib.sha256(key.encode()).hexdigest()})
        await pool.execute(
            "insert into copy_rules (id, user_id, channel_id, broker_account_id, mode, sizing_mode, fixed_lots, max_lot, tp_split, limits) "
            "values ($1, $2, $3, $4, 'live', 'fixed', $5, 1.0, 'equal', $6)", f"rule_{name}", f"usr_{name}", CH, f"ba_{name}", lots, limits)
        term = Terminal(build(platform), f"http://127.0.0.1:{port}", key)
        m = w.members[name] = Member(w, name, term)
        if start:
            await term.start()
            await wait_for(lambda: admin.exists(f"ps:quote:acct:{m.id}"), timeout=15)
        return m
    w.join = join

    async def run() -> None:
        for name, main in (("risk", risk_app.main), ("executor", executor_app.main),
                           ("intake", lambda c: intake_app.main(c, http=False))):
            c = await build_context(name, Settings(
                redis_url=acl_redis["url"](name), database_url=test_db, router_snapshot_interval_s=1,
                ingestor_source="replay", ingestor_replay_file=str(replay), risk_now_wait_s=6, **keys))
            ctxs.append(c)
            tasks.append(asyncio.create_task(main(c), name=name))
            if name == "executor":
                for m in w.on():
                    await wait_for(lambda: admin.exists(f"ps:acct:{m.id}:info"), timeout=10)
    w.run = run
    yield w
    for c in ctxs:
        c.stop.set()
        c.bus.stop()
    if tasks:
        await asyncio.wait(tasks, timeout=5)
    for m in w.on():
        await m.term.stop()
    os.killpg(web.pid, 15)
    web.wait()
    failed = [t.exception() for t in tasks if t.done() and not t.cancelled() and t.exception()]
    for t in tasks:
        t.cancel()
    for c in ctxs:
        await close_context(c)
    await pool.close()
    await admin.aclose()
    if failed:
        raise failed[0]
    errors = [x for x in (tmp_path / "web.log").read_text().splitlines() if ".ERROR" in x]
    assert not errors, errors[:3]


def levels(orders: list[dict]) -> list[tuple]:
    return sorted((o["lots"], o["sl"], o["tp"]) for o in orders)


@pytest.mark.parametrize("platform", ["mt4", "mt5"])
async def test_checklist_signals_and_follow_ups(world, platform):
    """Cases 1 to 5, 7 to 9: what a post opens, and what the replies to it change."""
    w = world
    m = await w.join("a", platform)
    await w.run()

    # 1. market buy, three targets
    one = await w.post("XAUUSD BUY 4100\nSL 4090\nTP1 4105\nTP2 4110\nTP3 4120")
    got = await m.until(lambda o: len(o) == 3)
    assert levels(got) == [(0.01, 4090, 4105), (0.01, 4090, 4110), (0.01, 4090, 4120)]
    assert {(o["type"], o["symbol"], o["magic"]) for o in got} == {(BUY, GOLD, 770077)}
    assert all(f"ps{one}t" in o["comment"] for o in got)
    await m.booked(lambda r: len(r) == 3 and all(float(x["open_price"]) == 4100.3 for x in r))

    # 2. move SL to entry
    await w.quote(4103)
    await w.fresh()
    await w.post("Move SL to entry", one)
    await m.until(lambda o: {x["sl"] for x in o} == {4100.3})

    # 3. close half: the nearest target's trade closes in full, and what it made is booked
    await w.post("Close half", one)
    got = await m.until(lambda o: len(o) == 2)
    assert {o["tp"] for o in got} == {4110, 4120}
    r = await m.booked(lambda r: [x["status"] for x in r] == ["closed", "open", "open"])
    assert float(r[0]["profit"]) == pytest.approx(2.7) and float(r[0]["close_price"]) == 4103

    # 4. close all
    await w.post("Close all now", one)
    await m.until(lambda o: not o)
    r = await m.booked(lambda r: all(x["status"] == "closed" for x in r))
    assert sum(float(x["profit"]) for x in r) == pytest.approx(8.1)

    # 5. two sell limits, then taken back
    await w.quote(4100)
    await w.fresh()
    five = await w.post("XAUUSD SELL LIMIT 4108\nSL 4116\nTP1 4095\nTP2 4088")
    got = await m.until(lambda o: len(o) == 2)
    assert {(o["type"], o["open"]) for o in got} == {(SELL_LIMIT, 4108)}
    assert levels(got) == [(0.01, 4116, 4088), (0.02, 4116, 4095)]
    await w.post("cancel all pending", five)
    await m.until(lambda o: not o)

    # 7. targets in pips: gold counts 1 pip = 0.10
    await w.post("GOLD BUY 4100\nSL 50 pips\nTP 30 pips\nTP 60 pips")
    got = await m.until(lambda o: len(o) == 2)
    assert levels(got) == [(0.01, 4095, 4106), (0.02, 4095, 4103)]
    await w.post("Close all now", w.msg)
    await m.until(lambda o: not o)


@pytest.mark.parametrize("platform", ["mt4", "mt5"])
async def test_checklist_lots_repeats_and_edits(world, platform):
    """Cases 6, 8 to 12 and 14."""
    w = world
    m = await w.join("a", platform)
    await w.db.execute("update copy_rules set limits = limits || '{\"use_signal_lots\": true}' where id = 'rule_a'")
    await w.run()

    # 6. buy stop, one target: it fills when price gets there and PipStream still follows it
    await w.post("XAUUSD BUY STOP 4108 SL 4098 TP 4125")
    (o,) = await m.until(lambda o: len(o) == 1)
    assert (o["type"], o["open"], o["lots"], o["sl"], o["tp"]) == (BUY_STOP, 4108, 0.03, 4098, 4125)
    await w.quote(4109)
    await m.until(lambda o: [x["type"] for x in o] == [BUY])
    await w.post("Close all now", w.msg)
    await m.until(lambda o: not o)
    await w.quote(4100)
    await w.fresh()

    # 8. lot size in the post
    await w.post("XAUUSD SELL 4100 SL 4108 TP 4092 USE 0.02 LOT")
    (o,) = await m.until(lambda o: len(o) == 1)
    assert (o["type"], o["lots"]) == (SELL, 0.02)
    await w.post("Close all now", w.msg)
    await m.until(lambda o: not o)

    # 9. emoji and a broker suffix; 10. the same text again opens nothing
    text = "🔥 XAUUSDm SELL NOW 🔥\n📍Entry: 4100\n🛑 SL: 4109\n✅ TP1: 4094\n✅ TP2: 4088"
    nine = await w.post(text)
    got = await m.until(lambda o: len(o) == 2)
    assert {(o["type"], o["sl"]) for o in got} == {(SELL, 4109)} and {o["tp"] for o in got} == {4094, 4088}
    await w.post(text)
    assert len(await m.quiet()) == 2

    # 11. the post is edited: the stop moves, nothing opens
    await w.edit(nine, text.replace("4109", "4112"))
    await m.until(lambda o: len(o) == 2 and {x["sl"] for x in o} == {4112})

    # 12. and 14. nothing here may trade
    for bad in ("XAUUSD BUY 4100 SL 4105 TP 4110", "GBPUSD BUY 1.2710 TP 1.2760", "GOLD TP1 HIT ✅ +60 pips",
                "Good morning traders, NFP today", "GOLD: buy above 4110 or sell below 4090", "XAUUSD BUY 4120 SL 4110 TP 4130"):
        await w.post(bad)
    assert len(await m.quiet(4)) == 2


@pytest.mark.parametrize("platform", ["mt4", "mt5"])
async def test_checklist_now_offline_and_closed_in_metatrader(world, platform):
    """Cases 13, 15, 16, and trades that end inside MetaTrader: PipStream books what they made."""
    w = world
    m = await w.join("a", platform, enter_on_now=True)
    await w.run()

    # 13. BUY NOW, then the levels
    await w.post("XAUUSD BUY NOW")
    got = await m.until(lambda o: len(o) == 3 and all(x["sl"] for x in o))
    assert all(4089 < o["sl"] < 4091 and o["tp"] == 0 for o in got)
    await w.post("SIGNAL ALERT\nBUY XAUUSD 4100\nTP1: 4105\nTP2: 4110\nTP3: Open\nSL: 4092")
    got = await m.until(lambda o: {x["sl"] for x in o} == {4092})
    await m.until(lambda o: levels(o) == [(0.01, 4092, 0), (0.01, 4092, 4105), (0.01, 4092, 4110)])
    await asyncio.sleep(10)  # the tracker leaves a trade alone for its first 10 seconds

    # the broker closes one at TP1, the customer closes one by hand, the last hits the stop
    await w.quote(4105)
    await m.booked(lambda r: float(r[0]["profit"] or 0) == pytest.approx(4.7) and r[0]["status"] == "closed")
    left = await m.term.orders()
    await m.term.do(f"close {next(o['ticket'] for o in left if o['tp'] == 4110)}")
    await w.quote(4091)
    r = await m.booked(lambda r: all(x["status"] == "closed" for x in r))
    assert [float(x["profit"]) for x in r] == pytest.approx([4.7, 4.7, -8.3])
    assert [float(x["close_price"]) for x in r] == [4105, 4105, 4092]

    # 15. the broker refuses the stop once: PipStream sets it with the second try
    await w.quote(4100)
    await w.fresh()
    if platform == "mt4":
        await m.term.do("stops 1")
        await w.post("XAUUSD BUY 4100 SL 4088 TP 4118")
        await m.until(lambda o: levels(o) == [(0.03, 4088, 4118)])
        await w.post("Close all now", w.msg)
        await m.until(lambda o: not o)
        # and refused every time: the trade is open, and the customer is told it has no stop
        await m.term.do("stops 9")
        await w.post("XAUUSD BUY 4100 SL 4087 TP 4119")
        await m.until(lambda o: levels(o) == [(0.03, 0, 0)])

        async def warned():
            return await w.db.fetchval("select count(*) from orders where status = 'executed' and error like '%SL/TP not set%'")
        await wait_for(warned)
        await m.term.do("stops 0")
        await w.post("Close all now", w.msg)
        await m.until(lambda o: not o)

    # a busy server or a requote is tried again, once filled it is one trade
    await m.term.do("busy 2")
    await w.post("XAUUSD BUY 4100 SL 4086 TP 4120")
    await m.until(lambda o: levels(o) == [(0.03, 4086, 4120)])

    # the web app's answer gets lost on the way: the same command must not trade twice
    await m.term.do("drop 2")
    await w.post("XAUUSD SELL 4100 SL 4114 TP 4080")
    await m.until(lambda o: len(o) == 2)
    assert len(await m.quiet()) == 2

    # 16. MetaTrader is closed: refused, and not opened late
    await m.term.do("power 0")
    await asyncio.sleep(17)
    await w.post("XAUUSD BUY 4100 SL 4085 TP 4121")
    await w.says("offline", "no_account_snapshot")  # the second once its last report is too old
    await m.term.do("power 1")
    assert len(await m.quiet(4)) == 2


@pytest.mark.parametrize("platform", ["mt4", "mt5"])
async def test_the_setup_guides_own_test_signals(world, platform):
    """What /guide tells members to post in their test channel does what it says there (settings of its part 5,
    a channel with the wording every new channel starts with)."""
    guide = (WEB / "web/src/screens/Guide.tsx").read_text()
    signal, lock, now, lev = [x.replace("\\n", "\n") for x in re.findall(r"name: 'Test \d[^']*', post: '([^']*)'", guide)]
    w = world
    await w.db.execute("update parser_profiles set config = '{}' where id = 'pp_generic'")
    m = await w.join("a", platform, enter_on_now=True, be_after_tp1=True, safety_sl_pips=100, be_plus_pips=10)
    await w.run()
    await w.quote(3758)
    await w.fresh()
    one = await w.post(signal)
    got = await m.until(lambda o: len(o) == 3)
    assert levels(got) == [(0.01, 3751.5, 0), (0.01, 3751.5, 3761.5), (0.01, 3751.5, 3765.5)]
    await w.quote(3760.5)
    await w.fresh()
    await w.post(lock, one)
    await m.until(lambda o: levels(o) == [(0.01, 3759.3, 0), (0.01, 3759.3, 3765.5)])
    await w.post("Close all now", one)
    await m.until(lambda o: not o)

    await w.quote(3758)
    await w.fresh()
    await w.post(now)
    await m.until(lambda o: levels(o) == [(0.01, 3748.15, 0)] * 3)
    await w.post(lev)
    got = await m.until(lambda o: {x["sl"] for x in o} == {3750.5})
    assert levels(got) == [(0.01, 3750.5, 3762.5), (0.01, 3750.5, 3766.5), (0.01, 3750.5, 3766.5)]
    # TP1 hit: the rest is protected at entry + 10 pips
    await w.quote(3762.6)
    await m.until(lambda o: levels(o) == [(0.01, 3759.3, 3766.5)] * 2)


@pytest.mark.parametrize("platform", ["mt4", "mt5"])
async def test_part_of_one_trade_closed_then_followed(world, platform):
    """One trade, half of it closed (by the channel, then by hand): MT4 gives the rest a new ticket each time,
    and the channel's next posts still have to reach it."""
    w = world
    m = await w.join("a", platform, lots=0.08)
    await w.run()
    sig = await w.post("XAUUSD BUY 4100\nSL 4090\nTP 4130")
    await m.until(lambda o: len(o) == 1)
    await asyncio.sleep(10)
    await w.quote(4104.3)
    await w.fresh()
    await w.post("Close half", sig)
    (o,) = await m.until(lambda o: [x["lots"] for x in o] == [0.04])
    await asyncio.sleep(4)   # several check-ins later it is still this trade
    (r,) = await m.booked(lambda r: r[0]["ticket"] == str(o["ticket"]))
    assert r["status"] == "open" and float(r["volume"]) == 0.04 and float(r["profit"]) == pytest.approx(16)

    await m.term.do(f"close {o['ticket']} 0.02")
    (o,) = await m.until(lambda o: [x["lots"] for x in o] == [0.02])
    await m.booked(lambda r: r[0]["ticket"] == str(o["ticket"]) and float(r[0]["volume"]) == 0.02)
    await w.post("Move SL to entry", sig)
    await m.until(lambda o: [x["sl"] for x in o] == [4100.3])
    await w.quote(4100.3)
    (r,) = await m.booked(lambda r: r[0]["status"] == "closed")
    assert float(r["profit"]) == pytest.approx(24)  # 0.04 and 0.02 at +4.00, the rest at entry


async def test_forex_stop_moves_with_the_ea_on_a_gold_chart(world):
    """MT4's Point is the chart's: a EURUSD stop moved by less than 50 pips must still be sent."""
    w = world
    m = await w.join("a", "mt4", lots=0.01)
    await w.run()
    sig = await w.post("EURUSD BUY 1.0850\nSL 1.0830\nTP 1.0890")
    await m.until(lambda o: [x["sl"] for x in o] == [1.083])
    await m.booked(lambda r: len(r) == 1)
    await w.quote(1.0862, "EURUSDm", 0.0001)
    await asyncio.sleep(5)
    await w.post("Move SL to entry", sig)
    await m.until(lambda o: [x["sl"] for x in o] == [1.0851])


async def test_members_copy_side_by_side(world):
    """One channel, six members: two plain copiers on MT4 and MT5, one on the algorithm, one whose terminal is
    off, one with broken settings and one on a real-money login that was never confirmed. Each trades by their own settings and prices."""
    w = world
    await w.join("odd", "mt4", max_entry_pips="x")   # settings that make copying fail for this member only
    algo = await w.join("algo", "mt4", lots=0.04, algo=True, strategy="bank_half", enter_on_now=True)
    four = await w.join("four", "mt4")
    five = await w.join("five", "mt5", lots=0.1)
    await w.join("off", "mt4", start=False)
    real = await w.join("real", "mt4")
    await real.term.do("demo 0")
    await asyncio.sleep(4)
    await w.run()

    # BUY NOW: the algorithm buys with no temporary stop, the copiers wait for the levels
    now = await w.post("XAUUSD BUY NOW")
    got = await algo.until(lambda o: round(sum(x["lots"] for x in o), 2) == 0.04)
    assert all(o["sl"] == 0 and o["tp"] == 0 for o in got)
    assert not await four.quiet(1) and not await five.term.orders()

    alert = await w.post("SIGNAL ALERT\nBUY XAUUSD 4100\nTP1: 4110\nTP2: 4120\nSL: 4090")
    await algo.until(lambda o: {(x["sl"], x["tp"]) for x in o} == {(4090, 0)})   # the stop, no targets
    assert levels(await four.until(lambda o: len(o) == 2)) == [(0.01, 4090, 4120), (0.02, 4090, 4110)]
    assert levels(await five.until(lambda o: len(o) == 2)) == [(0.05, 4090, 4110), (0.05, 4090, 4120)]
    assert await real.term.orders() == [] and any("confirm live copying" in x for x in await w.refused())

    # one member's terminal shows an odd price: only their own trades may feel it
    await four.term.quote(GOLD, 4095)
    for m in (algo, five):
        await m.term.quote(GOLD, 4106.3)
    await w.fresh()
    await w.post("+60pips running now ✅\n\nScalpers, lock in half your profits and shift to BE+", alert)
    half = await algo.until(lambda o: round(sum(x["lots"] for x in o), 2) == 0.02 and {x["sl"] for x in o} == {4100.3})
    await five.until(lambda o: len(o) == 1 and o[0]["sl"] > 4100.3)      # a copier: TP1's trade closed, BE+
    left = await four.until(lambda o: len(o) == 1)                       # below entry there: the stop stays
    assert left[0]["sl"] == 4090

    # 50 pips on, the algorithm takes half of the rest by itself; the copiers are left alone
    await algo.until(lambda o: any(x["tp"] for x in o))
    await algo.term.quote(GOLD, max(o["tp"] for o in half) or 4111.3)
    await algo.until(lambda o: [x["lots"] for x in o] == [0.01])
    assert len(await five.term.orders()) == 1 and len(await four.term.orders()) == 1
    # a trade the customer opened by hand is never touched
    await algo.term.do(f"hand {GOLD} 0.5")
    await w.post("Close all now", alert)
    for m in (algo, four, five):
        await m.until(lambda o: not [x for x in o if x["magic"]])
    assert [o["lots"] for o in await algo.term.orders()] == [0.5]
    for m in (algo, four, five):
        rows = await m.booked(lambda r: r and all(x["status"] == "closed" and x["profit"] is not None for x in r))
        assert sum(float(x["profit"]) for x in rows) == pytest.approx((await m.term.do())["balance"] - 10000)
    assert now < alert
