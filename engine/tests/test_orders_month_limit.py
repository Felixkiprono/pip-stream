"""The plan's executed-orders-per-month limit: new opens stop at the cap, nothing else does."""
from __future__ import annotations

from types import SimpleNamespace

import pytest

from pipstream.services.risk_engine.service import RiskEngine, Skip


class FakeDB:
    def __init__(self, used: int):
        self.used, self.calls = used, 0

    async def fetchval(self, sql, *args):
        self.calls += 1
        assert "action = 'open'" in sql and "status = 'executed'" in sql and "date_trunc('month'" in sql
        return self.used


def engine(used: int) -> RiskEngine:
    e = object.__new__(RiskEngine)  # no keys or Redis needed for this check
    e.c = SimpleNamespace(db=FakeDB(used))
    return e


async def test_no_limit_never_counts():
    e = engine(10_000)
    await e._check_monthly_orders({"user_id": "u1", "max_orders_month": None})
    assert e.c.db.calls == 0


async def test_below_the_cap_copies():
    await engine(1999)._check_monthly_orders({"user_id": "u1", "max_orders_month": 2000})


async def test_at_the_cap_skips_with_a_reason():
    with pytest.raises(Skip) as s:
        await engine(2000)._check_monthly_orders({"user_id": "u1", "max_orders_month": 2000})
    assert s.value.limit == "orders_month_limit" and s.value.detail == "2000 of 2000 orders this month"
