"""Signals posted as pictures (photo OCR).

Unit: the OCR clean-up, and the photo rules in parser/photo.py (no Tesseract needed).
OCR: generated signal cards, a chart with labels, a chart with no text, a blurry JPEG
(needs the tesseract binary; skipped without it).
End to end: a photo post through intake (replay source) -> OCR -> parser -> risk -> a paper
trade; a blurry photo lands in the review queue and opens nothing."""
from __future__ import annotations

import asyncio
import io
import json
import os
import shutil
from pathlib import Path

import pytest

from pipstream.common.events import SignalSource
from pipstream.services.ingestor.ocr import clean_text
from pipstream.services.parser.engine import ParserProfile, SignalParser, SymbolCatalog
from pipstream.services.parser.photo import parse_post

needs_tesseract = pytest.mark.skipif(shutil.which("tesseract") is None, reason="tesseract not installed")
SRC = SignalSource(message_id=1)
P = SignalParser(SymbolCatalog.load(None))
CARD = ["XAUUSD SELL NOW", "Entry: 2648.50 - 2651.00", "SL: 2656.00", "TP1: 2640.00", "TP2: 2632.50", "TP3: 2620.00"]


def parse(caption: str, ocr: str | None, conf: float | None = 0.9, **profile):
    return parse_post(P, caption, ocr_text=ocr, ocr_confidence=conf, channel_id="ch", source=SRC,
                      profile=ParserProfile(**profile))


# ------------------------------------------------------------------ clean-up

@pytest.mark.parametrize("raw,want", [
    ("SL: 23O0.5O", "SL: 2300.50"),
    ("TP 1.O85l", "TP 1.0851"),
    ("Entry 2350,50", "Entry 2350.50"),
    ("TP1: 2640. 00", "TP1: 2640.00"),
    ("XAUUSD SELL NOW", "XAUUSD SELL NOW"),  # words are left alone
    ("US30 BUY", "US30 BUY"),
    ("TP 2360,2375", "TP 2360,2375"),  # a list, not a decimal comma
    ("XAUUSD BUY\n|\n—\n\nSL 2340", "XAUUSD BUY\nSL 2340"),  # junk lines (chart marks) dropped
])
def test_clean_text_fixes_digits_only(raw, want):
    assert clean_text(raw) == want


# ------------------------------------------------------------------ photo rules

def test_full_signal_in_a_picture_is_taken_and_marked():
    res = parse("", "\n".join(CARD), 0.92)
    s = res.signal
    assert s and s.kind == "open" and s.symbol == "XAUUSD" and s.side == "sell"
    assert s.sl == 2656.0 and s.tps == [2640.0, 2632.5, 2620.0]
    assert s.from_photo and s.ocr_confidence == 0.92 and "from_photo" in res.issues


def test_caption_that_is_a_signal_wins_over_the_picture():
    res = parse("XAUUSD BUY 2350 SL 2340 TP 2360", "SELL 2349.50\nSL 2356\nTP 2331", 0.95)
    assert res.signal.side == "buy" and res.signal.sl == 2340 and not res.signal.from_photo


def test_caption_head_plus_levels_in_the_picture():
    res = parse("Gold sell now 👇", "Entry 2650\nSL 2656\nTP 2640", 0.9)
    assert res.signal and res.signal.side == "sell" and res.signal.sl == 2656 and res.signal.from_photo


def test_unclear_picture_is_held_for_review():
    res = parse("", "\n".join(CARD), 0.6)
    assert res.signal is None
    r = res.rejected
    assert r.reason == "photo_low_confidence" and r.from_photo and r.ocr_confidence == 0.6
    assert "XAUUSD SELL NOW" in r.raw_text  # the admin sees what was read


def test_channel_can_set_its_own_photo_threshold():
    assert parse("", "\n".join(CARD), 0.7, photo_min_confidence=0.65).signal is not None
    assert parse("", "\n".join(CARD), 0.8, photo_min_confidence=0.9).signal is None


def test_picture_must_carry_sl_and_tp():
    assert "missing_sl" in parse("", "XAUUSD SELL 2650\nTP 2640", 0.95).rejected.reason
    assert parse("", "XAUUSD SELL 2650\nSL 2656", 0.95, min_confidence=0.5).rejected.reason == "photo_missing_tp"


def test_management_words_in_a_picture_are_not_acted_on():
    # a P/L screenshot or chart label that says "close" must not close customers' trades
    assert parse("", "Close half now, move SL to BE", 0.95, followups_without_reply=True).rejected.reason == "photo_followup"
    assert parse("", "XAUUSD BUY NOW", 0.95).rejected.reason == "photo_levels_to_follow"


