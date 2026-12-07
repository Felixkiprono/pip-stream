"""Postgres access (asyncpg). The schema itself is owned by Laravel."""
from __future__ import annotations

import json
import logging
import os
from pathlib import Path

import asyncpg

log = logging.getLogger("pipstream.db")


async def _init_conn(conn: asyncpg.Connection) -> None:
    await conn.set_type_codec("jsonb", encoder=json.dumps, decoder=json.loads, schema="pg_catalog")
    await conn.set_type_codec("json", encoder=json.dumps, decoder=json.loads, schema="pg_catalog")


async def create_pool(dsn: str, min_size: int = 1, max_size: int = 10, attempts: int | None = None) -> asyncpg.Pool:
    """Retries while Postgres is starting (after a host reboot both start together), then fails
    with the address it tried, never the password."""
    import asyncio
    from urllib.parse import urlsplit
    u = urlsplit(dsn)
    attempts = attempts or int(os.environ.get("PS_DB_CONNECT_ATTEMPTS") or 6)
    delay = 1.0
    for i in range(attempts):
        try:
            return await asyncpg.create_pool(dsn, min_size=min_size, max_size=max_size, init=_init_conn)
        except (OSError, asyncpg.CannotConnectNowError, asyncpg.TooManyConnectionsError) as e:
            if i == attempts - 1:
                raise ConnectionError(f"Postgres at {u.hostname}:{u.port or 5432} not reachable: {e}") from e
            log.warning("Postgres at %s:%s not reachable (%s); retrying in %.0f s", u.hostname, u.port or 5432, e, delay)
            await asyncio.sleep(delay)
            delay = min(delay * 2, 10)
    raise AssertionError("unreachable")


def find_schema_file(explicit: str | None = None) -> Path:
    """The schema is owned by Laravel (database/schema/pipstream.sql at the repo root, run by a
    Laravel migration). Python only applies it for tests and local dev."""
    cands = [explicit, os.environ.get("PS_SCHEMA_FILE")]
    here = Path(__file__).resolve()
    cands += [str(p / "database/schema/pipstream.sql") for p in here.parents]
    for c in cands:
        if c and Path(c).is_file():
            return Path(c)
    raise FileNotFoundError("database/schema/pipstream.sql not found; set PS_SCHEMA_FILE")


async def migrate(pool: asyncpg.Pool, schema_file: str | None = None) -> bool:
    """Apply the shared schema to an empty database (tests/dev). Returns False if present."""
    async with pool.acquire() as conn:
        if await conn.fetchval("select to_regclass('public.channels') is not null"):
            return False
        async with conn.transaction():
            await conn.execute(find_schema_file(schema_file).read_text())
    log.info("applied shared schema")
    return True
