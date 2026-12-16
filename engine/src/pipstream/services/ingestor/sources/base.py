from __future__ import annotations

from collections.abc import Awaitable, Callable
from dataclasses import dataclass, field
from datetime import datetime
from typing import Protocol


@dataclass
class RawPost:
    tg_chat_id: int
    message_id: int
    text: str
    reply_to_id: int | None
    is_edit: bool
    has_media: bool
    posted_at: datetime
    is_delete: bool = False  # the channel deleted this post (text is empty)
    media_kind: str = ""  # photo, video, gif, sticker, voice, audio, file, poll, link... ("" = none)
    # a photo on the post: an id that changes when the picture does, and how to download it (only called
    # for channels this reader copies, so untracked chats are never downloaded)
    photo_key: str = ""
    fetch_photo: Callable[[], Awaitable[bytes | None]] | None = field(default=None, repr=False)


def photo_from_bytes(data: bytes) -> tuple[str, Callable[[], Awaitable[bytes | None]]]:
    """(photo_key, fetch_photo) for a picture already in memory (replay files, tests)."""
    import hashlib

    async def fetch() -> bytes | None:
        return data
    return hashlib.sha256(data).hexdigest()[:16], fetch


OnPost = Callable[[str, RawPost], Awaitable[None]]  # (telegram_account_id, post)


class Source(Protocol):
    account_id: str

    async def start(self, on_post: OnPost) -> None: ...
    async def stop(self) -> None: ...
