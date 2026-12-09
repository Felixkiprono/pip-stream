"""Internal HTTP for the admin "parse preview" screen.

Laravel calls  POST http://intake:8001/parse-preview  {text, channel_id?, profile?}
over the private compose network. The port is never published and the only route is a
pure function of its input: it parses text and returns the result without storing or
publishing anything.
"""
from __future__ import annotations

from fastapi import FastAPI
from pydantic import BaseModel

from ..common.events import SignalSource
from ..common.service import Context
from ..services.parser.engine import ParserProfile


class PreviewIn(BaseModel):
    text: str = ""
    channel_id: str | None = None
    reply_to_id: int | None = None
    profile: dict | None = None  # unsaved profile config to try
    image_b64: str | None = None  # a picture to read as the post (OCR), with text as its caption


def build_app(par, c: Context | None = None) -> FastAPI:
    c = c or par.c
    app = FastAPI(title="pipstream-intake", docs_url=None, redoc_url=None, openapi_url=None)

    @app.get("/health")
    async def health():
        """The engine's health check: every worker's heartbeat (under 30 s old = up) and the code
        it runs. 503 when a worker is down, so a host's HTTP health check (NanoDeploi, Docker,
        uptime monitors) can use GET :8001/health as is."""
        import time

        from fastapi.responses import JSONResponse

        from ..common.version import code_version
        p, now, workers = c.settings.stream_prefix, time.time(), {}
        for w in ("intake", "risk", "executor"):
            try:
                beat = await c.redis.get(f"{p}:health:{w}")
            except Exception:
                beat = None
            age = round(now - float(beat), 1) if beat else None
            workers[w] = {"ok": age is not None and age < 30, "seconds_ago": age}
        ok = all(w["ok"] for w in workers.values())
        return JSONResponse({"ok": ok, "code": code_version(), "workers": workers}, status_code=200 if ok else 503)

    @app.post("/parse-preview")
    async def preview(body: PreviewIn):
        if body.profile is not None:
            profile = ParserProfile.model_validate(body.profile)
        else:
            profile = par.profiles.get(body.channel_id or "", ParserProfile())
        ocr_out = None
        if body.image_b64:
            import base64

            from fastapi import HTTPException

            from ..services.ingestor import ocr
            if not ocr.available():
                raise HTTPException(503, "Photo reading is not installed on the engine (tesseract-ocr).")
            try:
                data = base64.b64decode(body.image_b64, validate=True)
                if len(data) > 8 * 1024 * 1024:
                    raise ValueError("over 8 MB")
                s = c.settings
                ocr_out = await ocr.read_image_async(data, lang=s.ocr_lang, timeout=s.ocr_timeout_s,
                                                     concurrency=s.ocr_concurrency)
            except HTTPException:
                raise
            except Exception as e:
                raise HTTPException(422, f"That picture could not be read: {str(e)[:150]}")
        from ..services.parser.photo import parse_post
        res = parse_post(par.parser, body.text, ocr_text=ocr_out.text if ocr_out else None,
                         ocr_confidence=ocr_out.confidence if ocr_out else None,
                         channel_id=body.channel_id or "preview",
                         source=SignalSource(message_id=0, reply_to_id=body.reply_to_id), profile=profile,
                         default_min_confidence=c.settings.ocr_min_confidence)
        extra = {"ocr": ocr_out.as_dict()} if ocr_out else {}
        if res.signal:
            return {"status": "parsed", "signal": res.signal.model_dump(mode="json", by_alias=True), **extra}
        return {"status": "rejected", "reason": res.rejected.reason, "confidence": res.rejected.confidence, **extra}

    return app


async def serve_preview(c: Context, par) -> None:
    import uvicorn
    s = c.settings
    server = uvicorn.Server(uvicorn.Config(build_app(par, c), host=s.intake_http_host, port=s.intake_http_port,
                                           log_level="warning", access_log=False))
    server.install_signal_handlers = lambda: None  # the worker runtime owns SIGTERM
    task = server.serve()
    import asyncio
    stopper = asyncio.create_task(c.stop.wait())
    serving = asyncio.create_task(task)
    await asyncio.wait({stopper, serving}, return_when=asyncio.FIRST_COMPLETED)
    server.should_exit = True
    await serving
