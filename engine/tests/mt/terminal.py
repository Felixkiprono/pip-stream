"""Runs the real EA source (resources/ea/PipStream.mq4, .mq5) without MetaTrader: MQL is close enough to
C++ that a few rewrites plus a small runtime with a simulated broker (common.hpp) compile it. What runs is
the EA's own code: its check-ins, order handling, retries and reports."""
from __future__ import annotations

import asyncio
import json
import re
import subprocess
import tempfile
from functools import cache
from pathlib import Path

HERE = Path(__file__).resolve().parent
EA = HERE.parents[2] / "resources/ea"
TOKEN = re.compile(r'"(?:\\.|[^"\\])*"|\'(?:\\.|[^\'\\])*\'|//[^\n]*|/\*.*?\*/', re.S)


def to_cpp(src: str, runtime: str, poll_ms: int) -> str:
    def token(m: re.Match) -> str:
        t = m[0]
        return f"S({t})" if t[0] == '"' else t if t[0] == "'" else " "
    src = re.sub(r"^#(property|include).*$", "", src, flags=re.M)
    src = TOKEN.sub(token, src)
    src = re.sub(r"^input ", "", src, flags=re.M)
    src = re.sub(r"^(\s*)(string|char|ulong)\s+(\w+)\[\];", r"\1Arr<\2> \3;", src, flags=re.M)
    # MQL lets a function be used before it is written
    protos = [f"{m[1]};" for m in re.finditer(r"^((?:void|bool|int|string|double|\w+)\s+\w+\([^;{}=]*\))\s*\{", src, re.M)]
    first = re.search(r"^int OnInit\(", src, re.M).start()
    return f'#include "{runtime}"\n{src[:first]}\n' + "\n".join(protos) + f"\n{src[first:]}\nint main() {{ return run_terminal({poll_ms}); }}\n"


@cache
def build(platform: str, poll_ms: int = 1000) -> Path:
    d = Path(tempfile.mkdtemp(prefix="ps-ea-"))
    (d / "ea.cpp").write_text(to_cpp((EA / f"PipStream.mq{platform[-1]}").read_text(), f"mql{platform[-1]}.hpp", poll_ms))
    r = subprocess.run(["g++", "-std=c++17", "-O1", "-w", "-fpermissive", f"-I{HERE}", str(d / "ea.cpp"), "-o", str(d / "ea")],
                       capture_output=True, text=True)
    assert r.returncode == 0, r.stderr[:4000]
    return d / "ea"


class Terminal:
    """One customer's MetaTrader with the EA on a chart."""

    def __init__(self, exe: Path, url: str, key: str):
        self.exe, self.dir, self.lock = exe, Path(tempfile.mkdtemp(prefix="ps-mt-")), asyncio.Lock()
        (self.dir / "PipStream.url").write_text(url)
        (self.dir / "PipStream.key").write_text(key)

    async def start(self) -> "Terminal":
        self.p = await asyncio.create_subprocess_exec(str(self.exe), cwd=self.dir, stdin=-1, stdout=-1)
        return self

    async def do(self, line: str = "show") -> dict:
        async with self.lock:
            self.p.stdin.write(f"{line}\n".encode())
            return json.loads(await self.p.stdout.readline())

    async def orders(self, live: bool = True) -> list[dict]:
        return [o for o in (await self.do())["orders"] if o["live"] or not live]

    async def quote(self, symbol: str, bid: float, spread: float = 0.3) -> None:
        await self.do(f"quote {symbol} {bid} {round(bid + spread, 5)}")

    async def stop(self) -> None:
        if self.p.returncode is None:
            self.p.kill()
            await self.p.wait()
