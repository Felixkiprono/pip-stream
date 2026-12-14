"""Score the parser against a corpus of real-world posts (tests/corpus/realworld_signals.yaml).

    python -m pipstream.devtools.corpus tests/corpus/realworld_signals.yaml [--md report.md]

Prints one line per case (expected vs actual) and the accuracy. No broker, no Redis: parser only.
"""
from __future__ import annotations

import argparse
import math
import sys
from pathlib import Path

import yaml

from ..common.events import SignalSource
from ..services.parser.engine import SignalParser, SymbolCatalog

_SIMPLE = ("kind", "symbol", "side", "runner", "lots", "positions", "levels_pending", "move_sl_to_entry", "be_plus",
           "new_sl", "new_tp", "new_tp_index", "close_fraction", "cancel_pending", "profit_only", "all_signals",
           "sl", "sl_pips")


def _eq(a, b) -> bool:
    if isinstance(a, (int, float)) and isinstance(b, (int, float)) and not isinstance(a, bool):
        return math.isclose(float(a), float(b), rel_tol=0, abs_tol=1e-6)
    return a == b


def check(case: dict, parser: SignalParser) -> tuple[bool, list[str], str]:
    """(passed, mismatches, what the parser produced)."""
    src = SignalSource(message_id=100, reply_to_id=99 if case.get("reply") else None)
    res = parser.parse(case["text"], channel_id="corpus", source=src)
    exp = case["expect"]
    if exp.get("rejected"):
        if res.signal:
            return False, ["expected no trade"], _describe(res.signal)
        want = exp.get("reason")
        if want and not res.rejected.reason.startswith(want):
            return False, [f"reason {res.rejected.reason} != {want}"], f"rejected: {res.rejected.reason}"
        return True, [], f"rejected: {res.rejected.reason}"
    if not res.signal:
        return False, [f"rejected: {res.rejected.reason}"], f"rejected: {res.rejected.reason}"
    s = res.signal
    bad: list[str] = []
    for k in _SIMPLE:
        if k in exp and not _eq(getattr(s, k), exp[k]):
            bad.append(f"{k}={getattr(s, k)!r} want {exp[k]!r}")
    if "tps" in exp:
        if len(s.tps) != len(exp["tps"]) or not all(_eq(a, b) for a, b in zip(s.tps, exp["tps"])):
            bad.append(f"tps={s.tps} want {exp['tps']}")
    if "tp_pips" in exp and s.tp_pips != exp["tp_pips"]:
        bad.append(f"tp_pips={s.tp_pips} want {exp['tp_pips']}")
    e = s.entry
    if "entry" in exp and (e is None or e.type != exp["entry"]):
        bad.append(f"entry={e.type if e else None} want {exp['entry']}")
    if "price" in exp and (e is None or e.price is None or not _eq(e.price, exp["price"])):
        bad.append(f"price={e.price if e else None} want {exp['price']}")
    for k, attr in (("from", "from_"), ("to", "to")):
        if k in exp and (e is None or getattr(e, attr) is None or not _eq(getattr(e, attr), exp[k])):
            bad.append(f"{k}={getattr(e, attr) if e else None} want {exp[k]}")
    return not bad, bad, _describe(s)


def _describe(s) -> str:
    if s.kind == "open":
        e = s.entry
        ent = (f"{e.type} {e.price}" if e.type != "range" else f"range {e.from_}-{e.to}") if e else "-"
        out = f"{s.side} {s.symbol} {ent} SL {s.sl if s.sl is not None else s.sl_pips} TP {s.tps or s.tp_pips}"
        if s.runner:
            out += " +runner"
        if s.levels_pending:
            out += " (levels to follow)"
        if s.lots:
            out += f" lots {s.lots}"
        if s.positions:
            out += f" x{s.positions}"
        return out
    bits = [s.kind]
    for k in ("close_fraction", "move_sl_to_entry", "be_plus", "new_sl", "new_tp", "new_tp_index", "cancel_pending",
              "profit_only", "all_signals"):
        v = getattr(s, k)
        if v not in (None, False):
            bits.append(f"{k}={v}")
    return " ".join(bits)


def run(path: str) -> list[dict]:
    parser = SignalParser(SymbolCatalog.load())
    cases = yaml.safe_load(Path(path).read_text())["cases"]
    out = []
    for c in cases:
        ok, bad, got = check(c, parser)
        out.append({"id": c["id"], "src": c.get("src", ""), "ok": ok, "bad": bad, "got": got, "text": c["text"]})
    return out


def main(argv: list[str] | None = None) -> None:
    ap = argparse.ArgumentParser()
    ap.add_argument("path")
    ap.add_argument("--md")
    a = ap.parse_args(argv)
    rows = run(a.path)
    n_ok = sum(r["ok"] for r in rows)
    for r in rows:
        print(f"{'PASS' if r['ok'] else 'FAIL'}  {r['id']:<34} {r['got']}" + ("" if r["ok"] else f"   <- {'; '.join(r['bad'])}"))
    print(f"\n{n_ok}/{len(rows)} correct ({100 * n_ok / max(len(rows), 1):.0f}%)")
    if a.md:
        lines = ["| # | Case | Source | Post | Parser result | OK |", "|---|---|---|---|---|---|"]
        for i, r in enumerate(rows, 1):
            post = r["text"].replace("\n", " ⏎ ").replace("|", "/")
            got = r["got"] + ("" if r["ok"] else " — " + "; ".join(r["bad"]))
            lines.append(f"| {i} | {r['id']} | {r['src']} | {post} | {got.replace('|', '/')} | {'✅' if r['ok'] else '❌'} |")
        Path(a.md).write_text("\n".join(lines) + f"\n\n**{n_ok}/{len(rows)} correct**\n")
    sys.exit(0)


if __name__ == "__main__":
    main()
