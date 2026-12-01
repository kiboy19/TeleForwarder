import io
import json
import logging

from app.logging_utils import JsonRedactingFormatter, redact_sensitive
from app.security import (
    sign_webhook_payload,
    verify_internal_token,
    verify_webhook_signature,
)


def test_verify_internal_token_requires_exact_match():
    assert verify_internal_token("secret-token-123", "secret-token-123") is True
    assert verify_internal_token("wrong", "secret-token-123") is False
    assert verify_internal_token(None, "secret-token-123") is False
    assert verify_internal_token("", "") is False


def test_sign_and_verify_webhook_signature_with_replay_window():
    body = b'{"event":"message_send_succeeded","account_id":"abc"}'
    ts, sig = sign_webhook_payload(body, secret="whsec_test", timestamp=1_700_000_000)

    assert ts == "1700000000"
    assert verify_webhook_signature(body, "whsec_test", ts, sig, now_ts=1_700_000_030) is True
    assert verify_webhook_signature(body, "whsec_test", ts, sig, now_ts=1_700_000_061) is False
    assert verify_webhook_signature(body + b"x", "whsec_test", ts, sig, now_ts=1_700_000_010) is False


def test_redact_sensitive_removes_nested_secrets_from_json_logs():
    payload = {
        "account_id": "11111111-1111-1111-1111-111111111111",
        "code": "12345",
        "password": "my-2fa-password",
        "phone_number": "+6281234567890",
        "nested": {
            "encryption_key_b64": "c2VjcmV0a2V5",
            "X-Internal-Token": "tok-xyz",
            "X-Signature-256": "deadbeef",
            "safe_field": "keep-me",
        },
    }
    redacted = redact_sensitive(payload)
    assert redacted["code"] == "[REDACTED]"
    assert redacted["password"] == "[REDACTED]"
    assert redacted["phone_number"] == "[REDACTED]"
    assert redacted["nested"]["encryption_key_b64"] == "[REDACTED]"
    assert redacted["nested"]["X-Internal-Token"] == "[REDACTED]"
    assert redacted["nested"]["X-Signature-256"] == "[REDACTED]"
    assert redacted["nested"]["safe_field"] == "keep-me"

    stream = io.StringIO()
    handler = logging.StreamHandler(stream)
    handler.setFormatter(JsonRedactingFormatter())
    logger = logging.getLogger("test.redaction")
    logger.handlers = [handler]
    logger.setLevel(logging.INFO)
    logger.propagate = False
    logger.info("auth attempt", extra={"context": payload})

    raw_line = stream.getvalue()
    parsed = json.loads(raw_line)
    assert "12345" not in raw_line
    assert "my-2fa-password" not in raw_line
    assert "+6281234567890" not in raw_line
    assert "c2VjcmV0a2V5" not in raw_line
    assert parsed["context"]["nested"]["safe_field"] == "keep-me"


def test_json_formatter_scrubs_inline_secrets_in_log_message():
    stream = io.StringIO()
    handler = logging.StreamHandler(stream)
    handler.setFormatter(JsonRedactingFormatter())
    logger = logging.getLogger("test.redaction.inline")
    logger.handlers = [handler]
    logger.setLevel(logging.ERROR)
    logger.propagate = False

    logger.error(
        "tdlib error phone_number=+628111222333 code=554433 password=Secret2FA! X-Internal-Token: tok_internal_abc Bearer jwt_xyz"
    )
    raw_line = stream.getvalue()
    assert "+628111222333" not in raw_line
    assert "554433" not in raw_line
    assert "Secret2FA!" not in raw_line
    assert "tok_internal_abc" not in raw_line
    assert "jwt_xyz" not in raw_line


def test_json_formatter_scrubs_inline_json_and_env_var_secrets():
    stream = io.StringIO()
    handler = logging.StreamHandler(stream)
    handler.setFormatter(JsonRedactingFormatter())
    logger = logging.getLogger("test.redaction.json_inline")
    logger.handlers = [handler]
    logger.setLevel(logging.ERROR)
    logger.propagate = False

    logger.error(
        'Failed body {"password":"Json2FA!","code":"778899","encryption_key_b64":"key_b64_val"} TDLIB_INTERNAL_TOKEN=tok_999 TDLIB_WEBHOOK_SECRET=whsec_888'
    )
    raw_line = stream.getvalue()
    assert "Json2FA!" not in raw_line
    assert "778899" not in raw_line
    assert "key_b64_val" not in raw_line
    assert "tok_999" not in raw_line
    assert "whsec_888" not in raw_line

