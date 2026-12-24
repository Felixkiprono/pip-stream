"""Execution Router: the only service that holds broker credentials and talks to venues.

For every `trade.intent`:
  1. verify Ed25519 signature (forged intents are dropped and audited, never executed)
  2. reject if expired (5 s TTL) or a kill switch is on, re-check hard lot caps
  3. claim the idempotency key (SET NX) so re-deliveries never double-trade
  4. decrypt credentials in memory, call the connector, retry only RetryableError while valid
  4b. a modify or close that failed for a passing reason (terminal offline, network, no answer)
     is tried again later (PS_ROUTER_FOLLOWUP_RETRY_S); opens never are, a late entry is worse
  5. publish trade.executed | trade.failed and persist `orders`

A snapshot loop publishes account.snapshot (balance, symbol specs, positions) which the
risk engine uses for sizing and the position tracker uses to reconcile.
"""
from __future__ import annotations

import asyncio
import contextlib
import time
from datetime import datetime, timezone

from ...common.events import Event, TradeIntent, TradeResult, Topic, AccountSnapshot
from ...common.ids import new_id
from ...common.log import ctx
from ...common.service import Context
from ...common.signing import IntentVerifier
from ...common.vault import Opener
from ..parser.engine import SymbolCatalog
from .connectors import registry
from .connectors.base import AuthError, Connector, ConnectorError, NoAnswerError, NotSentError, RetryableError


class ConnectorPool:
    """One connected connector instance per (broker account, mode)."""

    def __init__(self, c: Context, opener: Opener | None, catalog: SymbolCatalog, factories: dict | None = None):
        self.c, self.opener, self.catalog = c, opener, catalog
        self.factories = factories or {}  # test hooks: connector name -> extra deps
        self._pool: dict[tuple[str, str], Connector] = {}
        self._locks: dict[str, asyncio.Lock] = {}
        self._connect_lock = asyncio.Lock()

    def lock(self, account_id: str) -> asyncio.Lock:
        return self._locks.setdefault(account_id, asyncio.Lock())

    async def _provisioned(self, account_id: str, metaapi_id: str, platform: str) -> None:
        """MetaApi now holds the password: keep only its account id (sealed) and remember the id
        in symbol_map so the account can be deleted at MetaApi when the customer removes it."""
        await self.c.db.execute(
            "update broker_accounts set credentials_ciphertext = $2, "
            "symbol_map = symbol_map || jsonb_build_object('_metaapi_id', $3::text), updated_at = now() "
            "where id = $1", account_id, self.opener.seal({"account_id": metaapi_id, "platform": platform}),
            metaapi_id)
        self.c.log.info("metaapi account provisioned", extra=ctx(account=account_id, metaapi_id=metaapi_id))

    async def get(self, account_id: str, mode: str, *, setup: bool = False) -> Connector:
        key = (account_id, mode)
        if key in self._pool:
            return self._pool[key]
        async with self._connect_lock:
            if key in self._pool:
                return self._pool[key]
            row = await self.c.db.fetchrow("select connector, credentials_ciphertext, enabled from broker_accounts "
                                           "where id = $1", account_id)
            if row is None or not row["enabled"]:
                raise ConnectorError(f"broker account {account_id} missing or disabled")
            name = "paper" if mode == "paper" else row["connector"]
            creds = {}
            if name != "paper" and row["credentials_ciphertext"]:
                if self.opener is None:
                    raise ConnectorError("PS_EXECUTOR_PRIVATE_KEY is not set; cannot open broker credentials")
                creds = self.opener.open(row["credentials_ciphertext"])
            extra = {}
            if name == "metaapi":
                async def on_prov(mid: str, platform: str, _acc=account_id) -> None:
                    await self._provisioned(_acc, mid, platform)
                # Trades never wait minutes for a terminal to start: only the background set-up
                # task (setup=True) creates the MetaApi account and waits for it to connect.
                extra = dict(settings=self.c.settings, on_provisioned=on_prov, provision=setup,
                             connect_timeout_s=self.c.settings.metaapi_connect_timeout_s if setup else 3.0)
            conn = registry.create(name, redis=self.c.redis, account_id=account_id,
                                   prefix=self.c.settings.stream_prefix, catalog=self.catalog,
                                   **{**extra, **self.factories.get(name, {})})
            await conn.connect(creds)
            del creds
            self._pool[key] = conn
            return conn

    async def evict(self, account_id: str | None = None) -> None:
        for key in [k for k in self._pool if account_id is None or k[0] == account_id]:
            conn = self._pool.pop(key)
            with contextlib.suppress(Exception):
                await conn.disconnect()