def test_picture_with_no_signal():
    assert parse("", "hi ny aN MON hy", 0.3).rejected.reason == "photo:noise_prefilter"
    assert parse("", "Weekly results\n+420 pips\nWin rate 78%", 0.9).rejected.reason == "photo:info_update"
    assert parse("", "   ", 0.0).rejected.reason == "photo_no_text"


def test_channel_can_turn_photo_reading_off():
    res = parse("", "\n".join(CARD), 0.95, read_photos=False)
    assert res.signal is None and not res.rejected.from_photo


def test_unscored_text_is_held_to_the_other_rules_only():
    # text that reached the parser without a clarity score (older events): full signals still copy
    assert parse("", "\n".join(CARD), None).signal.from_photo
    assert parse("", "XAUUSD SELL 2650\nSL 2656", None, min_confidence=0.5).rejected.reason == "photo_missing_tp"


def test_no_picture_is_parsed_as_before():
    res = parse("XAUUSD BUY 2350 SL 2340 TP 2360", None, None)
    assert res.signal and not res.signal.from_photo and res.signal.ocr_confidence is None


# ------------------------------------------------------------------ OCR on real pictures

def _font(size: int, bold: bool = False):
    from PIL import ImageFont
    for p in (f"/usr/share/fonts/truetype/dejavu/DejaVuSans{'-Bold' if bold else ''}.ttf",
              "/System/Library/Fonts/Supplemental/Arial.ttf"):
        if os.path.exists(p):
            return ImageFont.truetype(p, size)
    return ImageFont.load_default(size=size)


def card(lines, bg=(23, 33, 43), fg=(230, 235, 240), width=560, size=26, fmt="PNG", quality=90,
         shrink: tuple[int, int] | None = None) -> bytes:
    from PIL import Image, ImageDraw
    im = Image.new("RGB", (width, 60 + len(lines) * (size + 16)), bg)
    d = ImageDraw.Draw(im)
    for i, line in enumerate(lines):
        d.text((30, 30 + i * (size + 16)), line, font=_font(size + 4 * (i == 0), i == 0),
               fill=(235, 80, 80) if i == 0 else fg)
    if shrink:
        im = im.resize(shrink)
    out = io.BytesIO()
    im.save(out, format=fmt, quality=quality)
    return out.getvalue()


def chart(with_labels: bool) -> bytes:
    import random

    from PIL import Image, ImageDraw
    rnd = random.Random(1)
    im = Image.new("RGB", (900, 500), (19, 23, 34))
    d = ImageDraw.Draw(im)
    x0, y0 = 0, 250
    for x in range(0, 900, 6):
        y = y0 + rnd.randint(-12, 12)
        d.line((x0, y0, x, y), fill=(38, 166, 154), width=2)
        x0, y0 = x, y
    if with_labels:
        f = _font(18)
        d.text((20, 15), "XAUUSD, 1H", font=f, fill=(200, 200, 200))
        d.rectangle((600, 120, 900, 150), fill=(200, 50, 50))
        d.text((610, 124), "SL 2356.00", font=f, fill=(255, 255, 255))
        d.rectangle((600, 300, 900, 330), fill=(40, 140, 80))
        d.text((610, 304), "TP 2331.00", font=f, fill=(255, 255, 255))
        d.text((610, 205), "SELL 2349.50", font=f, fill=(255, 255, 255))
    out = io.BytesIO()
    im.save(out, format="PNG")
    return out.getvalue()


def read_and_parse(data: bytes, caption: str = ""):
    from pipstream.services.ingestor.ocr import read_image
    r = read_image(data)
    return r, parse(caption, r.text, r.confidence)


@needs_tesseract
def test_ocr_dark_mode_signal_card():
    r, res = read_and_parse(card(CARD))
    assert r.confidence >= 0.85, r
    assert res.signal.sl == 2656.0 and res.signal.tps == [2640.0, 2632.5, 2620.0]


@needs_tesseract
def test_ocr_light_card_and_small_phone_screenshot():
    _, res = read_and_parse(card(["GBPJPY BUY LIMIT 191.250", "Stop loss 190.650", "Take profit 191.850 / 192.400"],
                                 bg=(255, 255, 255), fg=(20, 20, 20), width=620))
    assert res.signal.symbol == "GBPJPY" and res.signal.entry.price == 191.25 and res.signal.tps == [191.85, 192.4]
    _, res = read_and_parse(card(["EURUSD BUY 1.0850", "SL 1.0815", "TP 1.0890"], width=260, size=14, fmt="JPEG",
                                 quality=60))
    assert res.signal.sl == 1.0815 and res.signal.tps == [1.089]


