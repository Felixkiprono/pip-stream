"""Postgres/Redis are found even when a dev .env value (127.0.0.1:55432) was copied to production."""
import socket

import pytest

from pipstream.common import endpoints as ep


def fake_reach(open_hosts):
    return lambda host, port, timeout=2.0: None if (host, port) in open_hosts else "connection refused (nothing listens there)"


PROD = {"PS_ENV": "production"}


def test_local_ps_database_url_is_skipped_in_production(monkeypatch):
    monkeypatch.setattr(ep, "reachable", fake_reach({("pgsql", 5432), ("redis", 6379)}))
    env = {**PROD, "PS_DATABASE_URL": "postgresql://postgres@127.0.0.1:55432/pipstream_dev",
           "DATABASE_URL": "postgresql://app:pw@pgsql:5432/pips", "REDIS_URL": "redis://:rpw@redis:6379/0"}
    out, db, rd = ep.normalize(env)
    assert out["PS_DATABASE_URL"] == "postgresql://app:pw@pgsql:5432/pips"
    assert db.source == "DATABASE_URL" and db.error is None
    assert any("ignored PS_DATABASE_URL" in n for n in db.notes)
    assert out["PS_REDIS_HOST"] == "redis" and rd.error is None


def test_local_redis_settings_are_replaced(monkeypatch):
    monkeypatch.setattr(ep, "reachable", fake_reach({("pgsql", 5432), ("redis", 6379)}))
    env = {**PROD, "DATABASE_URL": "postgresql://app:pw@pgsql/pips", "PS_REDIS_HOST": "127.0.0.1", "PS_REDIS_PORT": "56379",
           "PS_REDIS_URL": "redis://127.0.0.1:56379/0", "REDIS_URL": "redis://:rpw@localhost:6379/0"}
    out, db, rd = ep.normalize(env)
    assert (out["PS_REDIS_HOST"], out["PS_REDIS_PORT"]) == ("redis", "6379")
    assert "PS_REDIS_URL" not in out
    assert out["REDIS_URL"] == "redis://:rpw@redis:6379/0"   # password kept, host fixed
    assert rd.source == "default service name"


def test_first_reachable_wins_and_errors_say_why(monkeypatch):
    monkeypatch.setattr(ep, "reachable", fake_reach({("db2", 5432)}))
    env = {**PROD, "PS_DATABASE_URL": "postgresql://a@db1:5432/x", "DATABASE_URL": "postgresql://b@db2:5432/x"}
    db = ep.database(env)
    assert db.host == "db2" and db.error is None
    monkeypatch.setattr(ep, "reachable", fake_reach(set()))
    db = ep.database(env)
    assert db.host == "db1" and "refused" in db.error


def test_only_local_in_production_explains(monkeypatch):
    monkeypatch.setattr(ep, "reachable", fake_reach(set()))
    db = ep.database({**PROD, "PS_DATABASE_URL": "postgresql://postgres@127.0.0.1:55432/dev"})
    assert db.host == "127.0.0.1" and db.error and any("Share the site's connection settings" in n for n in db.notes)


def test_local_that_answers_is_used_when_no_real_host_does(monkeypatch):
    """Host networking: 127.0.0.1 really is the database; the default "redis" name doesn't exist."""
    monkeypatch.setattr(ep, "reachable", fake_reach({("127.0.0.1", 56379)}))
    rd = ep.redis_host({**PROD, "PS_REDIS_HOST": "127.0.0.1", "PS_REDIS_PORT": "56379"})
    assert rd.host == "127.0.0.1" and rd.error is None


def test_local_dev_keeps_localhost(monkeypatch):
    monkeypatch.setattr(ep, "in_production", lambda env: False)
    monkeypatch.setattr(ep, "reachable", fake_reach({("127.0.0.1", 55432)}))
    out, db, _ = ep.normalize({"PS_DATABASE_URL": "postgresql://postgres@127.0.0.1:55432/dev"})
    assert db.error is None and out["PS_DATABASE_URL"].endswith(":55432/dev")


def test_reachable_reports_reasons():
    assert "no host named" in ep.reachable("no-such-host.invalid", 5432, 1)
    s = socket.socket()
    s.bind(("127.0.0.1", 0))
    port = s.getsockname()[1]
    s.close()
    assert "refused" in ep.reachable("127.0.0.1", port, 1)
