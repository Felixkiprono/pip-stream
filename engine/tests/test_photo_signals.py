"""Signals sent as photos: the picture's text is read with tesseract (on the engine, no AI model) and
goes through the same parser. A photo signal must carry its stop loss, and is marked from_photo."""
from __future__ import annotations

import asyncio
import io
import shutil

import pytest

from pipstream.common.events import SignalSource, TgMessage
from pipstream.services.ingestor import ocr
from pipstream.services.parser.engine import ParserProfile, SignalParser, SymbolCatalog
from pipstream.services.parser.service import ParserService

from .conftest import wait_for
from .test_split_signals_e2e import CH, CHAT, stack  # noqa: F401  (stack is the fixture)

needs_ocr = pytest.mark.skipif(shutil.which("tesseract") is None, reason="tesseract not installed")


def card(lines: list[str], dark: bool = False) -> bytes:
    from PIL import Image, ImageDraw, ImageFont
    try:
        font = ImageFont.truetype("DejaVuSans-Bold.ttf", 26)
    except OSError:
        try:
            font = ImageFont.truetype("/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf", 26)
        except OSError:
            font = ImageFont.load_default(size=26)
    im = Image.new("RGB", (520, 50 + 42 * len(lines)), (23, 33, 43) if dark else "white")
    d = ImageDraw.Draw(im)
    for i, ln in enumerate(lines):
        d.text((24, 24 + 42 * i), ln, fill=(235, 235, 235) if dark else "black", font=font)
    out = io.BytesIO()
    im.save(out, format="PNG")
    return out.getvalue()


def svc() -> ParserService:
    s = ParserService.__new__(ParserService)
    s.parser = SignalParser(SymbolCatalog.load())
    return s


def msg(text: str, ocr_text: str) -> TgMessage:
    return TgMessage(telegram_account_id="t", channel_id="ch", tg_chat_id=1, message_id=5, text=text,
                     has_media=True, ocr_text=ocr_text)


@needs_ocr
@pytest.mark.parametrize("dark", [False, True])
def test_ocr_reads_a_signal_card(dark):
    pytest.importorskip("PIL")
    text = asyncio.run(ocr.read_text(card(["XAUUSD SELL NOW", "Entry: 2663.50", "SL: 2670.00",
                                           "TP1: 2658.00", "TP2: 2652.00"], dark)))
    s = svc().parse_post(msg("", text), SignalSource(message_id=5), ParserProfile()).signal
    assert s and (s.symbol, s.side, s.sl, s.tps) == ("XAUUSD", "sell", 2670.0, [2658.0, 2652.0])
    assert s.from_photo and s.entry.price == 2663.5


def test_caption_and_photo_together():
    # the caption names the market, the picture has the levels
    s = svc().parse_post(msg("GOLD 🔥", "BUY NOW 2650\nSL 2643\nTP 2660"), SignalSource(message_id=5),
                         ParserProfile()).signal
    assert s and (s.symbol, s.side, s.sl, s.tps, s.from_photo) == ("XAUUSD", "buy", 2643.0, [2660.0], True)


def test_a_typed_caption_wins_over_the_photo():
    s = svc().parse_post(msg("EURUSD BUY 1.0420 SL 1.0390 TP 1.0450", "chart junk 1.0 2.0"),
                         SignalSource(message_id=5), ParserProfile()).signal
    assert s and not s.from_photo and s.tps == [1.045]


@pytest.mark.parametrize("ocr_text,reason", [
    ("GOLD BUY NOW 2650\nTP 2660", "missing_sl:from_photo"),         # never open a photo signal without its SL
    ("Weekly results\n+420 pips\nWin rate 78%", "info_update:from_photo"),
])
def test_photo_rejections(ocr_text, reason):
    r = svc().parse_post(msg("", ocr_text), SignalSource(message_id=5), ParserProfile())
    assert r.signal is None and r.rejected.reason == reason


def test_ocr_without_tesseract_is_empty(monkeypatch):
    monkeypatch.setattr(ocr.shutil, "which", lambda _: None)
    assert asyncio.run(ocr.read_text(b"\x89PNG...")) == ""


async def test_photo_signal_opens_trades(stack):  # noqa: F811
    from pipstream.common.events import Event, Topic
    db, r = stack["db"], stack["redis"]
    await r.set("ps:quote:XAUUSD", "2663.2")
    m = TgMessage(telegram_account_id="tga_spare", channel_id=CH, tg_chat_id=CHAT, message_id=7001, text="",
                  has_media=True, ocr_text="XAUUSD SELL NOW\nEntry: 2663.50\nSL: 2670.00\nTP1: 2658.00\nTP2: 2652.00\nTP3: 2640.00")
    ev = Event(topic=Topic.TG_MESSAGE_NEW, trace_id="tr_7001", producer="intake", payload=m.model_dump(mode="json"))
    await r.xadd(f"ps:stream:{Topic.TG_MESSAGE_NEW}", {"e": ev.model_dump_json()})
    await wait_for(lambda: db.fetchval("select count(*) = 3 from positions where source_message_id=7001"), timeout=15)
    rows = await db.fetch("select sl, tp from positions where source_message_id=7001 order by tp_index")
    assert {float(x["sl"]) for x in rows} == {2670.0} and [float(x["tp"]) for x in rows] == [2658.0, 2652.0, 2640.0]
    payload = await db.fetchval("select payload from signals where message_id=7001")
    assert payload["from_photo"] is True


@needs_ocr
async def test_intake_reads_the_photo_of_a_tracked_post():
    pytest.importorskip("PIL")
    import logging
    from datetime import datetime, timezone
    from types import SimpleNamespace

    from pipstream.common.settings import Settings
    from pipstream.services.ingestor.service import IngestorService
    from pipstream.services.ingestor.sources.base import RawPost
    svc_ = IngestorService.__new__(IngestorService)
    svc_.c = SimpleNamespace(settings=Settings(), log=logging.getLogger("t"))
    calls = []

    async def fetch():
        calls.append(1)
        return card(["EURUSD BUY LIMIT 1.0420", "Stop Loss 1.0390", "Take Profit 1: 1.0450"], dark=True)
    post = RawPost(tg_chat_id=1, message_id=2, text="", reply_to_id=None, is_edit=False, has_media=True,
                   posted_at=datetime.now(timezone.utc), photo_key="p1", fetch_photo=fetch)
    text = await svc_._read_photo(post, "ch")
    assert calls == [1] and "1.0390" in text and "EURUSD" in text
    svc_.c.settings = Settings(ingestor_ocr=False)
    assert await svc_._read_photo(post, "ch") == ""