@needs_tesseract
def test_ocr_chart_labels_on_coloured_boxes():
    _, res = read_and_parse(chart(True))
    s = res.signal
    assert s and s.side == "sell" and s.sl == 2356.0 and s.tps == [2331.0]


@needs_tesseract
def test_ocr_chart_without_text_is_not_a_signal():
    r, res = read_and_parse(chart(False))
    assert res.signal is None and r.confidence < 0.6


@needs_tesseract
def test_ocr_blurry_picture_is_held_not_traded():
    r, res = read_and_parse(card(CARD, fmt="JPEG", quality=25, shrink=(200, 130)))
    # misreads "SL" and a digit; whatever it reads, it must not trade
    assert res.signal is None and res.rejected.from_photo


# ------------------------------------------------------------------ end to end

ROOT = Path(__file__).resolve().parents[1]
CH, CHAT = "ch_fx_demo", -1001000000002


@needs_tesseract
async def test_photo_post_becomes_a_trade_and_blurry_one_waits_for_review(acl_redis, test_db, keys, tmp_path):
    from redis.asyncio import Redis

    from pipstream.apps import executor as executor_app
    from pipstream.apps import intake as intake_app
    from pipstream.apps import risk as risk_app
    from pipstream.common.db import create_pool, migrate
    from pipstream.common.service import build_context, close_context
    from pipstream.common.settings import Settings
    from pipstream.devtools.seed import seed

    from .conftest import wait_for

    for k in [k for k in os.environ if k.startswith(("PS_MT5_", "PS_DERIV_"))]:
        os.environ.pop(k)
    (tmp_path / "card.png").write_bytes(card(CARD))
    (tmp_path / "blurry.jpg").write_bytes(card(CARD, fmt="JPEG", quality=25, shrink=(200, 130)))
    replay = tmp_path / "posts.jsonl"
    replay.write_text("\n".join(json.dumps(d) for d in [
        {"tg_chat_id": CHAT, "message_id": 501, "text": "", "photo": "card.png", "delay_ms": 1500},
        {"tg_chat_id": CHAT, "message_id": 502, "text": "", "photo": "blurry.jpg", "delay_ms": 300},
    ]))
    pool = await create_pool(test_db)
    await migrate(pool)
    await seed(pool, str(ROOT / "config/pipstream.yaml"), keys["executor_public_key"])
    admin = Redis.from_url(acl_redis["url"]("admin"), decode_responses=True)
    await admin.flushall()
    await admin.set("ps:quote:XAUUSD", "2650.0")
    ctxs, tasks = [], []

    async def start(name, main):
        c = await build_context(name, Settings(
            redis_url=acl_redis["url"](name), database_url=test_db, router_snapshot_interval_s=1,
            ingestor_source="replay", ingestor_replay_file=str(replay), **keys))
        ctxs.append(c)
        tasks.append(asyncio.create_task(main(c), name=name))
    try:
        await start("risk", risk_app.main)
        await start("executor", executor_app.main)
        await wait_for(lambda: admin.exists("ps:acct:ba_paper:info"), timeout=10)
        await start("intake", lambda c: intake_app.main(c, http=False))

        await wait_for(lambda: pool.fetchval("select count(*) > 0 from positions where source_message_id=501"),
                       timeout=30)
        row = await pool.fetchrow("select status, payload from signals where message_id=501")
        assert row["status"] == "parsed"
        payload = row["payload"] if isinstance(row["payload"], dict) else json.loads(row["payload"])
        assert payload["from_photo"] and payload["sl"] == 2656.0

        await wait_for(lambda: pool.fetchval("select count(*) = 1 from signals where message_id=502"), timeout=30)
        row = await pool.fetchrow("select status, reason from signals where message_id=502")
        assert row["status"] == "rejected" and row["reason"].startswith("photo")
        assert await pool.fetchval("select count(*) from positions where source_message_id=502") == 0
        assert await admin.exists(f"ps:ocr:{__import__('hashlib').sha256(card(CARD)).hexdigest()[:16]}")
    finally:
        for c in ctxs:
            c.stop.set()
            c.bus.stop()
        await asyncio.wait(tasks, timeout=5)
        for t in tasks:
            t.cancel()
        for c in ctxs:
            await close_context(c)
        await pool.close()
        await admin.aclose()


def _tsv(lines: list[str], conf: float = 96.0) -> str:
    rows = ["level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext"]
    for i, line in enumerate(lines, 1):
        for j, w in enumerate(line.split(), 1):
            rows.append(f"5\t1\t1\t1\t{i}\t{j}\t0\t0\t1\t1\t{conf}\t{w}")
    return "\n".join(rows)


