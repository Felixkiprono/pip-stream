"""Which engine code is running: a short hash of the package's .py files.

The web app hashes engine/src/pipstream the same way (App\\Pipstream\\EngineHealth), so Admin
can tell when the engine container still runs older code than the website (a deploy that
rebuilt the site but not the engine)."""
from __future__ import annotations

import hashlib
from functools import lru_cache
from pathlib import Path


@lru_cache
def code_version() -> str:
    root = Path(__file__).resolve().parents[1]
    files = sorted(p.relative_to(root).as_posix() for p in root.rglob("*.py") if "__pycache__" not in p.parts)
    h = hashlib.sha256()
    for rel in files:
        h.update(rel.encode() + b"\0" + (root / rel).read_bytes() + b"\0")
    return h.hexdigest()[:12]
