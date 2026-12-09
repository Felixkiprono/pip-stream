"""Photo OCR: signals posted as pictures (a screenshot of a signal card, a chart with the levels
written on it, a photo with a caption) are read to text here and handed to the same rule-based
parser as any other post.

Engine: Tesseract 5, run locally as a subprocess (the `tesseract-ocr` package in the engine
image). Nothing leaves the server, it costs nothing per image and it is deterministic: the same
picture always reads the same way, so a post can be replayed and audited. No language model
reads the image; the text Tesseract returns goes through the rule-based parser like a typed post.

Reading is tuned for what channels post: Telegram dark-mode screenshots (light text on dark,
inverted first), small phone screenshots (scaled up), coloured BUY/SELL words (greyscale +
contrast stretch). Every word comes back with Tesseract's own confidence; the score we keep
weighs the words that decide a trade (numbers, BUY/SELL, SL/TP, symbols) because a misread
"2350" -> "2850" matters and a misread emoji does not.
"""
from __future__ import annotations

import asyncio
import io
import logging
import re
import shutil
import subprocess
from dataclasses import dataclass, field

log = logging.getLogger("pipstream.ocr")

MAX_BYTES = 8 * 1024 * 1024
MAX_PIXELS = 40_000_000  # refuse decompression bombs before decoding
_KEY_WORD = re.compile(r"^(?:BUY|SELL|SL|TP\d?|S/L|T/P|STOP|LOSS|TAKE|PROFIT|ENTRY|LIMIT|GOLD|XAU\w*|[A-Z]{6})$")
_HAS_DIGIT = re.compile(r"\d")


@dataclass
class OcrResult:
    text: str
    confidence: float  # 0..1, weighted towards the words that decide a trade
    mean_confidence: float = 0.0  # 0..1, every word
    words: int = 0
    variant: str = ""  # which preprocessing read best
    issues: list[str] = field(default_factory=list)

    def as_dict(self) -> dict:
        return {"text": self.text, "confidence": self.confidence, "mean_confidence": self.mean_confidence,
                "words": self.words, "variant": self.variant, "issues": self.issues}


def available() -> bool:
    return shutil.which("tesseract") is not None


# ------------------------------------------------------------------ preprocessing

def _variants(data: bytes):
    """Yield (name, PNG bytes) versions of the picture to read, best guess first."""
    from PIL import Image, ImageChops, ImageFilter, ImageOps, ImageStat

    Image.MAX_IMAGE_PIXELS = MAX_PIXELS
    img = Image.open(io.BytesIO(data))
    img.load()
    if getattr(img, "n_frames", 1) > 1:
        img.seek(0)  # animated: the first frame
    img = ImageOps.exif_transpose(img)
    if img.mode in ("RGBA", "LA", "P"):
        bg = Image.new("RGB", img.size, (255, 255, 255))
        rgba = img.convert("RGBA")
        bg.paste(rgba, mask=rgba.split()[-1])
        img = bg
    g = img.convert("L")
    # phone screenshots and Telegram thumbnails are small: Tesseract wants ~30 px tall letters
    w, h = g.size
    if w < 1400:
        f = min(1400 / w, 4.0)
        g = g.resize((int(w * f), int(h * f)), Image.LANCZOS)
    dark = ImageStat.Stat(g).mean[0] < 110
    base = ImageOps.invert(g) if dark else g
    base = ImageOps.autocontrast(base, cutoff=1)
    yield ("dark" if dark else "light"), _png(base.filter(ImageFilter.SHARPEN))
    # second try: the text colour itself. Labels on a chart (white on red/green boxes) and
    # coloured words are lost by a global cut-off; on a dark picture text is near-white, on a
    # light one near-black, whatever box it sits on
    rgb = img.convert("RGB").resize(g.size, Image.LANCZOS)
    r, gr, b = rgb.split()
    if dark:
        mask = ImageChops.darker(ImageChops.darker(r, gr), b).point(lambda p: 0 if p > 170 else 255)
    else:
        mask = ImageChops.lighter(ImageChops.lighter(r, gr), b).point(lambda p: 0 if p < 90 else 255)
    yield "text-colour", _png(mask)
    # third: hard black/white of the contrast-stretched picture
    yield "threshold", _png(base.point(lambda p: 255 if p > 150 else 0))


def _png(img) -> bytes:
    out = io.BytesIO()
    img.save(out, format="PNG")
    return out.getvalue()


# ------------------------------------------------------------------ tesseract

def _tesseract_tsv(png: bytes, lang: str, psm: int, timeout: float) -> str:
    r = subprocess.run(["tesseract", "stdin", "stdout", "-l", lang, "--psm", str(psm), "tsv"],
                       input=png, capture_output=True, timeout=timeout, check=False)
    if r.returncode != 0:
        raise RuntimeError(r.stderr.decode(errors="replace")[:300])
    return r.stdout.decode(errors="replace")


