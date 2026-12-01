import json
import logging
from datetime import datetime, timezone
from typing import Any

SENSITIVE_KEYS: frozenset[str] = frozenset(
    {
        "code",
        "password",
        "phone_number",
        "encryption_key_b64",
        "database_encryption_key",
        "x-internal-token",
        "x-signature-256",
        "authorization",
        "api_hash",
        "telegram_api_hash",
    }
)


def redact_sensitive(value: Any) -> Any:
    if isinstance(value, dict):
        result: dict[Any, Any] = {}
        for k, v in value.items():
            if isinstance(k, str) and k.lower() in SENSITIVE_KEYS:
                result[k] = "[REDACTED]"
            else:
                result[k] = redact_sensitive(v)
        return result
    if isinstance(value, list):
        return [redact_sensitive(item) for item in value]
    if isinstance(value, tuple):
        return tuple(redact_sensitive(item) for item in value)
    return value


class JsonRedactingFormatter(logging.Formatter):
    def format(self, record: logging.LogRecord) -> str:
        payload: dict[str, Any] = {
            "timestamp": datetime.now(timezone.utc).isoformat(),
            "level": record.levelname,
            "logger": record.name,
            "message": record.getMessage(),
        }
        context = getattr(record, "context", None)
        if context is not None:
            payload["context"] = redact_sensitive(context)
        if record.exc_info:
            payload["exception"] = self.formatException(record.exc_info)
        return json.dumps(payload, default=str, ensure_ascii=False)


def configure_json_logging(level: str = "INFO") -> logging.Logger:
    logger = logging.getLogger("tdlib_service")
    handler = logging.StreamHandler()
    handler.setFormatter(JsonRedactingFormatter())
    logger.handlers = [handler]
    logger.setLevel(getattr(logging, level.upper(), logging.INFO))
    logger.propagate = False
    return logger