def test_a_price_only_one_reading_saw_is_not_trusted(monkeypatch):
    """Tesseract says 96% sure, but no second reading agrees on TP3: held, not traded."""
    from pipstream.services.ingestor import ocr
    reads = iter([_tsv(CARD[:-1] + ["TP3: 2628.00"]), _tsv(CARD), _tsv(CARD), _tsv(CARD), _tsv(CARD), _tsv(CARD)])
    monkeypatch.setattr(ocr, "_variants", lambda data: iter([("dark", b""), ("text-colour", b""), ("threshold", b"")]))
    monkeypatch.setattr(ocr, "_tesseract_tsv", lambda *a, **k: next(reads))
    r = ocr.read_image(b"")
    assert "TP3: 2628.00" in r.text and r.confidence <= 0.6 and r.issues == ["numbers_unconfirmed:2628"]
    assert parse("", r.text, r.confidence).rejected.reason == "photo_low_confidence"


def test_readings_that_agree_keep_their_confidence(monkeypatch):
    from pipstream.services.ingestor import ocr
    monkeypatch.setattr(ocr, "_variants", lambda data: iter([("dark", b"")]))
    monkeypatch.setattr(ocr, "_tesseract_tsv", lambda *a, **k: _tsv(CARD))
    r = ocr.read_image(b"")
    assert r.confidence > 0.9 and r.issues == []


# ------------------------------------------------------------------ through the parser service and intake

def _svc():
    from pipstream.services.parser.service import ParserService
    s = ParserService.__new__(ParserService)
    s.parser = P
    return s


def _msg(text: str, ocr_text: str, conf: float | None = 0.9):
    from pipstream.common.events import TgMessage
    return TgMessage(telegram_account_id="t", channel_id="ch", tg_chat_id=1, message_id=5, text=text,
                     has_media=True, ocr_text=ocr_text, ocr_confidence=conf)


def test_parser_service_caption_names_the_market_photo_has_the_levels():
    s = _svc().parse_post(_msg("GOLD 🔥", "BUY NOW 2650\nSL 2643\nTP 2660"), SRC, ParserProfile()).signal
    assert s and (s.symbol, s.side, s.sl, s.tps, s.from_photo) == ("XAUUSD", "buy", 2643.0, [2660.0], True)


def test_parser_service_typed_caption_wins():
    s = _svc().parse_post(_msg("EURUSD BUY 1.0420 SL 1.0390 TP 1.0450", "chart junk 1.0 2.0"), SRC,
                          ParserProfile()).signal
    assert s and not s.from_photo and s.tps == [1.045]


@needs_tesseract
async def test_intake_reads_the_photo_of_a_tracked_post():
    import logging
    from datetime import datetime, timezone
    from types import SimpleNamespace

    from pipstream.common.settings import Settings
    from pipstream.services.ingestor.service import IngestorService
    from pipstream.services.ingestor.sources.base import RawPost
    ing = IngestorService.__new__(IngestorService)
    ing.p = "ps"
    ing.c = SimpleNamespace(settings=Settings(), log=logging.getLogger("t"))
    calls = []

    async def fetch():
        calls.append(1)
        return card(["EURUSD BUY LIMIT 1.0420", "Stop Loss 1.0390", "Take Profit 1: 1.0450"])
    post = RawPost(tg_chat_id=1, message_id=2, text="", reply_to_id=None, is_edit=False, has_media=True,
                   posted_at=datetime.now(timezone.utc), photo_key="p1", fetch_photo=fetch)
    text, conf = await ing._read_photo(post, "ch")
    assert calls == [1] and "1.0390" in text and "EURUSD" in text and conf > 0.75
    ing.c.settings = Settings(ingestor_ocr=False)
    assert await ing._read_photo(post, "ch") == ("", None)


def test_ocr_without_tesseract_reads_nothing(monkeypatch):
    from pipstream.services.ingestor import ocr
    monkeypatch.setattr(ocr.shutil, "which", lambda _: None)
    assert not ocr.available()


# ------------------------------------------------------------------ app chrome in screenshots

def test_telegram_menu_and_mt_tab_bar_are_dropped_from_the_picture_text():
    from pipstream.services.parser.photo import drop_app_chrome
    raw = "What a beautiful selling\nReply\nCopy\nPin\nForward\nDelete\nSelect\nTrade closed\nQuotes\nChart\nHistory"
    assert drop_app_chrome(raw) == "What a beautiful selling\nTrade closed"


def test_a_post_with_only_media_says_what_it_was():
    from pipstream.services.parser.service import _media_note
    assert "video" in _media_note("video")
    assert "picture" in _media_note("photo")
    assert _media_note("") == "(media with no caption)"