def _from_tsv(tsv: str) -> tuple[str, list[tuple[str, float]]]:
    """TSV -> (text with the picture's line breaks, [(word, conf 0..100)])."""
    lines: dict[tuple, list[str]] = {}
    words: list[tuple[str, float]] = []
    for row in tsv.splitlines()[1:]:
        c = row.split("\t")
        if len(c) < 12 or c[0] != "5":
            continue
        word, conf = c[11].strip(), float(c[10])
        if not word or conf < 0:
            continue
        lines.setdefault((int(c[2]), int(c[3]), int(c[4])), []).append(word)
        words.append((word, conf))
    text = "\n".join(" ".join(ws) for _, ws in sorted(lines.items()))
    return text, words


def _score(words: list[tuple[str, float]]) -> tuple[float, float]:
    if not words:
        return 0.0, 0.0
    mean = sum(c for _, c in words) / len(words) / 100
    key = [c for w, c in words if _HAS_DIGIT.search(w) or _KEY_WORD.match(clean_text(w).upper().strip(":.,"))]
    if not key:
        return round(mean, 3), round(mean, 3)
    # the weakest number counts: one misread level is a wrong trade
    weighted = 0.5 * (sum(key) / len(key)) + 0.5 * min(key)
    return round(min(weighted / 100, 1.0), 3), round(mean, 3)


# ------------------------------------------------------------------ clean-up

_NUMLIKE = re.compile(r"(?<![A-Za-z])[0-9OoIl|SB.,]*\d[0-9OoIl|SB.,]*(?![A-Za-z])")


def clean_text(text: str) -> str:
    """Fix the usual OCR slips inside numbers only ("23O0" -> "2300", "1.O85l" -> "1.0851"),
    and decimal commas ("2350,50" -> "2350.50"). Words are left as they are."""
    def fix(m: re.Match) -> str:
        s = m.group(0)
        if sum(ch.isdigit() for ch in s) < 2:
            return s
        s = s.translate(str.maketrans({"O": "0", "o": "0", "I": "1", "l": "1", "|": "1", "S": "5", "B": "8"}))
        return re.sub(r"(?<=\d),(?=\d{1,2}$)", ".", s)
    text = _NUMLIKE.sub(fix, text)
    text = re.sub(r"(?<=\d)\s*\.\s+(?=\d)", ".", text)  # "2350. 50" -> "2350.50"
    # drop empty and junk lines (chart axes, stray marks): keep what could be part of a signal
    lines = [" ".join(ln.split()) for ln in text.splitlines()]
    return "\n".join(ln for ln in lines if len(re.sub(r"[^A-Za-z0-9]", "", ln)) >= 2)


# ------------------------------------------------------------------ public

def read_image(data: bytes, *, lang: str = "eng", timeout: float = 20.0) -> OcrResult:
    """Read the text of a picture. Blocking: call through `read_image_async`."""
    best: OcrResult | None = None
    readings: list[OcrResult] = []
    for name, png in _variants(data):
        for psm in (4, 11):  # 4: one column of lines (signal cards); 11: sparse text (charts)
            text, words = _from_tsv(_tesseract_tsv(png, lang, psm, timeout))
            conf, mean = _score(words)
            res = OcrResult(text=clean_text(text), confidence=conf, mean_confidence=mean, words=len(words),
                            variant=f"{name}/psm{psm}")
            readings.append(res)
            if best is None or _better(res, best):
                best = res
        if best and best.confidence >= 0.85 and _signal_words(best.text) == 4:
            break  # a full, clear signal: the other passes are only for hard pictures
    assert best is not None
    if best.words == 0:
        best.issues.append("no_text")
    # Second opinion on the numbers: every price in the chosen reading must also come out of at
    # least one other reading (another page mode or preprocessing). A digit Tesseract guessed
    # (2620 -> 2670 on a blurry picture) rarely comes out the same twice; when one does not, the
    # picture is held for review however sure Tesseract says it is.
    mine = _numbers(best.text)
    others = set().union(*(_numbers(r.text) for r in readings if r is not best)) if len(readings) > 1 else mine
    unconfirmed = sorted(mine - others)
    if unconfirmed:
        best.issues.append("numbers_unconfirmed:" + ",".join(unconfirmed[:6]))
        best.confidence = min(best.confidence, 0.6)
    return best


def _numbers(text: str) -> set[str]:
    return {n.rstrip("0").rstrip(".") if "." in n else n for n in re.findall(r"\d+(?:\.\d+)?", text) if len(n) >= 3}


def _better(a: OcrResult, b: OcrResult) -> bool:
    ka, kb = _signal_words(a.text), _signal_words(b.text)
    if ka != kb:
        return ka > kb  # the reading that found more of a signal's parts
    return a.confidence > b.confidence


def _signal_words(text: str) -> int:
    t = text.upper()
    return sum(bool(re.search(p, t)) for p in (r"\b(BUY|SELL)\b", r"\b(SL|S/L|STOP)", r"\b(TP|T/P|TAKE)",
                                               r"\d{2,}"))


_sem: asyncio.Semaphore | None = None


async def read_image_async(data: bytes, *, lang: str = "eng", timeout: float = 20.0,
                           concurrency: int = 2) -> OcrResult:
    """Read off the event loop, at most `concurrency` pictures at once (Tesseract is CPU bound)."""
    global _sem
    if _sem is None:
        _sem = asyncio.Semaphore(concurrency)
    async with _sem:
        return await asyncio.to_thread(read_image, data, lang=lang, timeout=timeout)
