"""Container healthcheck: exit 0 if this service wrote a heartbeat in the last 30 s."""
from __future__ import annotations

import sys
import time

import redis

from .settings import Settings


def main(service: str) -> int:
    import os
    from ..apps.engine import child_env
    from .endpoints import normalize
    s = Settings.from_env()
    env, _, _ = normalize(dict(os.environ))  # same Redis the supervisor picked, not a stray local value
    url = child_env(service, env)["PS_REDIS_URL"]
    try:
        r = redis.Redis.from_url(url, decode_responses=True, socket_timeout=3)
        v = r.get(f"{s.stream_prefix}:health:{service}")
    except Exception as e:
        print(f"{service}: Redis not reachable: {type(e).__name__}", file=sys.stderr)
        return 1
    ok = bool(v and time.time() - float(v) < 30)
    if not ok:
        print(f"{service}: no heartbeat in the last 30 s", file=sys.stderr)
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1]))
