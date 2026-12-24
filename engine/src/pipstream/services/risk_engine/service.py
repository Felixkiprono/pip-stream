"""Rules / Risk Engine: signal.parsed -> signed trade.intent (one per broker account and TP leg).

For every enabled copy rule on the signal's channel:
  entitlement (plan, kill switches) -> filters (symbols, hours, confidence) ->
  price guard (already past TP1 / slippage) -> limits (open trades, daily loss) ->
  sizing (fixed | risk_pct | multiplier | stake) -> multi-TP split -> sign (Ed25519, 5 s TTL)

Follow-ups (modify / close) are resolved to concrete tickets through the positions table
(written by the position tracker), so "move SL to entry" touches exactly the trades opened
from the original message.

Duplicates: a rule copies one post once. An edit of a post that was already copied only moves
SL/TP (never opens again), and the same channel + symbol + side + levels posted again within
the duplicate window (30 min by default) is skipped as `duplicate_signal`.

Modes: shadow = record "would have traded" only (week 1); paper = paper connector;
live = the account's real connector (demo accounts during the experiment).

Customer commands (user.command, from the web app / the PipStream bot):
  close_all       one signed close intent per open trade of the customer
  approve_signal  a rule with limits.confirm_first holds each new signal (ps:pending:<id>, 5 min)
                  and asks the customer (risk.limit_hit awaiting_confirm); yes re-plans it now,
                  with fresh prices and limits, and copies it
  reject_signal   drops the held signal

Signals in pieces (Gold Hunter style: "XAUUSD BUY NOW", then the full SIGNAL ALERT seconds later):
  the parser marks the first post `levels_pending`. A rule with limits.enter_on_now buys at once,
  split into legs, with a safety SL (100 pips) and no TPs, and remembers it (ps:now:...). The next
  full open signal from the same channel, symbol and side within the wait (3 min) opens nothing:
  it sets its SL and TPs on those legs (TP1, TP2, ... then "TP: Open" as a runner), or closes them
  if price is already past its SL. No alert in time: the legs keep the safety SL and the customer
  is told (risk.limit_hit levels_missing). Without enter_on_now the first post is skipped quietly
  (levels_to_follow) and the alert opens the trade as before.

"Bank half, protect the rest" (limits.strategy = "bank_half", per rule; see strategy.py):
  a signal is opened as trades that halve (0.08 = 0.04 + 0.02 + 0.01 + 0.01) with the channel's SL.
  The first profit post, or the customer's own "Take half", closes half of what is left and moves
  the SL of the rest to its entry, once: from then on only price counts, and half of what is left
  closes every limits.step_pips (50) as take profits placed at the broker. The last trade runs
  until its SL, a close post or limits.hold_hours. The channel's TPs are
  left out unless limits.use_tps. Entry: a limit order at the alert's price that is cancelled after
  15 minutes, or at once on "BUY NOW" with limits.enter_on_now: then without a stop until the alert
  gives one, and closed after 3 minutes if none came.

Replies: a follow-up often answers an earlier update ("+60 pips") instead of the signal, so the reply
is followed back through the channel's posts until it reaches one that opened trades.
"""
from __future__ import annotations

import asyncio
import contextlib
import hashlib
import math
import time
from datetime import datetime, timedelta, timezone

import json

from ...common.events import (AccountInfo, Event, ParsedSignal, RiskLimitHit, SignalSource, SymbolSpec, TradeClosed, TradeIntent,
                              Topic, UserCommand)
from ...common.ids import new_id
from ...common.log import ctx
from ...common.service import Context
from ...common.signing import IntentSigner
from ..parser import selftest
from ..parser.engine import SymbolCatalog
from . import strategy
from .filters import check_filters, entry_passed
from .sizing import SizingError, finalize, resolve_symbol, risk_lots, round_down, split_tps

RULES_SQL = """
select r.*, b.connector, b.symbol_map, k.kind as connector_kind, u.kill_switch as user_kill,
       bs.status as billing_status, p.allow_live,
       (to_jsonb(p) ->> 'max_orders_month')::int as max_orders_month,  -- column added by a later migration
       (u.role = 'superadmin' or coalesce((to_jsonb(u) ->> 'algo_access')::boolean, false)) as algo_access  -- same
from copy_rules r
join broker_accounts b on b.id = r.broker_account_id and (b.enabled or r.mode = 'shadow')
join connectors k on k.name = b.connector and k.enabled
join users u on u.id = r.user_id and u.status = 'active'
left join billing_subscriptions bs on bs.user_id = r.user_id
left join plans p on p.id = bs.plan_id
where r.channel_id = $1 and r.enabled
"""


class Skip(Exception):
    def __init__(self, limit: str, detail: str = ""):
        super().__init__(limit)
        self.limit, self.detail = limit, detail


