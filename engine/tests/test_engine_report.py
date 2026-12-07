"""The supervisor reports to Redis so the admin "Test engine" button can show a crash's log tail."""
import asyncio
import json
import os
import sys

import pytest
import redis as redis_sync

from pipstream.apps.engine import Supervisor, redact

URL = os.environ.get("PS_TEST_REDIS_URL", "redis://127.0.0.1:56379/0")


def test_redact_hides_url_passwords():
    assert redact("connect redis://risk:s3cret@redis:6379/0 failed") == "connect redis://***@redis:6379/0 failed"
    assert len(redact("x" * 2000)) == 500


async def test_crashing_worker_tail_reaches_redis(monkeypatch):
    try:
        r = redis_sync.Redis.from_url(URL, decode_responses=True)
        r.ping()
    except Exception:
        pytest.skip("needs redis (source scripts/test-infra.sh)")
    prefix = "pstest"
    for k in r.keys(f"{prefix}:health:engine*"):
        r.delete(k)
    env = {"PATH": os.environ.get("PATH", ""), "PS_REDIS_ADMIN_URL": URL, "PS_STREAM_PREFIX": prefix,
           "PS_REDIS_URL": URL, "PS_DB_CONNECT_ATTEMPTS": "1", "PS_DATABASE_URL": "postgresql://u:topsecret@127.0.0.1:1/nope"}
    sup = Supervisor(("risk",), env)
    monkeypatch.setattr(sup, "ensure_acl", lambda: None)
    monkeypatch.setattr(sys, "executable", sys.executable)
    await sup.spawn("risk")
    watcher = asyncio.create_task(sup.watch("risk"))
    for _ in range(100):
        if r.get(f"{prefix}:health:engine:lasterror"):
            break
        await asyncio.sleep(0.2)
    sup.stopping = True
    watcher.cancel()
    p = sup.procs["risk"]
    if p.returncode is None:
        p.kill()
        await p.wait()
    err = json.loads(r.get(f"{prefix}:health:engine:lasterror"))
    assert err["worker"] == "risk" and err["code"] != 0
    text = "\n".join(err["tail"])
    assert "Error" in text and "topsecret" not in text
    status = json.loads(r.get(f"{prefix}:health:engine:status"))
    assert status["workers"]["risk"]["restarts"] == 1 and status["code"]
    assert r.get(f"{prefix}:health:engine")
