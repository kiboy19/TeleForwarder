from dataclasses import dataclass
import re

_FLOOD_PATTERNS = (
    re.compile(r"FLOOD_WAIT_(\d+)", re.IGNORECASE),
    re.compile(r"retry\s+after\s+(\d+)", re.IGNORECASE),
)

_EXACT_OR_SUBSTRING_MAP: tuple[tuple[str, str], ...] = (
    ("PEER_FLOOD", "PEER_FLOOD"),
    ("USER_RESTRICTED", "USER_RESTRICTED"),
    ("SESSION_REVOKED", "SESSION_REVOKED"),
    ("AUTH_KEY_UNREGISTERED", "AUTH_KEY_UNREGISTERED"),
    ("CHAT_WRITE_FORBIDDEN", "CHAT_WRITE_FORBIDDEN"),
    ("USER_BANNED_IN_CHANNEL", "USER_BANNED_IN_CHANNEL"),
    ("CHANNEL_PRIVATE", "CHANNEL_PRIVATE"),
    ("TOPIC_CLOSED", "TOPIC_CLOSED"),
    ("CHAT_FORWARDS_RESTRICTED", "PROTECTED_CONTENT"),
    ("PROTECTED_CONTENT", "PROTECTED_CONTENT"),
    ("MESSAGE_ID_INVALID", "MESSAGE_NOT_FOUND"),
    ("MESSAGE_NOT_FOUND", "MESSAGE_NOT_FOUND"),
    ("MESSAGE NOT FOUND", "MESSAGE_NOT_FOUND"),
    ("SCHEDULE_TOO_MUCH", "SCHEDULE_TOO_MUCH"),
    ("SCHEDULE_DATE_INVALID", "SCHEDULE_DATE_INVALID"),
    ("INVITE_REQUEST_SENT", "INVITE_REQUEST_SENT"),
    ("USER_ALREADY_PARTICIPANT", "USER_ALREADY_PARTICIPANT"),
    ("INVITE_HASH_EXPIRED", "INVITE_HASH_EXPIRED"),
    ("INVITE_HASH_INVALID", "INVITE_HASH_INVALID"),
    ("INVITE_HASH_EMPTY", "INVITE_HASH_EMPTY"),
    ("USERNAME_NOT_OCCUPIED", "USERNAME_NOT_OCCUPIED"),
    ("USERNAME_INVALID", "USERNAME_INVALID"),
    ("CHANNELS_TOO_MUCH", "CHANNELS_TOO_MUCH"),
    ("USERS_TOO_MUCH", "USERS_TOO_MUCH"),
    ("CHAT_INVALID", "CHAT_INVALID"),
    ("CHAT_NOT_FOUND", "CHAT_NOT_FOUND"),
    ("CHAT NOT FOUND", "CHAT_NOT_FOUND"),
)


@dataclass(frozen=True, slots=True)
class MappedTelegramError:
    error_code: str
    retry_after_seconds: int | None
    error_detail: str


def map_tdlib_error(code: int, message: str) -> MappedTelegramError:
    raw = (message or "").strip()
    sanitized = raw[:300]

    for pattern in _FLOOD_PATTERNS:
        match = pattern.search(raw)
        if match:
            return MappedTelegramError(
                error_code="FLOOD_WAIT",
                retry_after_seconds=int(match.group(1)),
                error_detail=sanitized,
            )

    upper = raw.upper()
    for needle, mapped_code in _EXACT_OR_SUBSTRING_MAP:
        if needle in upper:
            return MappedTelegramError(
                error_code=mapped_code,
                retry_after_seconds=None,
                error_detail=sanitized,
            )

    return MappedTelegramError(
        error_code="TDLIB_ERROR",
        retry_after_seconds=None,
        error_detail=sanitized or f"TDLib error code {code}",
    )