class ExecutionRouter:
    def __init__(self, c: Context, *, factories: dict | None = None):
        self.c = c
        s = c.settings
        if not s.intent_verify_key:
            raise SystemExit("PS_INTENT_VERIFY_KEY is required")
        self.verifier = IntentVerifier.from_setting(s.intent_verify_key, s.intent_key_id)
        opener = Opener(s.executor_private_key) if s.executor_private_key else None
        self.catalog = SymbolCatalog.load(s.symbols_file)
        self.pool = ConnectorPool(c, opener, self.catalog, factories)
        self.p = s.stream_prefix
        self._tasks: set[asyncio.Task] = set()
        self._setting_up: set[str] = set()
        self.retry_delays = [float(x) for x in str(s.router_followup_retry_s).split(",") if x.strip()]

    async def _kill_switch(self, user_id: str, action: str = "open") -> bool:
        """A customer's own pause stops new trades and changes, never closing one (they may pause
        and then close everything from the bot). The global kill switch stops everything."""
        vals = await self.c.redis.mget(f"{self.p}:killswitch:global", f"{self.p}:killswitch:user:{user_id}")
        return vals[0] == "1" or (vals[1] == "1" and action != "close")

    async def _audit(self, action: str, intent: TradeIntent, detail: dict) -> None:
        await self.c.db.execute("insert into audit_log (actor, action, entity, entity_id, detail) "
                                "values ('executor', $1, 'trade_intent', $2, $3)",
                                action, intent.intent_id, detail)

    # ------------------------------------------------------------------ intents
    async def handle(self, ev: Event) -> None:
        intent: TradeIntent = ev.parse()
        log_ctx = dict(trace_id=ev.trace_id, intent_id=intent.intent_id, account=intent.broker_account_id)

        if not self.verifier.verify(intent):
            self.c.log.error("REJECTED forged/invalid intent signature", extra=ctx(**log_ctx, producer=ev.producer))
            await self._audit("intent_bad_signature", intent, {"producer": ev.producer, "event_id": ev.event_id})
            return
        if self.verifier.expired(intent):
            return await self._finish(ev, intent, error="expired")
        if await self._kill_switch(intent.user_id, intent.action):
            return await self._finish(ev, intent, error="kill_switch")
        if intent.action == "open" and intent.options is None and intent.volume is not None:
            cap = min(self.c.settings.router_global_max_lot, intent.max_lot or float("inf"))
            if intent.volume > cap:
                return await self._finish(ev, intent, error=f"volume {intent.volume} > cap {cap}")

        claimed = await self.c.redis.set(f"{self.p}:idem:{intent.idempotency_key}", intent.intent_id,
                                         nx=True, ex=86400)
        if not claimed:
            self.c.log.info("duplicate intent ignored", extra=ctx(**log_ctx, key=intent.idempotency_key))
            return

        await self._execute(ev, intent, attempt=0)

    async def _execute(self, ev: Event, intent: TradeIntent, attempt: int) -> None:
        async with self.pool.lock(intent.broker_account_id):
            delay = 0.05
            while True:
                try:
                    conn = await self.pool.get(intent.broker_account_id, intent.mode)
                    if intent.action == "open":
                        res = await conn.open(intent)
                        if res.ok and res.ticket and (res.raw or {}).get("warning") and (intent.sl or intent.tp):
                            res = await self._restop(conn, intent, res)
                    elif intent.action == "modify":
                        res = await conn.modify(intent.ticket, intent.sl, intent.tp)
                    else:
                        res = await conn.close(intent.ticket, intent.volume)
                    return await self._finish(ev, intent, result=res, attempts=attempt + 1)
                except RetryableError as e:
                    await self.pool.evict(intent.broker_account_id)
                    if attempt > 0 or self.verifier.expired(intent):
                        err, sent = (str(e) if attempt else f"retry window expired: {e}"), False
                        break
                    await asyncio.sleep(delay)
                    delay = min(delay * 2, 1.0)
                except AuthError as e:
                    await self.c.db.execute("update broker_accounts set enabled = false where id = $1",
                                            intent.broker_account_id)
                    await self.pool.evict(intent.broker_account_id)
                    return await self._finish(ev, intent, error=f"auth: {e}", attempts=attempt + 1)
                except NotSentError as e:
                    err, sent = str(e), False
                    break
                except NoAnswerError as e:
                    err, sent = str(e), True
                    break
                except (ConnectorError, KeyError) as e:
                    return await self._finish(ev, intent, error=str(e), attempts=attempt + 1)
        if await self._retry_later(ev, intent, attempt, sent):
            return
        await self._finish(ev, intent, error=err, attempts=attempt + 1)

    async def _restop(self, conn, intent: TradeIntent, res):
        """The trade opened but its SL/TP were refused (MT4 sends the order first, then the stops):
        try the stops once more. Still refused: the trade is reported open WITHOUT stops, so the
        customer is told and nothing claims a stop loss that the broker does not have."""
        try:
            again = await conn.modify(res.ticket, intent.sl, intent.tp)
        except ConnectorError as e:
            again = None
            self.c.log.warning("SL/TP retry failed", extra=ctx(intent_id=intent.intent_id, error=str(e)))
        if again is not None and again.ok:
            return res.model_copy(update={"raw": {k: v for k, v in (res.raw or {}).items() if k != "warning"}})
        return res

    async def _retry_later(self, ev: Event, intent: TradeIntent, attempt: int, sent: bool) -> bool:
        """Schedule another try of a failed modify/close. Never for opens. After an unanswered
        command only re-send what is safe to repeat: a modify (same SL/TP) or a full close."""
        if intent.action == "open" or attempt >= len(self.retry_delays):
            return False
        if sent and intent.action == "close":
            vol = await self.c.db.fetchval("select volume from positions where broker_account_id = $1 and ticket = $2",
                                           intent.broker_account_id, intent.ticket)
            if vol is not None and intent.volume is not None and intent.volume < float(vol) - 1e-9:
                return False  # a partial close might already have happened: never close twice
        wait = self.retry_delays[attempt]
        self.c.log.warning("order will be retried", extra=ctx(trace_id=ev.trace_id, intent_id=intent.intent_id,
                                                              action=intent.action, attempt=attempt + 1, in_s=wait))

        async def later() -> None:
            with contextlib.suppress(asyncio.TimeoutError):
                await asyncio.wait_for(self.c.stop.wait(), wait)
            if self.c.stop.is_set():
                return await self._finish(ev, intent, error="engine stopped before the retry", attempts=attempt + 1)
            if await self._kill_switch(intent.user_id, intent.action):
                return await self._finish(ev, intent, error="kill_switch", attempts=attempt + 1)
            await self._execute(ev, intent, attempt + 1)

        self._spawn(later())
        return True

    async def _finish(self, ev: Event, intent: TradeIntent, *, result=None, error: str | None = None,
                      attempts: int = 1) -> None:
        ok = result is not None and result.ok and error is None
        # opened, but the broker has no SL/TP on it: say so, and record the stops it really has (none)
        warning = (result.raw or {}).get("warning") if ok and intent.action == "open" else None
        latency = None
        if intent.posted_at:
            latency = int((datetime.now(timezone.utc) - intent.posted_at).total_seconds() * 1000)
        tr = TradeResult(
            intent_id=intent.intent_id, user_id=intent.user_id, broker_account_id=intent.broker_account_id,
            connector="paper" if intent.mode == "paper" else intent.connector, mode=intent.mode,
            action=intent.action, status="executed" if ok else "failed", order_type=intent.order_type, signal_id=intent.signal_id,
            channel_id=intent.channel_id, source_message_id=intent.source_message_id, symbol=intent.symbol,
            side=intent.side, ticket=intent.ticket or (result.ticket if result else None),
            new_ticket=(result.raw or {}).get("new_ticket") if result else None,
            volume=result.volume if result and result.volume else intent.volume,
            # MetaTrader reports no fill price for an order that still waits: record the order's own price
            price=(result.price or (intent.price if intent.order_type != "market" else None)) if result else None, sl=None if warning else intent.sl,
            tp=None if warning else intent.tp, tp_index=intent.tp_index,
            closed_volume=intent.volume if intent.action == "close" else None,
            profit=result.profit if result else None,
            error=error or (result.error if result and not result.ok else None) or warning, latency_ms=latency)
        await self.c.db.execute(
            "insert into orders (id, intent_id, user_id, broker_account_id, action, status, ticket, symbol, side, "
            "volume, price, error, latency_ms, trace_id) values ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14) "
            "on conflict (intent_id) do nothing",
            new_id("ord"), intent.intent_id, intent.user_id, intent.broker_account_id, intent.action, tr.status,
            tr.ticket, tr.symbol, tr.side, tr.volume, tr.price, tr.error, latency, ev.trace_id)
        await self.c.bus.publish(Topic.TRADE_EXECUTED if ok else Topic.TRADE_FAILED, tr, trace_id=ev.trace_id)
        self.c.log.info("trade " + tr.status, extra=ctx(trace_id=ev.trace_id, intent_id=intent.intent_id,
                                                       action=intent.action, ticket=tr.ticket, error=tr.error,
                                                       latency_ms=latency, attempts=attempts))

    # ------------------------------------------------------------------ snapshots
    async def snapshot_once(self, *, fast: bool = False) -> None:
        """Report every account in use; fast: only those whose state is already in Redis."""
        rows = await self.c.db.fetch(
            "select b.id, b.user_id, b.symbol_map, bool_or(r.mode = 'live') as any_live "
            "from broker_accounts b join copy_rules r on r.broker_account_id = b.id "
            "where b.enabled and r.enabled and r.mode in ('paper','live') "
            "and (not $1 or b.connector in ('paper', 'ea_bridge')) group by b.id", fast)
        gate = asyncio.Semaphore(16)

        async def one(r) -> None:  # an account waiting for its terminal's answer doesn't hold up the others
            async with gate:
                await self._snapshot(r)
        await asyncio.gather(*(one(r) for r in rows))

    async def _snapshot(self, r) -> None:
        mode = "live" if r["any_live"] else "paper"
        try:
            async with self.pool.lock(r["id"]):
                conn = await self.pool.get(r["id"], mode)
                # keys starting with "_" are account notes (login hint, platform, MetaApi id), not symbols
                mapped = [v for k, v in (r["symbol_map"] or {}).items() if not k.startswith("_")]
                symbols = mapped or list(self.catalog.symbols)
                info = await conn.account_info(symbols)
                positions = await conn.positions()
                closed = await conn.pop_closed() if hasattr(conn, "pop_closed") else []
        except Exception as e:
            self.c.log.warning("snapshot failed", extra=ctx(account=r["id"], error=repr(e)))
            await self.pool.evict(r["id"])
            return
        await self.c.redis.set(f"{self.p}:acct:{r['id']}:info", info.model_dump_json(),
                               ex=int(self.c.settings.router_snapshot_interval_s * 3))
        # the symbol specs stay in the key above: left out here they don't fill the stream
        await self.c.bus.publish(Topic.ACCOUNT_SNAPSHOT, AccountSnapshot(
            broker_account_id=r["id"], user_id=r["user_id"], info=info.model_copy(update={"symbols": {}}),
            positions=positions, closed=closed))

    async def snapshot_loop(self) -> None:
        full, fast = self.c.settings.router_snapshot_interval_s, self.c.settings.router_fast_snapshot_s
        last = 0.0
        while not self.c.stop.is_set():
            t0 = time.monotonic()
            everyone = t0 - last >= full
            if everyone:
                last = t0
            try:
                await self.snapshot_once(fast=not everyone)
            except Exception as e:
                self.c.log.warning("snapshots failed", extra=ctx(error=repr(e)))
            wait = max(min(full, fast) - (time.monotonic() - t0), 1)
            with contextlib.suppress(asyncio.TimeoutError):
                await asyncio.wait_for(self.c.stop.wait(), wait)

    async def on_config(self, ev: Event) -> None:
        if ev.payload.get("entity") == "broker_test":
            p = ev.payload
            self._spawn(self.run_test(p.get("entity_id"), str(p.get("test_id", "")), bool(p.get("order"))))
            return
        if ev.payload.get("entity") == "broker_account":
            account_id = ev.payload.get("entity_id")
            await self.pool.evict(account_id)
            if account_id:
                self._spawn(self.setup_metaapi(account_id))

    def _spawn(self, coro) -> None:
        t = asyncio.create_task(coro)
        self._tasks.add(t)
        t.add_done_callback(self._tasks.discard)

    async def run_test(self, account_id: str | None, test_id: str, order: bool) -> None:
        """Customer pressed "Test connection" (and maybe "Test order"): check the round trip to
        their broker or terminal and write each step to {p}:acct:{id}:test:{test_id} for the app.
        A test order is only placed on DEMO accounts, at the smallest size, and closed at once."""
        import json as _json
        if not account_id or not test_id.isalnum():
            return
        key = f"{self.p}:acct:{account_id}:test:{test_id}"
        steps: list[dict] = []
        out: dict = {"state": "running", "steps": steps}

        async def save(**kw) -> None:
            out.update(kw)
            await self.c.redis.set(key, _json.dumps(out, default=str), ex=600)

        async def step(name: str, ok: bool, detail: str = "", ms: float | None = None) -> None:
            steps.append({"name": name, "ok": ok, "detail": detail, "ms": None if ms is None else round(ms)})
            await save()

        await save()
        try:
            row = await self.c.db.fetchrow("select connector, enabled from broker_accounts where id = $1", account_id)
            if row is None or not row["enabled"]:
                await step("Account", False, "This broker account was removed")
                return await save(state="done", ok=False)
            name = row["connector"]
            async with self.pool.lock(account_id):
                t0 = time.monotonic()
                try:
                    conn = await self.pool.get(account_id, "paper" if name == "paper" else "live")
                except Exception as e:
                    await step("Connect", False, str(e))
                    return await save(state="done", ok=False)
                if name == "ea_bridge":
                    t1 = time.monotonic()
                    res = await conn.ping()
                    if res.ok or (res.error or "").startswith("unknown action"):
                        note = "" if res.ok else "terminal answered; download the latest EA for faster tests"
                        await step("Terminal answered", True, note, (time.monotonic() - t1) * 1000)
                    else:
                        await step("Terminal answered", False, res.error or "no answer")
                        return await save(state="done", ok=False)
                else:
                    h = await conn.health()
                    await step("Broker connection", h.ok, h.detail, (time.monotonic() - t0) * 1000)
                    if not h.ok:
                        return await save(state="done", ok=False)
                info = await conn.account_info([])
                await step("Account", True, f"balance {info.balance:,.2f} {info.currency}")
                state = {}
                if name == "ea_bridge":
                    state = await conn.state()
                    if state.get("broker_connected") is False:
                        await step("Logged in to your broker", False, "MetaTrader shows no connection: File > Login to Trade Account")
                        return await save(state="done", ok=False)
                    allowed = bool(state.get("trade_allowed"))
                    await step("Algo Trading on", allowed, "" if allowed else "turn on Algo Trading / AutoTrading in the toolbar")
                    if not allowed:
                        return await save(state="done", ok=False)
                if order:
                    if await self.c.redis.get(f"{self.p}:killswitch:global") == "1":
                        await step("Test order", False, "copying is stopped by the kill switch")
                        return await save(state="done", ok=False)
                    if name != "paper" and not state.get("demo"):
                        await step("Test order", False, "test orders run on demo accounts only")
                        return await save(state="done", ok=False)
                    await self._test_order(conn, account_id, step)
            await save(state="done", ok=all(s["ok"] for s in steps))
        except Exception as e:
            self.c.log.warning("broker test failed", extra=ctx(account=account_id, error=repr(e)))
            await step("Test", False, str(e) or repr(e))
            await save(state="done", ok=False)

    async def _test_order(self, conn, account_id: str, step) -> None:
        from ...common.events import TradeIntent, utcnow
        from datetime import timedelta
        specs = (await conn.account_info(list(self.catalog.symbols))).symbols
        # forex and gold close Friday 21:00 to Sunday 21:00 UTC; crypto trades all weekend
        now = utcnow()
        weekend = now.weekday() == 5 or (now.weekday() == 6 and now.hour < 21) or (now.weekday() == 4 and now.hour >= 21)
        wants = ("BTCUSD", "ETHUSD") if weekend else ()
        wants += ("EURUSD", "XAUUSD", "GBPUSD", "USDJPY")
        from ..risk_engine.sizing import resolve_symbol
        pick = next((r for want in wants if (r := resolve_symbol(want, {}, set(specs)))), next(iter(specs), None))
        if pick is None:
            return await step("Test order", False, "no tradable symbol reported by the terminal")
        vol = specs[pick].volume_min
        intent = TradeIntent(idempotency_key=f"test-{account_id}-{time.time_ns()}", user_id="test",
                             broker_account_id=account_id, copy_rule_id="test", connector="test", mode="live",
                             action="open", signal_id="test", channel_id="test", source_message_id=0, symbol=pick,
                             side="buy", volume=vol, tp_index=0, expires_at=utcnow() + timedelta(seconds=10))
        t0 = time.monotonic()
        res = await conn.open(intent)
        if not res.ok or not res.ticket:
            why = res.error or "rejected"
            if weekend and "BTC" not in pick and "ETH" not in pick:
                why += " (forex is closed at the weekend: add BTCUSD to Market Watch to test now, or try again Sunday night)"
            return await step("Test order opened", False, why)
        await step("Test order opened", True, f"bought {vol:g} {pick} at {res.price or '?'} (ticket {res.ticket})",
                   (time.monotonic() - t0) * 1000)
        t1 = time.monotonic()
        res2 = await conn.close(res.ticket)
        await step("Test order closed", res2.ok, res2.error or f"ticket {res.ticket} closed", (time.monotonic() - t1) * 1000)

    async def setup_metaapi(self, account_id: str) -> None:
        """A MetaApi account was added or removed: create and start it at MetaApi (minutes, in
        the background) so the first signal finds it connected, or delete it there."""
        row = await self.c.db.fetchrow("select connector, enabled, credentials_ciphertext, symbol_map "
                                       "from broker_accounts where id = $1", account_id)
        if row is None or row["connector"] != "metaapi":
            return
        if not row["enabled"]:
            mid = (row["symbol_map"] or {}).get("_metaapi_id")
            if mid:
                from .connectors.metaapi import remove_account
                try:
                    await remove_account(self.c.settings, mid,
                                         transport=self.pool.factories.get("metaapi", {}).get("transport"))
                    self.c.log.info("metaapi account removed", extra=ctx(account=account_id, metaapi_id=mid))
                except Exception as e:
                    self.c.log.warning("metaapi remove failed", extra=ctx(account=account_id, error=repr(e)))
            return
        if account_id in self._setting_up:
            return
        self._setting_up.add(account_id)
        try:
            async with self.pool.lock(account_id):
                await self.pool.get(account_id, "live", setup=True)
        except Exception as e:
            self.c.log.warning("metaapi set-up did not finish", extra=ctx(account=account_id, error=repr(e)))
            await self.pool.evict(account_id)
        finally:
            self._setting_up.discard(account_id)

    async def resume_setups(self) -> None:
        """After a restart, finish setting up MetaApi accounts that were added but never connected."""
        rows = await self.c.db.fetch("select id from broker_accounts where enabled and connector = 'metaapi'")
        for r in rows:
            self._spawn(self.setup_metaapi(r["id"]))


async def main(c: Context) -> None:
    router = ExecutionRouter(c)
    await router.resume_setups()
    await router.snapshot_once()
    await asyncio.gather(
        c.bus.subscribe([Topic.TRADE_INTENT], router.handle, consumer=c.consumer, claim_idle_ms=2000),
        c.bus.broadcast([Topic.CONFIG_CHANGED], router.on_config),
        router.snapshot_loop(),
    )
