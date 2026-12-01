from __future__ import annotations

import json
import logging
from typing import Any

import httpx

from app.security import sign_webhook_payload

logger = logging.getLogger("tdlib_service.webhook")


class WebhookDispatcher:
    """Non-blocking HMAC-SHA256 signed webhook emitter to Laravel."""

    def __init__(
        self,
        webhook_url: str,
        webhook_secret: str,
        transport: httpx.AsyncBaseTransport | None = None,
        timeout_seconds: float = 5.0,
    ) -> None:
        self._url = webhook_url
        self._secret = webhook_secret
        self._transport = transport
        self._timeout = timeout_seconds

    async def emit(self, event: str, account_id: str, payload: dict[str, Any]) -> bool:
        if not self._url or not self._secret:
            return False

        body_obj = {"event": event, "account_id": account_id, "payload": payload}
        raw_body = json.dumps(body_obj, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        timestamp_str, signature_hex = sign_webhook_payload(raw_body, self._secret)
        headers = {
            "Content-Type": "application/json",
            "X-Timestamp": timestamp_str,
            "X-Signature-256": signature_hex,
        }

        try:
            async with httpx.AsyncClient(
                transport=self._transport, timeout=self._timeout
            ) as client:
                response = await client.post(self._url, content=raw_body, headers=headers)
            if response.status_code >= 400:
                logger.warning(
                    "webhook delivery rejected",
                    extra={
                        "context": {
                            "event": event,
                            "account_id": account_id,
                            "status_code": response.status_code,
                        }
                    },
                )
                return False
            return True
        except Exception as exc:
            logger.error(
                "webhook delivery failed",
                extra={
                    "context": {
                        "event": event,
                        "account_id": account_id,
                        "error": type(exc).__name__,
                    }
                },
            )
            return False
