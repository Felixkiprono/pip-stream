"""Position Tracker: owns the `positions` table, i.e. the link Telegram message -> tickets.

- trade.executed(open)   -> insert position (one per TP leg)
- trade.executed(modify) -> update SL/TP
- trade.executed(close)  -> reduce volume / mark closed, emit trade.closed
- account.snapshot       -> reconcile: positions the broker no longer reports were closed
                            at the broker (SL/TP hit, manual) -> mark closed, emit trade.closed
MT4 gives what is left of a partly closed trade a new ticket: the row follows it.
"""
from __future__ import annotations

import json
import time

from ...common.events import AccountSnapshot, Event, TradeClosed, TradeResult, Topic
from ...common.ids import new_id
from ...common.log import ctx
from ...common.service import Context


class PositionTracker:
    def __init__(self, c: Context):
        self.c = c

    async def handle(self, ev: Event) -> None:
        if ev.topic == Topic.ACCOUNT_SNAPSHOT:
            return await self.reconcile(ev.parse(), ev.trace_id)
        tr: TradeResult = ev.parse()
        if tr.status != "executed" or not tr.ticket:
            return
        db = self.c.db
        if tr.new_ticket and tr.new_ticket != tr.ticket and tr.action != "open":
            await self._follow(tr.broker_account_id, tr.ticket, tr.new_ticket)
            tr.ticket = tr.new_ticket
        if tr.action == "open":
            await db.execute(
                "insert into positions (id, user_id, broker_account_id, channel_id, source_message_id, signal_id, "
                "tp_index, ticket, symbol, side, volume, open_price, sl, tp) "
                "values ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14) on conflict (broker_account_id, ticket) do nothing",
                new_id("pos"), tr.user_id, tr.broker_account_id, tr.channel_id, tr.source_message_id, tr.signal_id,
                tr.tp_index, tr.ticket, tr.symbol, tr.side, tr.volume, tr.price, tr.sl, tr.tp)
        elif tr.action == "modify":
            await db.execute("update positions set sl = coalesce($3, sl), tp = coalesce($4, tp) "
                             "where broker_account_id = $1 and ticket = $2", tr.broker_account_id, tr.ticket, tr.sl, tr.tp)
        elif tr.action == "close" and tr.order_type != "market" and not tr.price:
            # an order taken back before it filled was never a trade: it leaves no row in the history
            await db.execute("delete from positions where broker_account_id = $1 and ticket = $2 and status = 'open'",
                             tr.broker_account_id, tr.ticket)
        elif tr.action == "close":
            if tr.profit is None:
                tr.profit = await self._last_profit(tr)
            row = await db.fetchrow(
                "update positions set volume = greatest(volume - $3, 0), "
                "status = case when volume - $3 <= 0.0000001 then 'closed' else status end, "
                "closed_at = case when volume - $3 <= 0.0000001 then now() else closed_at end, "
                "close_price = $4, profit = coalesce(profit, 0) + coalesce($5::float8, 0) "
                "where broker_account_id = $1 and ticket = $2 and status = 'open' returning status, user_id, symbol",
                tr.broker_account_id, tr.ticket, tr.closed_volume or tr.volume or 0, tr.price, tr.profit)
            if row and row["status"] == "closed":
                await self.c.bus.publish(Topic.TRADE_CLOSED, TradeClosed(
                    user_id=row["user_id"], broker_account_id=tr.broker_account_id, ticket=tr.ticket,
                    symbol=row["symbol"], close_price=tr.price, profit=tr.profit, reason="intent"), trace_id=ev.trace_id)
        self.c.log.info("position updated", extra=ctx(trace_id=ev.trace_id, action=tr.action, ticket=tr.ticket))

    async def _follow(self, account_id: str, old: str, new: str, profit: float | None = None) -> None:
        await self.c.db.execute(
            "update positions set ticket = $3, profit = case when $4::float8 is null then profit "
            "else coalesce(profit, 0) + $4 end where broker_account_id = $1 and ticket = $2 and status = 'open'",
            account_id, old, new, profit)

    def _key(self, account_id: str) -> str:
        return f"{self.c.settings.stream_prefix}:acct:{account_id}:waiting"

    @staticmethod
    def _profits(seen: dict) -> dict[str, float]:
        """What each open trade stood at in the last snapshot, while that is recent: an EA before 1.17
        doesn't say what a trade made, and this is close to it."""
        return seen.get("profits", {}) if time.time() - seen.get("at", 0) < 60 else {}

    async def _last_profit(self, tr: TradeResult) -> float | None:
        at = self._profits(json.loads(await self.c.redis.get(self._key(tr.broker_account_id)) or "{}")).get(tr.ticket)
        have = await self.c.db.fetchval("select volume from positions where broker_account_id=$1 and ticket=$2 and status='open'",
                                        tr.broker_account_id, tr.ticket)
        if at is None or not have:
            return None
        return round(at * min((tr.closed_volume or tr.volume or float(have)) / float(have), 1), 2)

    async def _waiting(self, snap: AccountSnapshot) -> tuple[set[str], dict[str, float]]:
        """Remember which orders still wait for their price (the risk engine reads this) and return
        the ones that waited at the last snapshot, so a fill can be told from an order, plus what
        each trade stood at then."""
        key = self._key(snap.broker_account_id)
        old = json.loads(await self.c.redis.get(key) or "{}")
        now = sorted(p.ticket for p in snap.positions if p.pending)
        await self.c.redis.set(key, json.dumps({"at": time.time(), "tickets": now, "profits": {
            p.ticket: p.profit for p in snap.positions if p.profit is not None and not p.pending}}), ex=86400)
        return set(old.get("tickets", [])), self._profits(old)

    async def reconcile(self, snap: AccountSnapshot, trace_id: str) -> None:
        live = {p.ticket: p for p in snap.positions}
        waited, stood = await self._waiting(snap)
        deals = {d.ticket: d for d in snap.closed}
        for p in snap.positions:
            if p.from_ticket:  # partly closed by hand in MT4 (our own closes were followed already)
                part = deals.get(p.from_ticket)
                await self._follow(snap.broker_account_id, p.from_ticket, p.ticket, part.profit if part else None)
        # deals the broker reports (SL/TP hit) are definitive: close them now, however young
        for d in snap.closed:
            row = await self.c.db.fetchrow(
                "update positions set status='closed', closed_at=now(), close_price=$3, "
                "profit=case when $5 then $4::float8 else coalesce(profit, 0) + $4::float8 end "
                "where broker_account_id=$1 and ticket=$2 and status='open' returning user_id, symbol",
                snap.broker_account_id, d.ticket, d.price, d.profit, d.total)
            if row is None:  # we closed it ourselves: the broker's figure is the exact one
                await self.c.db.execute(
                    "update positions set close_price=coalesce(close_price, $3), profit=$4 where broker_account_id=$1 "
                    "and ticket=$2 and status='closed' and (profit is null or $5) and profit is distinct from $4",
                    snap.broker_account_id, d.ticket, d.price, d.profit, d.total)
            if row:
                await self.c.bus.publish(Topic.TRADE_CLOSED, TradeClosed(
                    user_id=row["user_id"], broker_account_id=snap.broker_account_id, ticket=d.ticket,
                    symbol=row["symbol"], close_price=d.price, profit=d.profit, reason=d.reason), trace_id=trace_id)
        rows = await self.c.db.fetch("select ticket, symbol, user_id from positions where broker_account_id=$1 "
                                     "and status='open' and opened_at < now() - interval '10 seconds'",
                                     snap.broker_account_id)
        for r in rows:
            if r["ticket"] in live:
                p = live[r["ticket"]]
                # the broker's own fill price: an order can fill better than its price, and "SL to entry" needs it
                await self.c.db.execute("update positions set sl=$3, tp=$4, volume=$5, "
                                        "open_price=coalesce(nullif($6::float8, 0), open_price), "
                                        "opened_at=case when $7 then now() else opened_at end "
                                        "where broker_account_id=$1 and ticket=$2 and ($7 or (sl, tp, volume, open_price) is distinct "
                                        "from ($3, $4, $5, coalesce(nullif($6::float8, 0), open_price)))",
                                        snap.broker_account_id, r["ticket"],
                                        p.sl, p.tp, p.volume, p.open_price, r["ticket"] in waited and not p.pending)
                continue
            made = stood.get(r["ticket"])
            await self.c.db.execute("update positions set status='closed', closed_at=now(), "
                                    "profit=case when $3::float8 is null then profit else coalesce(profit, 0) + $3 end "
                                    "where broker_account_id=$1 and ticket=$2", snap.broker_account_id, r["ticket"], made)
            await self.c.bus.publish(Topic.TRADE_CLOSED, TradeClosed(
                user_id=r["user_id"], broker_account_id=snap.broker_account_id, ticket=r["ticket"],
                symbol=r["symbol"], profit=made, reason="broker"), trace_id=trace_id)
            self.c.log.info("position closed at broker", extra=ctx(ticket=r["ticket"], account=snap.broker_account_id))


async def main(c: Context) -> None:
    t = PositionTracker(c)
    await c.bus.subscribe([Topic.TRADE_EXECUTED, Topic.ACCOUNT_SNAPSHOT], t.handle, consumer=c.consumer,
                          concurrency=1)  # ordered per stream: open before modify
