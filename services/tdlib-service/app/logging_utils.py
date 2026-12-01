import json
import logging
import re
from datetime import datetime, timezone
from typing import Any

SENSITIVE_KEYS: frozenset[str] = frozenset(
    {
        "code",
        "password",
        "phone_number",
        "encryption_key_b64",
        "database_encryption_key",
        "session_key_encrypted",
        "x-internal-token",
        "x-signature-256",
        "authorization",
        "api_hash",
        "telegram_api_hash",
        "tdlib_internal_token",
        "tdlib_webhook_secret",
        "app_key",
        "postgres_password",
        "db_password",
        "token",
        "secret",
        "webhook_secret",
        "internal_token",
        "cookie",
        "set-cookie",
    }
)


def _loc_contains_sensitive(loc: Any) -> bool:
    if not isinstance(loc, (list, tuple)):
        return False
    return any(isinstance(seg, str) and seg.lower() in SENSITIVE_KEYS for seg in loc)


def redact_sensitive(value: Any) -> Any:
    if isinstance(value, dict):
        is_pydantic_err = "loc" in value and ("input" in value or "ctx" in value)
        redact_input = is_pydantic_err and _loc_contains_sensitive(value.get("loc"))
        result: dict[Any, Any] = {}
        for k, v in value.items():
            key_lower = k.lower() if isinstance(k, str) else ""
            if key_lower in SENSITIVE_KEYS:
                result[k] = "[REDACTED]"
            elif redact_input and key_lower == "input":
                result[k] = "[REDACTED]"
            else:
                result[k] = redact_sensitive(v)
        return result
    if isinstance(value, list):
        return [redact_sensitive(item) for item in value]
    if isinstance(value, tuple):
        return tuple(redact_sensitive(item) for item in value)
    return value


_KEY_PATTERN = "|".join(re.escape(k) for k in sorted(SENSITIVE_KEYS, key=len, reverse=True))
_INLINE_SECRET_RE = re.compile(
    rf'(["\']?)({_KEY_PATTERN})\1\s*([=:])\s*(?:"[^"]*"|\'[^\']*\'|[^\s,}}\]]+)',
    re.IGNORECASE,
)
_BEARER_RE = re.compile(r"\b(Bearer)\s+\S+", re.IGNORECASE)


def scrub_message(message: str) -> str:
    cleaned = _INLINE_SECRET_RE.sub(r"\1\2\1\3[REDACTED]", message)
    return _BEARER_RE.sub(r"\1 [REDACTED]", cleaned)


class JsonRedactingFormatter(logging.Formatter):
    def format(self, record: logging.LogRecord) -> str:
        payload: dict[str, Any] = {
            "timestamp": datetime.now(timezone.utc).isoformat(),
            "level": record.levelname,
            "logger": record.name,
            "message": scrub_message(record.getMessage()),
        }
        context = getattr(record, "context", None)
        if context is not None:
            payload["context"] = redact_sensitive(context)
        if record.exc_info and record.exc_info[0] is not None:
            # Record exception class name only to avoid leaking raw Pydantic/input values in traces.
            payload["exception_type"] = record.exc_info[0].__name__
        return json.dumps(payload, default=str, ensure_ascii=False)


def configure_json_logging(level: str = "INFO") -> logging.Logger:
    log_level = getattr(logging, level.upper(), logging.INFO)
    handler = logging.StreamHandler()
    handler.setFormatter(JsonRedactingFormatter())

    for name in ("tdlib_service", "uvicorn.error", "uvicorn.access"):
        log = logging.getLogger(name)
        log.handlers = [handler]
        log.setLevel(log_level)
        log.propagate = False

    return logging.getLogger("tdlib_service")
