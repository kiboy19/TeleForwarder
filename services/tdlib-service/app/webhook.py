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
        self._client: httpx.AsyncClient | None = None

    def _get_client(self) -> httpx.AsyncClient:
        if self._client is None or self._client.is_closed:
            kwargs: dict[str, Any] = {"timeout": self._timeout}
            if self._transport is not None:
                kwargs["transport"] = self._transport
            else:
                kwargs["limits"] = httpx.Limits(
                    max_connections=20,
                    max_keepalive_connections=5,
                    keepalive_expiry=30.0,
                )
            self._client = httpx.AsyncClient(**kwargs)
        return self._client

    async def aclose(self) -> None:
        client = self._client
        self._client = None
        if client is not None and not client.is_closed:
            await client.aclose()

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
            client = self._get_client()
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
