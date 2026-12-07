"""Where the engine finds Postgres and Redis, decided once at start so a stray setting can't
break it.

Hosts like NanoDeploi share the site's own logins with the engine (DATABASE_URL, REDIS_URL or
REDIS_HOST/PORT/PASSWORD). A value copied from a local .env (127.0.0.1:55432, localhost:6379)
points inside the engine's own container, where nothing listens. So, inside a container or with
PS_ENV=production:
  - local addresses are skipped when another setting names a real host, with a note saying so;
  - of the rest, the first one that accepts a connection wins;
  - every choice and every skipped value is written to the log and shown by "Test engine".
"""
from __future__ import annotations

import os
import socket
from dataclasses import dataclass, field
from pathlib import Path
from urllib.parse import quote, urlsplit

LOCAL = {"localhost", "127.0.0.1", "::1", "0.0.0.0", ""}


def is_local(host: str | None) -> bool:
    return (host or "").lower() in LOCAL or (host or "").startswith("127.")


def in_production(env: dict[str, str]) -> bool:
    return env.get("PS_ENV", "").lower() in ("production", "prod") or Path("/.dockerenv").exists() \
        or Path("/run/.containerenv").exists()


def reachable(host: str, port: int, timeout: float = 2.0) -> str | None:
    """None when a TCP connection opens, else why not, in words."""
    try:
        with socket.create_connection((host, port), timeout=timeout):
            return None
    except socket.gaierror:
        return f'no host named "{host}" on this network'
    except ConnectionRefusedError:
        return "connection refused (nothing listens there)"
    except TimeoutError:
        return f"no answer within {timeout:g} s"
    except OSError as e:
        return e.strerror or type(e).__name__


@dataclass
class Choice:
    url: str | None
    source: str | None
    host: str | None = None
    port: int | None = None
    error: str | None = None          # why the chosen one isn't reachable (yet)
    notes: list[str] = field(default_factory=list)

    def where(self) -> str:
        return f"{self.host}:{self.port} (from {self.source})" if self.host else "not set"


def _pick(cands: list[tuple[str, str, str, int]], what: str, env: dict[str, str], probe: bool) -> Choice:
    """cands: (source, url, host, port), most specific first. In production real hosts are tried
    before local addresses; a local one is only used if it is the one that actually answers."""
    notes: list[str] = []
    if not cands:
        return Choice(None, None, error=f"no {what} setting found", notes=notes)
    prod = in_production(env)
    remote = [c for c in cands if not is_local(c[2])]
    local = [c for c in cands if is_local(c[2])]
    order = remote + local if prod else cands
    tried: dict[tuple, str] = {}
    chosen = None
    if probe:
        for c in order:
            err = reachable(c[2], c[3])
            if err is None:
                chosen = c
                break
            tried[c] = err
    error = None
    if chosen is None:
        chosen = order[0]
        error = tried.get(chosen)
    else:
        notes += [f"{c[0]} ({c[2]}:{c[3]}): {e}" for c, e in tried.items()]
    if prod:
        if not is_local(chosen[2]):
            notes += [f"ignored {c[0]} ({c[2]}:{c[3]}): in a container a local address is the container itself. "
                      f"Remove {c[0]} from the engine's environment." for c in local]
        else:
            notes.append(f"{what} is at a local address ({chosen[2]}:{chosen[3]} from {chosen[0]}). That only works with "
                         f"host networking; otherwise turn on \"Share the site's connection settings\".")
    return Choice(chosen[1], chosen[0], chosen[2], chosen[3], error, notes)


def database(env: dict[str, str], probe: bool = True) -> Choice:
    cands: list[tuple[str, str, str, int]] = []
    for key in ("PS_DATABASE_URL", "DATABASE_URL"):
        url = env.get(key, "")
        if "://" in url:
            u = urlsplit(url)
            cands.append((key, url, u.hostname or "", u.port or 5432))
    if env.get("DB_HOST") and env.get("DB_DATABASE"):
        auth = quote(env.get("DB_USERNAME", "postgres"), safe="")
        if env.get("DB_PASSWORD"):
            auth += ":" + quote(env["DB_PASSWORD"], safe="")
        port = int(env.get("DB_PORT") or 5432)
        cands.append(("DB_HOST", f"postgresql://{auth}@{env['DB_HOST']}:{port}/{env['DB_DATABASE']}", env["DB_HOST"], port))
    return _pick(cands, "Postgres", env, probe)


def redis_host(env: dict[str, str], probe: bool = True) -> Choice:
    """The Redis server (host, port) the workers log in to with their own users."""
    cands: list[tuple[str, str, str, int]] = []
    if env.get("PS_REDIS_HOST"):
        cands.append(("PS_REDIS_HOST", "", env["PS_REDIS_HOST"], int(env.get("PS_REDIS_PORT") or 6379)))
    for key in ("PS_REDIS_URL", "REDIS_URL"):
        if "://" in env.get(key, ""):
            u = urlsplit(env[key])
            cands.append((key, env[key], u.hostname or "", u.port or 6379))
    if env.get("REDIS_HOST"):
        cands.append(("REDIS_HOST", "", env["REDIS_HOST"], int(env.get("REDIS_PORT") or 6379)))
    if in_production(env) and not any(c[2] == "redis" for c in cands):
        cands.append(("default service name", "", "redis", 6379))
    return _pick(cands, "Redis", env, probe)


def normalize(env: dict[str, str], probe: bool = True) -> tuple[dict[str, str], Choice, Choice]:
    """A copy of env with PS_DATABASE_URL and the Redis settings pointing where they work."""
    env = dict(env)
    db = database(env, probe)
    if db.url:
        env["PS_DATABASE_URL"] = db.url
    rd = redis_host(env, probe)
    if rd.host and in_production(env):
        env["PS_REDIS_HOST"], env["PS_REDIS_PORT"] = rd.host, str(rd.port)
        # drop logins that point at the container itself so nothing falls back to them
        for key in ("PS_REDIS_URL", "REDIS_URL"):
            if "://" in env.get(key, "") and is_local(urlsplit(env[key]).hostname) and not is_local(rd.host):
                if key == "REDIS_URL" and not env.get("REDIS_HOST"):
                    u = urlsplit(env[key])  # keep its password, move it to the real host
                    auth = u.netloc.rpartition("@")[0]
                    env[key] = u._replace(netloc=f"{auth + '@' if auth else ''}{rd.host}:{rd.port}").geturl()
                else:
                    env.pop(key)
        if is_local(env.get("REDIS_HOST")) and not is_local(rd.host):
            env["REDIS_HOST"], env["REDIS_PORT"] = rd.host, str(rd.port)
    # Per-worker Redis passwords: when the engine creates the users itself (PS_REDIS_APPLY_ACL),
    # a missing one is derived from the host's login instead of stopping the engine.
    from .permissions import admin_url_from_env, derived_password
    admin = admin_url_from_env(env)
    if admin:
        for svc in ("intake", "risk", "executor"):
            key = f"PS_REDIS_PASSWORD_{svc.upper()}"
            if not env.get(key):
                env[key] = derived_password(admin, svc)
    return env, db, rd


def from_os() -> tuple[dict[str, str], Choice, Choice]:
    return normalize(dict(os.environ))
