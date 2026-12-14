"""Every post in tests/corpus/realworld_signals.yaml (real-world formats from X, Telegram previews,
TradingView ideas and copier docs, redacted) must parse to exactly what a trader would place.
Report: python -m pipstream.devtools.corpus tests/corpus/realworld_signals.yaml"""
from pathlib import Path

import pytest
import yaml

from pipstream.devtools.corpus import check
from pipstream.services.parser.engine import SignalParser, SymbolCatalog

CASES = yaml.safe_load((Path(__file__).parent / "corpus" / "realworld_signals.yaml").read_text())["cases"]
P = SignalParser(SymbolCatalog.load())


@pytest.mark.parametrize("case", CASES, ids=[c["id"] for c in CASES])
def test_realworld_post(case):
    ok, bad, got = check(case, P)
    assert ok, f"{case['text']!r} -> {got}: {'; '.join(bad)}"