class RiskEngine:
    def __init__(self, c: Context):
        self.c = c
        s = c.settings
        if not s.intent_signing_key:
            raise SystemExit("PS_INTENT_SIGNING_KEY is required")
        self.signer = IntentSigner(s.intent_signing_key, s.intent_key_id, s.intent_ttl_ms)
        self.catalog = SymbolCatalog.load(s.symbols_file)
        self.p = s.stream_prefix
        self.checks = s.risk_checks
        self._turns: dict[str, asyncio.Lock] = {}
        if not self.checks:
            c.log.warning("risk checks are OFF (PS_RISK_CHECKS=false): every parsed signal is traded; "
                          "kill switches and sizing still apply")

    # ------------------------------------------------------------------ entry
    async def dispatch(self, ev: Event) -> None:
        if ev.topic == Topic.USER_COMMAND:
            return await self.command(ev)
        if ev.topic == Topic.TRADE_CLOSED:
            return await self.on_closed(ev)
        return await self.handle(ev)

    async def handle(self, ev: Event) -> None:
        sig: ParsedSignal = ev.parse()
        if await self.c.redis.get(f"{self.p}:killswitch:global") == "1":
            self.c.log.warning("global kill switch on; signal ignored", extra=ctx(signal_id=sig.signal_id))
            return
        rules = await self._rules(sig.channel_id)
        if sig.test is not None:
            return await self._self_test(sig, [r for r in rules if r["user_id"] == sig.test.user_id], ev.trace_id)
        # Each customer on their own: one who has to wait, or whose settings break something, never
        # holds up or stops the others. If it failed for everyone, the post is delivered again.
        gate = asyncio.Semaphore(32)

        async def one(rule) -> Exception | None:
            async with gate:
                for wait in (1, None):
                    try:
                        async with self._turn(rule["id"]):
                            await self._copy(sig, dict(rule), ev.trace_id)
                        return None
                    except Exception as e:
                        self.c.log.exception("copying failed for one rule", extra=ctx(trace_id=ev.trace_id, rule=rule["id"]))
                        if wait is None:
                            return e
                        await asyncio.sleep(wait)
        errors = await asyncio.gather(*(one(r) for r in rules))
        if errors and all(errors):
            raise errors[0]

    def _turn(self, rule_id: str) -> asyncio.Lock:
        """One thing at a time per customer and channel: two updates (or a tap in the app and a post)
        at the same moment would both decide on the same trades."""
        return self._turns.setdefault(rule_id, asyncio.Lock())

    async def _copy(self, sig: ParsedSignal, rule: dict, trace_id: str) -> None:
        try:
            intents = await self.plan(sig, rule)
        except Skip as s:
            return await self._limit(sig, rule, s, trace_id)
        if any(i.action == "open" for i in intents) and self._asks_first(sig, rule):
            return await self._hold(sig, rule, trace_id)
        if rule["mode"] == "shadow":
            await self.c.db.execute("insert into shadow_trades (id, copy_rule_id, signal_id, payload) "
                                    "values ($1,$2,$3,$4)", new_id("shd"), rule["id"], sig.signal_id,
                                    [i.model_dump(mode="json") for i in intents])
            self.c.log.info("shadow: would have traded", extra=ctx(trace_id=trace_id, rule=rule["id"], legs=len(intents)))
            return
        for intent in intents:
            await self._emit(intent, trace_id)
        await self._remember_now(sig, rule, intents)

    # ------------------------------------------------------------------ ask first / customer commands
    @staticmethod
    def _asks_first(sig: ParsedSignal, rule) -> bool:
        """New trades only: follow-ups (SL/TP moves, closes) to trades already open always go through."""
        return bool((rule["limits"] or {}).get("confirm_first")) and rule["mode"] != "shadow" \
            and sig.kind in ("open", "options") and sig.source.edit_version == 0

    async def _hold(self, sig: ParsedSignal, rule: dict, trace_id: str) -> None:
        pid = new_id("pnd")
        ttl = int(self.c.settings.risk_confirm_ttl_s)
        await self.c.redis.set(f"{self.p}:pending:{pid}", json.dumps({
            "signal": sig.model_dump(mode="json", by_alias=True), "rule_id": rule["id"], "user_id": rule["user_id"],
            "trace_id": trace_id, "at": time.time()}), ex=ttl)
        # the expiry note: a marker that outlives the held signal by a minute
        await self.c.redis.set(f"{self.p}:pending:{pid}:exp", rule["user_id"], ex=ttl + 3600)
        self.c.log.info("signal held for the customer's yes", extra=ctx(trace_id=trace_id, rule=rule["id"], pending=pid))
        await self.c.bus.publish(Topic.RISK_LIMIT_HIT, RiskLimitHit(
            user_id=rule["user_id"], broker_account_id=rule["broker_account_id"], copy_rule_id=rule["id"],
            signal_id=sig.signal_id, limit="awaiting_confirm", detail=pid), trace_id=trace_id)

    async def command(self, ev: Event) -> None:
        cmd: UserCommand = ev.parse()
        if cmd.action == "close_all":
            return await self._close_all(cmd, ev.trace_id)
        if cmd.action == "take_half":
            return await self._take_half(cmd, ev.trace_id)
        if not cmd.pending_id:
            return
        key = f"{self.p}:pending:{cmd.pending_id}"
        raw = await self.c.redis.get(key)
        held = json.loads(raw) if raw else None
        if held and held["user_id"] != cmd.user_id:
            self.c.log.warning("pending signal answered by another user; ignored", extra=ctx(pending=cmd.pending_id))
            return
        if not held or not await self.c.redis.delete(key):  # gone, or a second tap already took it
            if held is None and await self.c.redis.get(f"{key}:exp") == cmd.user_id and cmd.action == "approve_signal":
                await self.c.redis.delete(f"{key}:exp")
                await self.c.bus.publish(Topic.RISK_LIMIT_HIT, RiskLimitHit(
                    user_id=cmd.user_id, broker_account_id="", copy_rule_id="", signal_id="",
                    limit="confirm_expired", detail="the signal waited 5 minutes for your yes"), trace_id=ev.trace_id)
            return
        await self.c.redis.delete(f"{key}:exp")
        sig = ParsedSignal.model_validate(held["signal"])
        trace = held.get("trace_id") or ev.trace_id
        rows = [r for r in await self._rules(sig.channel_id) if r["id"] == held["rule_id"]]
        if cmd.action == "reject_signal" or not rows:
            if rows:
                await self._limit(sig, rows[0], Skip("confirm_rejected", "you skipped it"), trace)
            return
        rule = rows[0]
        try:
            intents = await self.plan(sig, rule, claim=False)  # fresh prices, limits and kill switch
        except Skip as s:
            return await self._limit(sig, rule, s, trace)
        if rule["mode"] == "shadow":
            return
        for intent in intents:
            await self._emit(intent, trace)
        await self._remember_now(sig, rule, intents)
        self.c.log.info("held signal copied after the customer's yes", extra=ctx(trace_id=trace, rule=rule["id"], legs=len(intents)))

    async def _take_half(self, cmd: UserCommand, trace_id: str) -> None:
        """The strategy's cut by the customer's own tap: half of what is left of one signal's trades."""
        p = await self.c.db.fetchrow("select * from positions where id=$1 and user_id=$2 and status='open'", cmd.position_id, cmd.user_id)
        rule = await self._rule_for(dict(p)) if p else None
        if not rule or not strategy.on(rule) or rule["mode"] == "shadow":
            return
        async with self._turn(rule["id"]):
            await self._half_by_hand(cmd, dict(p), rule, trace_id)

    async def _half_by_hand(self, cmd: UserCommand, p: dict, rule: dict, trace_id: str) -> None:
        positions = await self._open_positions(p["broker_account_id"], p["channel_id"], p["source_message_id"])
        waiting = await self._pending_only(positions)
        positions = [x for x in positions if x not in waiting]
        if not positions:
            return
        sig = self._auto_sig(p, cmd.command_id)
        try:
            intents = await self._cut(sig, rule, positions, by_hand=True)
        except Skip as s:
            return await self._limit(sig, rule, s, trace_id)
        for intent in intents:
            await self._emit(intent, trace_id)
        self.c.log.info("customer took half", extra=ctx(trace_id=trace_id, rule=rule["id"], legs=len(intents)))

    async def _close_all(self, cmd: UserCommand, trace_id: str) -> None:
        """Every open trade of this customer, on every enabled account, closed in full."""
        rows = await self.c.db.fetch(
            "select p.*, b.connector, coalesce("
            " (select r.id from copy_rules r where r.user_id = p.user_id and r.channel_id = p.channel_id"
            "   and r.broker_account_id = p.broker_account_id order by r.enabled desc, r.created_at limit 1),"
            " (select i.copy_rule_id from trade_intents i where i.signal_id = p.signal_id"
            "   and i.broker_account_id = p.broker_account_id order by i.created_at limit 1)) as rule_id "
            "from positions p join broker_accounts b on b.id = p.broker_account_id and b.enabled "
            "where p.user_id = $1 and p.status = 'open'", cmd.user_id)
        n = 0
        for p in rows:
            if not p["rule_id"]:
                self.c.log.warning("close all: no copy rule for position", extra=ctx(position=p["id"]))
                continue
            intent = TradeIntent(
                idempotency_key=f"{cmd.command_id}:close:{p['broker_account_id']}:{p['ticket']}", user_id=p["user_id"],
                broker_account_id=p["broker_account_id"], copy_rule_id=p["rule_id"], connector=p["connector"],
                mode="paper" if p["connector"] == "paper" else "live", action="close", signal_id=p["signal_id"],
                channel_id=p["channel_id"], source_message_id=p["source_message_id"], symbol=p["symbol"], side=p["side"],
                volume=float(p["volume"]) if p["volume"] is not None else None, ticket=p["ticket"], tp_index=p["tp_index"],
                expires_at=self.signer.expiry())
            await self._emit(intent, trace_id)
            n += 1
        self.c.log.info("close all", extra=ctx(trace_id=trace_id, user=cmd.user_id, closing=n))

    async def _self_test(self, sig: ParsedSignal, rules: list[dict], trace_id: str) -> None:
        """Channel self-test: what this customer's rule would do with the post. Records the plan
        for the app; places it only when the customer asked (and never in watch-only mode)."""
        p, t = self.p, sig.test
        if await self.c.redis.get(f"{p}:killswitch:global") == "1":
            await selftest.update(self.c.redis, p, t.test_id, state="planned", done=True,
                                  plan={"status": "skipped", "limit": "global_pause", "detail": "copying is paused for everyone"})
            return
        if not rules:
            await selftest.update(self.c.redis, p, t.test_id, state="planned", done=True, plan={"status": "no_rule"})
            return
        rule = sorted(rules, key=lambda r: r["mode"] == "shadow")[0]  # the app keeps one rule per channel
        base = {"mode": rule["mode"], "broker_account_id": rule["broker_account_id"], "connector": rule["connector"]}
        place = t.place and rule["mode"] != "shadow"
        try:
            intents = await self.plan(sig, rule, claim=place)
        except Skip as s:
            await selftest.update(self.c.redis, p, t.test_id, state="planned", done=True,
                                  plan={**base, "status": "skipped", "limit": s.limit, "detail": s.detail})
            return
        legs = [{"action": i.action, "symbol": i.symbol, "side": i.side, "order_type": i.order_type, "price": i.price,
                 "ref_price": i.ref_price, "volume": i.volume, "sl": i.sl, "tp": i.tp, "tp_index": i.tp_index,
                 "options": i.options.model_dump() if i.options else None} for i in intents]
        if place:
            for intent in intents:
                await self._emit(intent, trace_id)
        await selftest.update(self.c.redis, p, t.test_id, state="planned", done=True,
                              plan={**base, "status": "placed" if place else "would_copy", "legs": legs,
                                    "signal_id": sig.signal_id if place else None})
        self.c.log.info("self-test planned", extra=ctx(trace_id=trace_id, rule=rule["id"], legs=len(legs), placed=place))

    async def _limit(self, sig, rule, s: Skip, trace_id: str) -> None:
        self.c.log.info("rule skipped", extra=ctx(trace_id=trace_id, rule=rule["id"], limit=s.limit, detail=s.detail))
        await self.c.bus.publish(Topic.RISK_LIMIT_HIT, RiskLimitHit(
            user_id=rule["user_id"], broker_account_id=rule["broker_account_id"], copy_rule_id=rule["id"],
            signal_id=sig.signal_id, limit=s.limit, detail=s.detail), trace_id=trace_id)

    async def _emit(self, intent: TradeIntent, trace_id: str) -> None:
        # Re-sign at emit time so the 5 s window starts now.
        intent = self.signer.sign(intent.model_copy(update={"expires_at": self.signer.expiry()}))
        inserted = await self.c.db.fetchval(
            "insert into trade_intents (id, idempotency_key, copy_rule_id, user_id, broker_account_id, signal_id, "
            "action, payload, expires_at, trace_id) values ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10) "
            "on conflict (idempotency_key) do nothing returning id",
            intent.intent_id, intent.idempotency_key, intent.copy_rule_id, intent.user_id,
            intent.broker_account_id, intent.signal_id, intent.action, intent.model_dump(mode="json"),
            intent.expires_at, trace_id)
        if inserted is None:
            return  # already emitted for this signal/rule/leg (re-delivery)
        await self.c.bus.publish(Topic.TRADE_INTENT, intent, trace_id=trace_id)

    # ------------------------------------------------------------------ planning
    async def plan(self, sig: ParsedSignal, rule: dict, *, claim: bool = True) -> list[TradeIntent]:
        """The intents for one rule. `claim` records the post as copied for the duplicate guard
        (off for a self-test that only shows what would happen)."""
        if rule["user_kill"] or await self.c.redis.get(f"{self.p}:killswitch:user:{rule['user_id']}") == "1":
            raise Skip("kill_switch", "user kill switch on")
        if self.checks:
            if rule["billing_status"] not in ("trialing", "active"):
                raise Skip("no_subscription", str(rule["billing_status"]))
            if rule["mode"] == "live" and not rule["allow_live"]:
                raise Skip("plan_no_live", "plan allows paper only")
            if sig.kind in ("open", "options") and rule["mode"] != "shadow":
                await self._check_monthly_orders(rule)
            if reason := check_filters(sig, rule["filters"] or {}):
                raise Skip(reason)
        if sig.kind in ("modify", "close") or sig.source.edit_version > 0:
            await self._settled(rule, sig.channel_id)
        if sig.parser_profile == "deleted":
            # unfilled orders of a deleted signal are always cancelled; running trades close only
            # for customers who chose so (limits.on_delete = "close")
            open_ = await self._open_positions(rule["broker_account_id"], sig.channel_id, sig.source.reply_to_id)
            if not open_:
                raise Skip("post_deleted", "the channel deleted a post with no open trades")
            if (rule["limits"] or {}).get("on_delete") != "close":
                sig = sig.model_copy(update={"cancel_pending": True})
                if not await self._pending_only(open_):
                    raise Skip("post_deleted", "the channel deleted a post; this rule leaves its trades open")
        if sig.kind in ("modify", "close"):
            return await self._followup(sig, rule)
        sig = strategy.prepare(sig, rule)
        if sig.source.edit_version > 0:
            existing = await self._open_positions(rule["broker_account_id"], sig.channel_id, sig.source.message_id)
            if existing:
                return await self._edit_to_modify(sig, rule, existing)
            # the first version of this alert could not be read (a typo): the corrected one belongs to
            # the trades its "BUY NOW" already opened, it never opens a second set
            if sig.kind == "open" and not sig.levels_pending and sig.test is None \
                    and (attached := await self._attach_alert(sig, rule)) is not None:
                return attached
            if await self._already_copied(sig, rule):
                raise Skip("duplicate_edit", "this post was already copied; an edit never opens it again")
            if sig.source.posted_at and datetime.now(timezone.utc) - sig.source.posted_at > timedelta(seconds=120):
                raise Skip("stale_edit", "edited signal older than 120 s with no trade")
        # a post that reaches us late (engine restart, Telegram backlog) would trade at a price the
        # channel never meant: opens older than the limit are skipped; closes and SL moves still apply.
        # (A held signal the customer approved re-plans with claim=False and isn't held to this.)
        max_age = (rule["limits"] or {}).get("max_signal_age_s", self.c.settings.risk_max_signal_age_s)
        if (claim and sig.kind in ("open", "options") and max_age and sig.source.posted_at and sig.source.edit_version == 0
                and (age := (datetime.now(timezone.utc) - sig.source.posted_at).total_seconds()) > float(max_age)):
            raise Skip("stale_signal", f"posted {int(age // 60)} min {int(age % 60)} s ago, older than {int(float(max_age))} s")
        if sig.kind == "open" and sig.levels_pending:
            return await self._open_now(sig, rule)  # no duplicate guard: every "BUY NOW" looks the same
        else:
            if sig.kind == "open" and claim and sig.test is None and sig.source.edit_version == 0:
                attached = await self._attach_alert(sig, rule)
                if attached is not None:
                    # record it for the guard, but a repeat of an older alert's numbers must not
                    # cancel this update: it opens nothing, it completes the NOW trades
                    with contextlib.suppress(Skip):
                        await self._claim(sig, rule)
                    return attached
            intents = await (self._options(sig, rule) if sig.kind == "options" else self._open(sig, rule))
        if claim:
            await self._claim(sig, rule)
        return intents

    async def _check_monthly_orders(self, rule: dict) -> None:
        """The plan's executed-orders-per-month limit (calendar month, UTC). Only new opens count
        and only new opens are stopped: closes, SL/TP moves and cancels always go through."""
        cap = rule.get("max_orders_month")
        if cap is None:
            return
        used = await self.c.db.fetchval(
            "select count(*) from orders where user_id = $1 and action = 'open' and status = 'executed' "
            "and created_at >= date_trunc('month', now() at time zone 'utc') at time zone 'utc'", rule["user_id"])
        if int(used or 0) >= int(cap):
            raise Skip("orders_month_limit", f"{int(used)} of {int(cap)} orders this month")

    # ------------------------------------------------------------------ duplicates
    @staticmethod
    def fingerprint(sig: ParsedSignal) -> str:
        """Same channel, symbol, side, entry, SL and TPs (or the same options contract) = same signal."""
        def n(x) -> str:
            return "" if x is None else f"{float(x):.6g}"
        e, o = sig.entry, sig.options
        parts = [sig.channel_id, sig.kind, (sig.symbol or "").upper(), sig.side or "",
                 e.type if e else "", n(e.price) if e else "", n(e.from_) if e else "", n(e.to) if e else "",
                 n(sig.sl), ",".join(n(t) for t in sig.tps), n(sig.sl_pips), ",".join(n(t) for t in sig.tp_pips),
                 f"{o.contract}:{o.duration}{o.duration_unit}" if o else ""]
        return hashlib.sha256("|".join(parts).encode()).hexdigest()[:24]

    def _dup_window_s(self, rule: dict) -> int:
        mins = (rule.get("limits") or {}).get("duplicate_window_min")
        return int(float(mins) * 60) if mins is not None else int(self.c.settings.risk_duplicate_window_s)

    async def _claim(self, sig: ParsedSignal, rule: dict) -> None:
        """First copy of this signal for this rule within the window wins; a repeat is skipped.
        A re-delivery of the same signal (same signal_id) passes: trade_intents keys stop doubles."""
        window = self._dup_window_s(rule)
        if window <= 0:
            return
        key = f"{self.p}:dup:{rule['id']}:{self.fingerprint(sig)}"
        if await self.c.redis.set(key, f"{sig.signal_id}|{time.time():.0f}", nx=True, ex=window):
            return
        prev_id, _, at = (await self.c.redis.get(key) or "").partition("|")
        if prev_id in ("", sig.signal_id):
            return
        ago = max(int((time.time() - float(at or time.time())) / 60), 0)
        what = " ".join(x for x in (sig.symbol, sig.side) if x)
        raise Skip("duplicate_signal", f"the same {what} signal was copied "
                                       + ("just now" if ago < 1 else f"{ago} min ago"))

    async def _already_copied(self, sig: ParsedSignal, rule: dict) -> bool:
        """Did an earlier version of this post already open something for this rule (and not fail)?"""
        return bool(await self.c.db.fetchval(
            "select exists (select 1 from trade_intents i join signals s on s.id = i.signal_id "
            "where i.copy_rule_id = $1 and s.channel_id = $2 and s.message_id = $3 and i.action = 'open' "
            "and i.signal_id <> $4 and not exists (select 1 from orders o where o.intent_id = i.id "
            "and o.status = 'failed'))", rule["id"], sig.channel_id, sig.source.message_id, sig.signal_id))

    def _base(self, sig: ParsedSignal, rule: dict, **kw) -> dict:
        kw.setdefault("max_lot", float(rule["max_lot"]))
        return dict(user_id=rule["user_id"], broker_account_id=rule["broker_account_id"], copy_rule_id=rule["id"],
                    connector=rule["connector"], mode="paper" if rule["mode"] in ("paper", "shadow") else "live",
                    signal_id=sig.signal_id, channel_id=sig.channel_id, source_message_id=sig.source.message_id,
                    posted_at=sig.source.posted_at,
                    expires_at=self.signer.expiry(), **kw)

    async def _account(self, rule: dict) -> AccountInfo:
        raw = await self.c.redis.get(f"{self.p}:acct:{rule['broker_account_id']}:info")
        if raw:
            return AccountInfo.model_validate_json(raw)
        if rule["mode"] == "shadow":
            bal = float((rule["limits"] or {}).get("shadow_balance", 10_000))
            return AccountInfo(balance=bal, equity=bal)
        raise Skip("no_account_snapshot", "router has not reported this account yet")

    def _default_spec(self, symbol: str) -> SymbolSpec | None:
        i = self.catalog.info(symbol)
        if not i:
            return None
        return SymbolSpec(point=i.point, tick_size=i.point, tick_value=i.point * i.contract_size,
                          contract_size=i.contract_size)

    async def _quote(self, account_id: str, symbol: str) -> float | None:
        """The live price: from the account's own terminal when it has one, else any member's terminal."""
        own, shared = await self.c.redis.mget(f"{self.p}:quote:acct:{account_id}", f"{self.p}:quote:{symbol}")
        price = json.loads(own).get(symbol) if own else None
        return price or (float(shared) if shared else None)

    async def _open(self, sig: ParsedSignal, rule: dict, *, safety_pips: float | None = None,
                    legs_wanted: int | None = None) -> list[TradeIntent]:
        if rule["connector_kind"] == "options":
            raise Skip("unsupported_signal_kind", "CFD signal on an options-only account")
        limits = rule["limits"] or {}
        if strategy.on(rule) and rule["connector"] not in strategy.CONNECTORS:
            raise Skip("strategy_connector", "waiting entry orders can only be followed on Practice and MetaTrader with our EA")
        info = await self._account(rule)
        broker_sym = resolve_symbol(sig.symbol, rule["symbol_map"] or {}, set(info.symbols) or None)
        if broker_sym is None:
            raise Skip("symbol_unavailable", sig.symbol)
        spec = info.symbols.get(broker_sym) or self._default_spec(sig.symbol)
        if spec is None:
            raise Skip("symbol_unavailable", f"no spec for {broker_sym}")
        quote = await self._quote(rule["broker_account_id"], broker_sym)
        max_pts = limits.get("max_entry_slippage_points")
        if limits.get("max_entry_pips"):  # set in the app, in pips: "skip if price is this far from entry"
            max_pts = float(limits["max_entry_pips"]) * self._pip_for(sig.symbol) / (spec.point or 0.01)
        if strategy.on(rule) and safety_pips is None:
            max_pts = None  # the entry order waits for the alert's price instead of chasing it
        if (reason := entry_passed(sig, quote, max_pts, spec.point)):
            raise Skip(reason)

        ref = (sig.entry.reference_price() if sig.entry else None) or quote
        pip = sig.pip or (self.catalog.info(sig.symbol).pip if self.catalog.info(sig.symbol) else spec.point * 10)
        sl, tps = sig.sl, list(sig.tps)
        sign = 1 if sig.side == "buy" else -1
        if safety_pips is not None:  # "BUY NOW": the safety SL from the live price, our pip size
            if quote is None:
                raise Skip("no_price", "no live price yet to place the safety stop loss")
            ref, tps = quote, []
            sl = round(quote - sign * safety_pips * self._pip_for(sig.symbol, spec), 6) if safety_pips else None
        if sl is None and sig.sl_pips is not None and ref is not None:
            sl = round(ref - sign * sig.sl_pips * pip, 6)
        if not tps and sig.tp_pips and ref is not None:
            tps = [round(ref + sign * t * pip, 6) for t in sig.tp_pips]
        if self.checks and limits.get("require_sl", True) and sl is None and safety_pips is None:
            raise Skip("missing_sl", "rule requires a stop loss")

        if (mx := limits.get("max_open_trades")) is not None:
            # a signal split over TP1/TP2/runner is one trade to the trader: count signals, not legs;
            # signals sent in the last seconds count too (their trades may not be recorded yet)
            n = await self.c.db.fetchval(
                "select count(*) from (select signal_id from positions where broker_account_id=$1 and status='open' "
                "union select signal_id from trade_intents where broker_account_id=$1 and action='open' "
                "and created_at > now() - interval '20 seconds' and signal_id <> $2) x",
                rule["broker_account_id"], sig.signal_id)
            if n >= int(mx):
                raise Skip("max_open_trades", f"{n} signals open")
        if (mdl := limits.get("max_daily_loss")) is not None:
            pnl = await self.c.db.fetchval(
                "select coalesce(sum(profit),0) from positions where broker_account_id=$1 and status='closed' "
                "and closed_at >= date_trunc('day', now())", rule["broker_account_id"])
            if float(pnl) <= -abs(float(mdl)):
                raise Skip("max_daily_loss", f"today {float(pnl):.2f}")

        mode = rule["sizing_mode"]
        if mode == "fixed":
            vol = float(rule["fixed_lots"] or spec.volume_min)
        elif mode == "multiplier":
            vol = float(rule["fixed_lots"] or spec.volume_min) * float(rule["multiplier"] or 1)
        elif mode == "risk_pct":
            if (sl is None or ref is None) and not self.checks:
                vol = float(spec.volume_min)  # checks off: no SL/price to size from, trade the minimum
            elif sl is None or ref is None:
                raise Skip("sizing", "risk sizing needs entry/market price and SL")
            else:
                try:
                    vol = risk_lots(info.balance, float(rule["risk_pct"]), ref, sl, spec)
                except SizingError as e:
                    raise Skip("sizing", str(e)) from e
        else:
            raise Skip("sizing", f"sizing mode {mode} not valid for CFD signals")
        n_legs = legs_wanted or (len(tps) + (1 if sig.runner else 0))
        if sig.lots and not limits.get("ignore_channel_lots") and not strategy.on(rule):  # "USE 0.05": the channel's size, within max lot
            vol = float(sig.lots)
        elif sig.positions and not strategy.on(rule):  # "5 positions": five trades of the usual per-trade size
            vol = vol * sig.positions / max(n_legs, 1)
        if sig.positions and not strategy.on(rule):
            n_legs = sig.positions
        try:
            total = finalize(vol, spec, float(rule["max_lot"]))
        except SizingError as e:
            raise Skip("below_min_lot", str(e)) from e

        # one leg per TP, plus a runner with no TP for "TP: Open"; legs below the minimum lot merge
        legs = strategy.halves(total, spec) if strategy.on(rule) else split_tps(total, max(n_legs, 1), spec, rule["tp_split"])
        if strategy.on(rule) and len(legs) < strategy.MIN_LEGS:
            raise Skip("strategy_size", f"{total:g} lots can't be split in two at this broker (smallest trade {spec.volume_min:g})")
        order_type = sig.entry.type if sig.entry and sig.entry.type in ("limit", "stop") else "market"
        price = sig.entry.price if order_type != "market" else None
        if safety_pips is None and strategy.on(rule):
            order_type, price = strategy.entry_order(sig, rule, quote, self._pip_for(sig.symbol, spec))
        out = []
        for i, lots in enumerate(legs):
            tp = tps[i] if i < len(tps) else None
            out.append(TradeIntent(**self._base(
                sig, rule, idempotency_key=f"{sig.signal_id}:{rule['id']}:open:{i}", action="open",
                symbol=broker_sym, side=sig.side, order_type=order_type, price=price, ref_price=ref,
                volume=lots, sl=sl, tp=tp, tp_index=i + 1 if tp is not None or len(legs) > 1 else None)))
        return out

    # ------------------------------------------------------------------ signals in pieces
    def _pip_for(self, symbol: str | None, spec: SymbolSpec | None = None) -> float:
        """Our pip size for a canonical or broker symbol (XAUUSDm -> XAUUSD's 0.1)."""
        s = (symbol or "").upper()
        info = self.catalog.info(s) or next((self.catalog.info(k) for k in sorted(self.catalog.symbols, key=len, reverse=True)
                                             if s.startswith(k)), None)
        if info:
            return info.pip
        return spec.point * 10 if spec else 0.0001

    def _now_key(self, rule: dict, sig: ParsedSignal) -> str:
        return f"{self.p}:now:{rule['id']}:{sig.channel_id}:{(sig.symbol or '').upper()}:{sig.side}"

    async def _open_now(self, sig: ParsedSignal, rule: dict) -> list[TradeIntent]:
        limits = rule["limits"] or {}
        if not limits.get("enter_on_now"):
            raise Skip("levels_to_follow", "the channel gave only the direction; its SL/TP post opens the trade")
        # the same "SELL GOLD NOW" again within seconds is the channel repeating itself, not a new entry
        window = int(float(limits.get("now_repeat_window_s", 60)))
        rep_key = f"{self._now_key(rule, sig)}:rep:{sig.lots or ''}:{sig.positions or ''}"  # a new lot size is a new order
        if window > 0 and not await self.c.redis.set(rep_key, sig.signal_id, nx=True, ex=window):
            if (await self.c.redis.get(rep_key)) != sig.signal_id:
                raise Skip("duplicate_signal", f"the same {sig.symbol} {sig.side} was posted again within {window} s")
        pips = float(limits["safety_sl_pips"] if limits.get("safety_sl_pips") is not None else self.c.settings.risk_now_safety_sl_pips)
        if strategy.on(rule):
            pips = 0.0  # no temporary stop: the alert's own, or the strategy's clock closes the trade
        legs = int(limits.get("now_legs") or 3) if rule["tp_split"] != "first_only" else 1
        # enter at the live price; a price in the post is only a hint
        bare = sig.model_copy(update={"entry": None, "sl": None, "sl_pips": None, "tps": [], "tp_pips": []})
        return await self._open(bare, rule, safety_pips=pips, legs_wanted=legs)

    async def _remember_now(self, sig: ParsedSignal, rule: dict, intents: list[TradeIntent]) -> None:
        """After a NOW head was sent: wait for its alert, and check back when the wait is over."""
        if not (sig.kind == "open" and sig.levels_pending and intents) or rule["mode"] == "shadow" or sig.test:
            return
        wait = int(self.c.settings.risk_now_wait_s)
        key = self._now_key(rule, sig)
        await self.c.redis.set(key, json.dumps({"signal_id": sig.signal_id, "message_id": sig.source.message_id}),
                               ex=wait + 600)
        await self.c.redis.zadd(f"{self.p}:nowwait", {json.dumps({
            "key": key, "signal_id": sig.signal_id, "message_id": sig.source.message_id, "channel_id": sig.channel_id,
            "rule_id": rule["id"], "user_id": rule["user_id"], "broker_account_id": rule["broker_account_id"],
            "sl": intents[0].sl, "symbol": sig.symbol, "side": sig.side}): time.time() + wait})

    async def _attach_alert(self, sig: ParsedSignal, rule: dict) -> list[TradeIntent] | None:
        """The full alert for trades a NOW post already opened: set its SL/TP on them (or close
        them if price is already past its SL). None when there is nothing to complete."""
        key = self._now_key(rule, sig)
        raw = await self.c.redis.get(key)
        if not raw:
            return None
        head = json.loads(raw)
        await self._settled(rule, sig.channel_id)
        positions = await self._open_positions(rule["broker_account_id"], sig.channel_id, head["message_id"])
        await self.c.redis.delete(key)
        if not positions:
            return None  # the NOW trades are gone (stopped out, closed by hand): treat the alert as new
        await self.c.redis.set(f"{self.p}:msgalias:{sig.channel_id}:{sig.source.message_id}", head["message_id"],
                               ex=14 * 86400)  # replies to the alert reach the trades of the NOW post
        quote = await self._quote(positions[0]["broker_account_id"], positions[0]["symbol"])
        sign = 1 if sig.side == "buy" else -1
        pip = sig.pip or self._pip_for(sig.symbol)
        out = []
        for i, p in enumerate(positions):
            op = float(p["open_price"])
            sl = sig.sl if sig.sl is not None else (round(op - sign * sig.sl_pips * pip, 6) if sig.sl_pips else None)
            if sl is not None and self._typo_stop(rule, sl, p):
                self.c.log.warning("alert's SL looks like a typing mistake; not used", extra=ctx(sl=sl, ticket=p["ticket"]))
                sl = None
            if sl is not None and self._much_wider(sl, p):
                # price ran away between the two posts, or a digit is wrong: the safety stop is the most
                # the customer agreed to lose here, so it stays
                self.c.log.warning("alert's SL is much wider than the safety SL; safety SL kept", extra=ctx(sl=sl, ticket=p["ticket"]))
                sl = None
            tps = list(sig.tps) or [round(op + sign * t * pip, 6) for t in sig.tp_pips]
            targets = tps + ([None] if sig.runner else []) or [None]
            tp = targets[min(i, len(targets) - 1)]
            if tp is not None and ((tp - (quote if quote is not None else op)) * sign <= 0 or self._not_a_level(tp, p)):
                tp = None  # "SELL @4660" while gold is at 3660: a target price has passed already is no target
            if quote is not None and sl is not None and (quote - sl) * sign <= 0:
                out.append(self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])))
            else:
                out.append(self._ticket_intent(sig, rule, p, "modify", sl=sl if sl is not None else p["sl"], tp=tp))
        self.c.log.info("alert completed the NOW trades", extra=ctx(rule=rule["id"], legs=len(out),
                                                                     head=head["message_id"]))
        return out

    async def watch_now(self, interval: float = 5.0) -> None:
        """NOW trades whose alert never came: tell the customer (once), the safety SL stays."""
        zkey = f"{self.p}:nowwait"
        while not self.c.stop.is_set():
            try:
                for item in await self.c.redis.zrangebyscore(zkey, 0, time.time()):
                    if not await self.c.redis.zrem(zkey, item):
                        continue  # another worker took it
                    w = json.loads(item)
                    if w["sl"] is None:
                        continue  # the strategy's trades have no safety stop; its clock closes them
                    raw = await self.c.redis.get(w["key"])
                    if not raw or json.loads(raw).get("signal_id") != w["signal_id"]:
                        continue  # the alert came (or a newer NOW replaced it)
                    # the key stays (it expires by itself): a late or corrected alert still finds its trades
                    n = await self.c.db.fetchval(
                        "select count(*) from positions where broker_account_id=$1 and channel_id=$2 "
                        "and source_message_id=$3 and status='open'", w["broker_account_id"], w["channel_id"], w["message_id"])
                    if not n:
                        continue
                    what = f"{(w.get('side') or '').upper()} {w.get('symbol') or ''}".strip()
                    await self.c.bus.publish(Topic.RISK_LIMIT_HIT, RiskLimitHit(
                        user_id=w["user_id"], broker_account_id=w["broker_account_id"], copy_rule_id=w["rule_id"],
                        signal_id=w["signal_id"], limit="levels_missing",
                        detail=f"{what}: no SL/TP from the channel; {n} trade(s) on the safety stop loss at {w['sl']:g}"))
            except Exception:
                self.c.log.exception("now-watch failed")
            try:
                await asyncio.wait_for(self.c.stop.wait(), interval)
            except asyncio.TimeoutError:
                pass

    async def _options(self, sig: ParsedSignal, rule: dict) -> list[TradeIntent]:
        if rule["connector_kind"] not in ("options", "paper") and rule["mode"] == "live":
            raise Skip("unsupported_signal_kind", "options signal on a CFD account")
        limits = rule["limits"] or {}
        stake = float(rule["stake"] or sig.options.stake or 0)
        if rule["sizing_mode"] == "multiplier" and sig.options.stake:
            stake = sig.options.stake * float(rule["multiplier"] or 1)
        if stake <= 0:
            raise Skip("sizing", "no stake configured")
        if (ms := limits.get("max_stake")) is not None and stake > float(ms):
            stake = float(ms)
        sym = (rule["symbol_map"] or {}).get(sig.symbol, sig.symbol)
        return [TradeIntent(**self._base(sig, rule, idempotency_key=f"{sig.signal_id}:{rule['id']}:options:0",
                                         action="open", symbol=sym, side=sig.side, volume=stake,
                                         options=sig.options.model_copy(update={"stake": stake}),
                                         max_lot=None))]

    # ------------------------------------------------------------------ follow-ups
    async def _settled(self, rule: dict, channel_id: str, timeout: float = 12.0) -> None:
        """MetaTrader fills a signal's trades one by one, so an update posted seconds after the signal
        could miss the last of them: wait until every order just sent has an answer and is booked."""
        end = time.monotonic() + timeout
        while await self.c.db.fetchval(
                "select exists (select 1 from trade_intents i left join orders o on o.intent_id = i.id "
                "where i.broker_account_id = $1 and i.action = 'open' and i.created_at > now() - interval '15 seconds' "
                "and i.payload->>'channel_id' = $2 and (o.id is null or (o.status = 'executed' "
                "and o.created_at > now() - interval '2 seconds' and not exists (select 1 from positions p "
                "where p.broker_account_id = o.broker_account_id and p.ticket = o.ticket))))",
                rule["broker_account_id"], channel_id) and time.monotonic() < end:
            await asyncio.sleep(0.1)

    async def _open_positions(self, account_id: str, channel_id: str, message_id: int | None,
                              symbol: str | None = None) -> list[dict]:
        if message_id is None:  # no reply: latest signal on this channel with open trades
            message_id = await self.c.db.fetchval(
                "select source_message_id from positions where broker_account_id=$1 and channel_id=$2 "
                "and status='open' and ($3::text is null or symbol like $3 || '%') "
                "order by opened_at desc limit 1", account_id, channel_id, symbol)
            if message_id is None:
                return []
        sql = ("select * from positions where broker_account_id=$1 and channel_id=$2 and source_message_id=$3 "
               "and status='open' order by tp_index nulls last, opened_at")
        rows = await self.c.db.fetch(sql, account_id, channel_id, message_id)
        if not rows and (alias := await self.c.redis.get(f"{self.p}:msgalias:{channel_id}:{message_id}")):
            rows = await self.c.db.fetch(sql, account_id, channel_id, int(alias))  # a reply to a NOW trade's alert
        return [dict(r) for r in rows]

    async def _followup(self, sig: ParsedSignal, rule: dict) -> list[TradeIntent]:
        if sig.all_signals:  # "close ALL profit positions": every open signal of this channel
            positions = [dict(r) for r in await self.c.db.fetch(
                "select * from positions where broker_account_id=$1 and channel_id=$2 and status='open' "
                "and ($3::text is null or symbol like $3 || '%') order by opened_at",
                rule["broker_account_id"], sig.channel_id, sig.symbol)]
        else:
            positions = await self._open_positions(rule["broker_account_id"], sig.channel_id,
                                                   sig.source.reply_to_id, sig.symbol)
            if not positions and sig.source.reply_to_id is not None and sig.parser_profile != "deleted":
                positions = await self._through_replies(rule["broker_account_id"], sig.channel_id, sig.source.reply_to_id)
        if not positions:
            raise Skip("no_open_positions", f"nothing to {sig.kind} for message {sig.source.reply_to_id}")
        if sig.profit_only:
            positions = await self._in_profit(positions)
            if not positions:
                raise Skip("none_in_profit", "no trade is in profit right now, so none was closed")
            return [self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])) for p in positions]
        if sig.cancel_pending:
            positions = await self._pending_only(positions)
            if not positions:
                raise Skip("nothing_pending", "every order of this signal has already filled, so the running trades stay open")
            return [self._cancel_intent(sig, rule, p) for p in positions]
        quote = None
        if sig.move_sl_to_entry:
            quote = await self._quote(positions[0]["broker_account_id"], positions[0]["symbol"])
        if sig.kind == "modify" and sig.new_tp is not None and sig.new_sl is None and not sig.move_sl_to_entry \
                and strategy.no_tps(rule):
            raise Skip("tps_off", "the channel moved a take profit, and this strategy leaves them out")
        if sig.kind == "modify" and sig.new_tp_index and sig.new_sl is None and not sig.move_sl_to_entry:
            # "Change TP3 to 2680": the TP3 trade only (a single-trade copy has just the one TP to change)
            leg = [p for p in positions if (p["tp_index"] or 1) == sig.new_tp_index] if len(positions) > 1 else positions
            if not leg:
                raise Skip("no_open_positions", f"TP{sig.new_tp_index}'s trade is not open any more")
            return [self._ticket_intent(sig, rule, p, "modify", tp=tp) for p in leg if (tp := self._new_tp(sig, rule, p))]
        if sig.kind == "modify" and strategy.on(rule) and strategy.is_profit_post(sig):
            sig = sig.model_copy(update={"kind": "close", "close_fraction": 0.5})
        if sig.kind == "modify":
            if sig.new_sl is not None and strategy.on(rule) and await self.c.redis.exists(self._cut_key(rule, positions[0])):
                raise Skip("sl_kept", "half is banked, so the stop loss stays at your entry price")
            out = [i for p in positions if (i := self._move_sl(sig, rule, p, quote))]
            if not out:
                raise Skip("sl_not_movable", "price is not past entry yet")
            return out
        frac = sig.close_fraction or 1.0
        if frac >= 1.0:
            return [self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])) for p in positions]
        if strategy.on(rule):
            # profit is being taken on a trade this account never got into: the entry is gone
            waiting = await self._pending_only(positions)
            cancelled = [self._cancel_intent(sig, rule, p) for p in waiting]
            positions = [p for p in positions if p not in waiting]
            if not positions:
                return cancelled
            return cancelled + await self._cut(sig, rule, positions)
        if await self._already_banked(sig, rule, positions[0]):
            # "+90 pips, secure 50%" after "+60 pips, lock in half": the channel repeats itself while the
            # trade runs. The part that was left running keeps running; only its SL may still move.
            out = [i for p in positions if (i := self._move_sl(sig, rule, p, quote)) and self._tighter(i, p)] \
                if sig.move_sl_to_entry or sig.new_sl is not None else []
            if not out:
                raise Skip("already_banked", "part of this trade was already closed; the rest keeps running")
            return out
        if len(positions) > 1:  # multi-TP: close the nearest-TP legs fully, never more than asked
            n = max(1, math.floor(len(positions) * frac + 1e-9))
            out = [self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])) for p in positions[:n]]
            rest = positions[n:]
        else:
            p = positions[0]
            spec = self._default_spec(sig.symbol or "") or SymbolSpec(point=0.01, tick_size=0.01, tick_value=1)
            vol = round_down(float(p["volume"]) * frac, spec.volume_step)
            out = [self._ticket_intent(sig, rule, p, "close", volume=vol)] if vol >= spec.volume_min else []
            rest = positions
        # "lock in half and shift to BE+": the legs still open move their SL too
        if sig.move_sl_to_entry or sig.new_sl is not None:
            out += [i for p in rest if (i := self._move_sl(sig, rule, p, quote))]
        if not out:
            why = "the trade is already the minimum lot, so half of it can't be closed"
            if sig.move_sl_to_entry:
                why += ", and price hasn't passed entry yet, so the stop loss stays where it is"
            raise Skip("below_min_lot", why)
        return out

    async def _in_profit(self, positions: list[dict]) -> list[dict]:
        """Trades whose price is past their entry now (by the live quote; else the broker's profit)."""
        out = []
        for p in positions:
            quote = await self._quote(p["broker_account_id"], p["symbol"])
            if quote is not None and p["open_price"]:
                gain = (quote - float(p["open_price"])) * (1 if p["side"] == "buy" else -1)
            else:
                gain = float(p.get("profit") or 0)
            if gain > 0:
                out.append(p)
        return out

    async def _pending_only(self, positions: list[dict]) -> list[dict]:
        """Legs placed as limit/stop orders that have not filled yet. The broker says which ones wait
        (its last snapshot); for an order newer than that, by where price is. Market legs, and any leg
        we can't price, are treated as filled, so a cancel never closes a running trade."""
        if not positions:
            return []
        snap = json.loads(await self.c.redis.get(f"{self.p}:acct:{positions[0]['broker_account_id']}:waiting") or "{}")
        tickets = [p["ticket"] for p in positions]
        rows = await self.c.db.fetch(
            "select o.ticket, i.payload->>'order_type' as ot from orders o join trade_intents i on i.id = o.intent_id "
            "where o.broker_account_id = $1 and o.ticket = any($2::text[]) and o.action = 'open'",
            positions[0]["broker_account_id"], tickets)
        kinds = {r["ticket"]: r["ot"] for r in rows}
        quote = await self._quote(positions[0]["broker_account_id"], positions[0]["symbol"])
        out = []
        for p in positions:
            if kinds.get(p["ticket"]) in ("limit", "stop") and p["opened_at"].timestamp() < snap.get("at", 0) - 15:
                if p["ticket"] in snap["tickets"]:
                    out.append(p)
                continue
            if quote is None:
                continue
            ot, op, buy = kinds.get(p["ticket"]), float(p["open_price"] or 0), p["side"] == "buy"
            waiting = ((ot == "limit" and (quote > op if buy else quote < op))
                       or (ot == "stop" and (quote < op if buy else quote > op)))
            if waiting:
                out.append(p)
        return out

    def _move_sl(self, sig: ParsedSignal, rule: dict, p: dict, quote: float | None) -> TradeIntent | None:
        """Entry, entry + the account's BE+ buffer, or the new SL. A level price has not passed
        yet (the broker would refuse it) falls back to plain entry, else nothing."""
        if not sig.move_sl_to_entry:
            if sig.new_sl is not None and (self._typo_stop(rule, sig.new_sl, p) or self._much_wider(sig.new_sl, p) or self._not_a_level(sig.new_sl, p)):
                raise Skip("sl_too_far", f"{sig.new_sl:g} is much further away than the stop loss you have")
            tp = self._new_tp(sig, rule, p)
            if sig.new_sl is None and tp is None:
                return None
            return self._ticket_intent(sig, rule, p, "modify", sl=sig.new_sl, tp=tp)
        op = float(p["open_price"])
        sign = 1 if p["side"] == "buy" else -1
        sl = op
        if sig.be_plus and not strategy.on(rule):  # the strategy moves the SL to the entry itself
            lim = rule["limits"] or {}
            pips = float(lim["be_plus_pips"] if lim.get("be_plus_pips") is not None else self.c.settings.risk_be_plus_pips)
            sl = round(op + sign * pips * self._pip_for(p["symbol"]), 6)
        if quote is not None and (quote - sl) * sign <= 0:
            sl = op
            if (quote - sl) * sign <= 0:
                return None
        return self._ticket_intent(sig, rule, p, "modify", sl=sl, tp=self._new_tp(sig, rule, p))

    @staticmethod
    def _not_a_level(price: float, p: dict) -> bool:
        """More than 10% from the entry: a misread number ("TP1 to be 4142" read as 1), not a level."""
        return bool(p["open_price"]) and abs(price - float(p["open_price"])) > 0.1 * float(p["open_price"])

    @staticmethod
    def _typo_stop(rule: dict, sl: float, p: dict) -> bool:
        """The strategy enters without a stop, so there is none to compare the first one with."""
        return strategy.on(rule) and p["sl"] is None and bool(p["open_price"]) \
            and abs(sl - float(p["open_price"])) > strategy.MAX_STOP * float(p["open_price"])

    @staticmethod
    def _much_wider(sl: float, p: dict) -> bool:
        """One wrong digit in "SL to 4233": would this stop risk several times what the trade risks now?"""
        if p["sl"] is None or not p["open_price"]:
            return False
        op, now = float(p["open_price"]), float(p["sl"])
        looser = (sl - now) * (1 if p["side"] == "buy" else -1) < 0
        return looser and abs(sl - op) > 0.01 * op and abs(sl - op) > 3 * abs(now - op)

    def _new_tp(self, sig: ParsedSignal, rule: dict, p: dict) -> float | None:
        if sig.new_tp is None or strategy.no_tps(rule):
            return None
        if self._not_a_level(sig.new_tp, p):
            raise Skip("tp_too_far", f"{sig.new_tp:g} is not a price near this trade")
        return sig.new_tp

    @staticmethod
    def _tighter(i: TradeIntent, p: dict) -> bool:
        return i.sl is not None and (p["sl"] is None or (i.sl - float(p["sl"])) * (1 if p["side"] == "buy" else -1) > 0)

    async def _through_replies(self, account_id: str, channel_id: str, message_id: int) -> list[dict]:
        """Follow a reply back through the channel's posts (updates, pictures, stickers) to the one that
        opened trades here. Stops at the first post that did, even when its trades are closed: an
        update of a finished signal must never touch another one."""
        mid: int | None = message_id
        for _ in range(60):
            if mid is None:
                return []
            source = await self.c.redis.get(f"{self.p}:msgalias:{channel_id}:{mid}")
            if await self.c.db.fetchval(
                    "select exists(select 1 from positions where broker_account_id=$1 and channel_id=$2 "
                    "and source_message_id = any($3::bigint[]))", account_id, channel_id,
                    [mid, *([int(source)] if source else [])]):
                return await self._open_positions(account_id, channel_id, mid)
            row = await self.c.db.fetchrow(
                "select reply_to_id, status, created_at, coalesce(reason, '') as reason from signals "
                "where channel_id=$1 and message_id=$2 order by edit_version limit 1", channel_id, mid)
            if row is None:
                return []
            if row["reply_to_id"] is None and row["status"] == "rejected" and row["reason"].startswith("low_confidence"):
                # an alert that could not be read: its trades are the ones the "BUY NOW" just before it opened
                head = await self.c.db.fetchval(
                    "select p.source_message_id from positions p join signals s on s.id = p.signal_id "
                    "where p.broker_account_id=$1 and p.channel_id=$2 and p.status='open' "
                    "and p.source_message_id between $3 - 6 and $3 - 1 and s.created_at > $4::timestamptz - interval '5 minutes' "
                    "order by p.source_message_id desc limit 1", account_id, channel_id, mid, row["created_at"])
                return await self._open_positions(account_id, channel_id, head) if head is not None else []
            mid = row["reply_to_id"] if row["reply_to_id"] != mid else None
        return []

    async def _already_banked(self, sig: ParsedSignal, rule: dict, p: dict) -> bool:
        """Was part of this signal's trade closed before? The first such post wins; a re-delivery of
        that same post passes (trade_intents keys stop doubles). "Close another half" is a new order."""
        key = f"{self.p}:banked:{rule['id']}:{p['channel_id']}:{p['source_message_id']}"
        if await self.c.redis.set(key, sig.signal_id, nx=True, ex=14 * 86400):
            return False
        return (await self.c.redis.get(key)) != sig.signal_id and not strategy.ANOTHER.search(sig.raw_text)

    def _cut_key(self, rule: dict, p: dict) -> str:
        return f"{self.p}:banked:cut:{rule['id']}:{p['channel_id']}:{p['source_message_id']}"

    async def _cut(self, sig: ParsedSignal, rule: dict, positions: list[dict], *, by_hand: bool = False) -> list[TradeIntent]:
        """The strategy takes profit: half of what is left closes, the rest gets its SL at the entry.
        A post counts as a new update only when price has moved on since the last cut."""
        first = positions[0]
        key = self._cut_key(rule, first)
        last = json.loads(await self.c.redis.get(key) or "{}")
        quote = await self._quote(first["broker_account_id"], first["symbol"])
        now = time.time()
        sign = 1 if first["side"] == "buy" else -1
        if last.get("by") == sig.signal_id:  # the same post delivered again: the same trades, never the next half
            closing = [p for p in positions if p["ticket"] in last["tickets"]]
            rest = [p for p in positions if p not in closing]
        else:
            if last and now - last["at"] < strategy.IN_FLIGHT_S:
                positions = [p for p in positions if p["ticket"] not in last["tickets"]]
            closing = strategy.half_of(positions)
            stepping = strategy.step_pips(rule["limits"]) > 0
            if closing and not by_hand and (stepping or not strategy.ANOTHER.search(sig.raw_text)):
                # what already closed at a profit counts too: TP1, or the customer in MetaTrader
                done = [float(r["close_price"]) for r in await self.c.db.fetch(
                    "select close_price from positions where broker_account_id=$1 and channel_id=$2 and source_message_id=$3 "
                    "and status='closed' and signal_id=$4 and closed_at > opened_at and close_price is not null",
                    first["broker_account_id"], first["channel_id"], first["source_message_id"], first["signal_id"])]
                if last and stepping:
                    done, last = [], {**last, "price": None}  # after the first half only price takes more
                if last.get("price") is not None:
                    done.append(last["price"])
                gap = strategy.cut_pips(rule["limits"]) * self._pip_for(first["symbol"])
                if (done or last) and (quote is None or not done
                                       or (quote - max(x * sign for x in done) * sign) * sign < gap - 1e-9):
                    closing = []
            rest = [p for p in positions if p not in closing]
            if closing:
                await self.c.redis.set(key, json.dumps({"by": sig.signal_id, "at": now, "price": quote,
                                                        "tickets": [p["ticket"] for p in closing]}), ex=14 * 86400)
        out = [self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])) for p in closing]
        to_entry = sig.model_copy(update={"move_sl_to_entry": True})
        moves = {p["ticket"]: i for p in rest if (i := self._move_sl(to_entry, rule, p, quote)) and self._tighter(i, p)}
        if closing and last.get("by") is None:
            self._ladder(sig, rule, rest, quote, moves)
        out += moves.values()
        if not out:
            raise Skip("already_banked", "half was already taken at about this price, or only the last part is left; it keeps running")
        return out

    def _ladder(self, sig: ParsedSignal, rule: dict, rest: list[dict], quote: float | None, moves: dict[str, TradeIntent]) -> None:
        """After the first half: the next halves wait at the broker as take profits, one every step
        further on, so they work even while PipStream is offline. The last trade runs."""
        step = strategy.step_pips(rule["limits"]) * (self._pip_for(rest[0]["symbol"]) if rest else 0)
        if not step or quote is None or not strategy.no_tps(rule):
            return
        sign = 1 if rest[0]["side"] == "buy" else -1
        base = max(quote * sign, float(rest[0]["open_price"]) * sign) * sign
        ladder = sorted(rest, key=lambda p: -float(p["volume"]))
        for n, p in enumerate(ladder if (rule["limits"] or {}).get("step_last") else ladder[:-1], 1):
            i = moves.get(p["ticket"]) or self._ticket_intent(sig, rule, p, "modify")
            moves[p["ticket"]] = i.model_copy(update={"tp": round(base + sign * n * step, 6)})

    async def _edit_to_modify(self, sig: ParsedSignal, rule: dict, positions: list[dict]) -> list[TradeIntent]:
        out = []
        waiting = await self._pending_only(positions)
        if waiting and len(waiting) == len(positions):
            # nothing filled yet: replace the orders, so entry, SL and TPs are all the corrected ones
            fresh = await self._open(sig, rule)
            old = positions[0]
            if fresh and (fresh[0].price != float(old["open_price"] or 0) or fresh[0].sl != float(old["sl"] or 0)
                          or fresh[0].order_type == "market"):
                return [self._cancel_intent(sig, rule, p) for p in waiting] + fresh
            raise Skip("edit_no_change", "edit did not change SL/TP")
        if strategy.on(rule):
            if await self.c.redis.exists(self._cut_key(rule, positions[0])):
                raise Skip("sl_kept", "half is banked, so the stop loss stays at your entry price")
            if sig.sl is not None and self._typo_stop(rule, sig.sl, positions[0]):
                raise Skip("sl_too_far", f"{sig.sl:g} is much further away than a stop loss of this channel")
        for p in positions:
            idx = (p["tp_index"] or 1) - 1
            tp = sig.tps[idx] if idx < len(sig.tps) else None
            if (sig.sl is not None and float(p["sl"] or 0) != sig.sl) or (tp is not None and float(p["tp"] or 0) != tp):
                out.append(self._ticket_intent(sig, rule, p, "modify", sl=sig.sl, tp=tp))
        if not out:
            raise Skip("edit_no_change", "edit did not change SL/TP")
        return out

    # ------------------------------------------------------------------ automatic management
    async def _rules(self, channel_id: str) -> list[dict]:
        """The channel's active rules, each as its customer may use it."""
        return [strategy.allowed_only(dict(r)) for r in await self.c.db.fetch(RULES_SQL, channel_id)]

    async def _rule_for(self, p: dict) -> dict | None:
        for r in await self._rules(p["channel_id"]):
            if r["user_id"] == p["user_id"] and r["broker_account_id"] == p["broker_account_id"]:
                return r
        return None

    @staticmethod
    def _auto_sig(p: dict, tag: str, **kw) -> ParsedSignal:
        return ParsedSignal(signal_id=tag, channel_id=p["channel_id"], kind="modify", confidence=1.0, raw_text=tag,
                            parser_profile="auto", source=SignalSource(message_id=p["source_message_id"]), **kw)

    async def on_closed(self, ev: Event) -> None:
        """Break-even after TP1 (per rule, limits.be_after_tp1): when the first leg of a split signal
        closes at the broker in profit (its TP), the legs still open move their SL to entry (plus the
        BE+ buffer when price allows), the way a trader secures a running signal."""
        tc: TradeClosed = ev.parse()
        if tc.reason == "intent" or (tc.reason == "sl"):
            return
        p = await self.c.db.fetchrow("select * from positions where broker_account_id=$1 and ticket=$2",
                                     tc.broker_account_id, tc.ticket)
        if not p:
            return
        p = dict(p)
        rule = await self._rule_for(p)
        # the strategy protects the rest however profit was taken: a TP, or the customer in MetaTrader
        if not rule or not (strategy.on(rule) or (p["tp_index"] == 1 and p["tp"] is not None
                                                  and (rule["limits"] or {}).get("be_after_tp1"))):
            return
        # without a reported profit (EA accounts), judge by where price is: past entry towards the TP
        quote = await self._quote(p["broker_account_id"], p["symbol"])
        sign = 1 if p["side"] == "buy" else -1
        won = tc.reason == "tp" or (tc.profit is not None and tc.profit > 0) or \
            (tc.profit is None and quote is not None and (quote - float(p["open_price"])) * sign > 0)
        if not won:
            return
        rest = [dict(r) for r in await self.c.db.fetch(
            "select * from positions where broker_account_id=$1 and channel_id=$2 and source_message_id=$3 "
            "and status='open' and ticket <> $4", p["broker_account_id"], p["channel_id"], p["source_message_id"], p["ticket"])]
        if not rest:
            return
        sig = self._auto_sig(p, f"auto_be_{p['broker_account_id']}_{p['ticket']}", move_sl_to_entry=True, be_plus=True)
        intents = [i for x in rest if (i := self._move_sl(sig, rule, x, quote))
                   and i.sl is not None and x_sl_better(i.sl, rest, i.ticket, sign)]
        if strategy.on(rule) and await self.c.redis.set(self._cut_key(rule, p), json.dumps(
                {"by": sig.signal_id, "at": time.time(), "price": quote, "tickets": [p["ticket"]]}), nx=True, ex=14 * 86400):
            # the customer took the first part in MetaTrader: the 50 pip steps start from here
            moves = {i.ticket: i for i in intents}
            self._ladder(sig, rule, rest, quote, moves)
            intents = list(moves.values())
        for intent in intents:
            await self._emit(intent, ev.trace_id)
        if intents:
            self.c.log.info("TP1 hit: rest moved to break-even", extra=ctx(rule=rule["id"], legs=len(intents)))

    async def watch_strategy(self, interval: float = 5.0) -> None:
        while not self.c.stop.is_set():
            try:
                await self.strategy_once()
            except Exception:
                self.c.log.exception("strategy watch failed")
            with contextlib.suppress(asyncio.TimeoutError):
                await asyncio.wait_for(self.c.stop.wait(), interval)

    async def strategy_once(self, now: datetime | None = None) -> None:
        """The strategy's clock: a trade that never got a stop loss is closed after limits.no_stop_minutes,
        an entry order that never filled is cancelled after its wait, and what is still open after limits.hold_hours is closed (tried again every 15 minutes if the broker refuses)."""
        now = now or datetime.now(timezone.utc)
        rows = [dict(r) for r in await self.c.db.fetch(
            "select p.*, r.limits as rule_limits from positions p join copy_rules r on r.user_id = p.user_id "
            "and r.channel_id = p.channel_id and r.broker_account_id = p.broker_account_id "
            "where p.status = 'open' and (r.limits->>'strategy' = $1 or r.limits ? 'strategy_ended')", strategy.BANK_HALF)]
        told = set()
        for p in rows:
            if not strategy.ours(p["rule_limits"], p["opened_at"].timestamp()):
                continue  # not opened by the strategy: not ours to time out
            age = (now - p["opened_at"]).total_seconds()
            hold = strategy.hold_seconds(p["rule_limits"])
            no_stop = strategy.no_stop_seconds(p["rule_limits"])
            if no_stop and age >= no_stop and p["sl"] is None and not await self._pending_only([p]):
                why = "nostop"
            elif age < strategy.ENTRY_WAIT_S:
                continue
            elif await self._pending_only([p]):
                why = "entry"
            elif hold and age >= hold and strategy.market_open(p["symbol"], now):
                why = "hold"
            else:
                continue
            if not (rule := await self._rule_for(p)):
                continue
            tag = f"{why}_{p['broker_account_id']}_{p['ticket']}_{int(age // (60 if why == 'nostop' else 900))}"
            if await self.c.db.fetchval("select exists(select 1 from trade_intents where idempotency_key = $1)",
                                        f"{tag}:{rule['id']}:close:{p['ticket']}"):
                continue
            sig = self._auto_sig(p, tag)
            await self._emit(self._cancel_intent(sig, rule, p) if why == "entry" else
                             self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"])), tag)
            if why == "nostop" and p["signal_id"] not in told:
                told.add(p["signal_id"])
                await self._limit(sig.model_copy(update={"signal_id": p["signal_id"]}), rule, Skip(
                    "no_stop_closed", f"{p['side'].upper()} {p['symbol']}: no usable stop loss came within {no_stop / 60:g} minutes"), tag)
            self.c.log.info("strategy: " + {"entry": "entry order cancelled, price never came", "hold": "time is up, closing the rest",
                                            "nostop": "no stop loss came, closing"}[why], extra=ctx(rule=rule["id"], ticket=p["ticket"]))

    async def watch_trailing(self, interval: float = 3.0) -> None:
        """Trailing stop (per rule, limits.trail_pips): once price is that many pips in profit, the
        SL follows it at that distance, only ever towards profit, in steps of a fifth of the distance."""
        while not self.c.stop.is_set():
            try:
                rows = await self.c.db.fetch(
                    "select p.*, (r.limits->>'trail_pips')::float8 as trail from positions p "
                    "join copy_rules r on r.user_id = p.user_id and r.channel_id = p.channel_id "
                    "and r.broker_account_id = p.broker_account_id and r.enabled "
                    "where p.status = 'open' and coalesce((r.limits->>'trail_pips')::float8, 0) > 0")
                for p in map(dict, rows):
                    quote = await self._quote(p["broker_account_id"], p["symbol"])
                    if not quote:
                        continue
                    pip = self._pip_for(p["symbol"])
                    dist, sign = p["trail"] * pip, (1 if p["side"] == "buy" else -1)
                    if (quote - float(p["open_price"])) * sign < dist:
                        continue  # not far enough in profit yet
                    new = round(quote - sign * dist, 6)
                    last = await self.c.redis.get(f"{self.p}:trail:{p['broker_account_id']}:{p['ticket']}")
                    known = [float(x) for x in (p["sl"], last) if x is not None]
                    ref = (max(known) if sign > 0 else min(known)) if known else None  # the tightest stop so far
                    if ref is not None and (new - ref) * sign < dist / 5:
                        continue
                    rule = await self._rule_for(p)
                    if not rule:
                        continue
                    sig = self._auto_sig(p, f"trail_{p['broker_account_id']}_{p['ticket']}_{new:g}")
                    await self.c.redis.set(f"{self.p}:trail:{p['broker_account_id']}:{p['ticket']}", str(new), ex=3600)
                    await self._emit(self._ticket_intent(sig, rule, p, "modify", sl=new, tp=None), f"trail_{p['ticket']}")
            except Exception:
                self.c.log.exception("trailing failed")
            try:
                await asyncio.wait_for(self.c.stop.wait(), interval)
            except asyncio.TimeoutError:
                pass

    def _cancel_intent(self, sig, rule, p: dict) -> TradeIntent:
        """Take back an order that never filled (order_type tells everyone it was not a trade)."""
        return self._ticket_intent(sig, rule, p, "close", volume=float(p["volume"]), order_type="limit")

    def _ticket_intent(self, sig, rule, p: dict, action: str, **kw) -> TradeIntent:
        return TradeIntent(**self._base(
            sig, rule, idempotency_key=f"{sig.signal_id}:{rule['id']}:{action}:{p['ticket']}", action=action,
            symbol=p["symbol"], side=p["side"], ticket=p["ticket"], tp_index=p["tp_index"], **kw))


async def main(c: Context) -> None:
    engine = RiskEngine(c)
    await asyncio.gather(
        c.bus.subscribe([Topic.SIGNAL_PARSED, Topic.USER_COMMAND, Topic.TRADE_CLOSED], engine.dispatch, consumer=c.consumer),
        engine.watch_now(),
        engine.watch_trailing(),
        engine.watch_strategy(),
    )


def x_sl_better(new_sl: float, positions: list[dict], ticket: str, sign: int) -> bool:
    """Only move a stop towards profit (never loosen a stop the channel or trailing already tightened)."""
    for p in positions:
        if p["ticket"] == ticket:
            return p["sl"] is None or (new_sl - float(p["sl"])) * sign > 0
    return True
