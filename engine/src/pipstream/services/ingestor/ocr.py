"""Read the text in a photo signal (a screenshot of a signal card, a picture of a trade idea).

Tesseract OCR, run on this machine: the picture never leaves the engine, and what comes out is
plain text that goes through the same rule-based parser as a typed post. No AI model reads it.

Screenshots are cleaned up first (grey, dark themes turned light, small pictures enlarged) when
Pillow is installed. Missing tesseract or a picture it can't read gives "" (the post then stays
"media_only", as before), never an error that stops intake.
"""
from __future__ import annotations

import asyncio
import contextlib
import io
import logging
import re
import shutil

log = logging.getLogger("pipstream.ingestor.ocr")

MAX_BYTES = 8 * 1024 * 1024
TIMEOUT_S = 20
_SEM = asyncio.Semaphore(2)  # tesseract is CPU-heavy; never let a burst of photos starve the workers


def available() -> bool:
    return shutil.which("tesseract") is not None


def _prepare(data: bytes) -> bytes:
    try:
        from PIL import Image, ImageOps, ImageStat
    except ImportError:
        return data
    try:
        img = Image.open(io.BytesIO(data))
        img = ImageOps.exif_transpose(img).convert("L")
        if ImageStat.Stat(img).mean[0] < 110:  # dark theme (white text on black): tesseract wants dark on light
            img = ImageOps.invert(img)
        w, h = img.size
        if max(w, h) < 1600:  # phone screenshots are often small; tesseract reads ~30px letters best
            f = min(3.0, 1600 / max(w, h))
            img = img.resize((int(w * f), int(h * f)), Image.LANCZOS)
        img = ImageOps.autocontrast(img)
        out = io.BytesIO()
        img.save(out, format="PNG")
        return out.getvalue()
    except Exception:
        log.warning("photo could not be prepared for OCR; reading it as is")
        return data


def clean(text: str) -> str:
    """Drop empty and junk lines (chart axes, stray marks), keep what could be a signal line."""
    lines = []
    for ln in text.splitlines():
        ln = " ".join(ln.split())
        if len(re.sub(r"[^A-Za-z0-9]", "", ln)) < 2:
            continue
        lines.append(ln)
    return "\n".join(lines)


async def read_text(data: bytes | None) -> str:
    if not data or len(data) > MAX_BYTES or not available():
        return ""
    async with _SEM:
        img = await asyncio.to_thread(_prepare, data)
        try:
            proc = await asyncio.create_subprocess_exec(
                "tesseract", "stdin", "stdout", "--psm", "6", "-l", "eng",
                stdin=asyncio.subprocess.PIPE, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
            out, _ = await asyncio.wait_for(proc.communicate(img), TIMEOUT_S)
        except asyncio.TimeoutError:
            with contextlib.suppress(Exception):
                proc.kill()
            log.warning("OCR timed out")
            return ""
        except Exception:
            log.exception("OCR failed")
            return ""
    return clean(out.decode("utf-8", "replace"))


