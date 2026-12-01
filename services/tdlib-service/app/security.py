import hashlib
import hmac
import time


def verify_internal_token(provided: str | None, expected: str) -> bool:
    if not provided or not expected:
        return False
    return hmac.compare_digest(provided.encode("utf-8"), expected.encode("utf-8"))


def sign_webhook_payload(
    raw_body: bytes, secret: str, timestamp: int | None = None
) -> tuple[str, str]:
    ts = int(time.time()) if timestamp is None else int(timestamp)
    ts_str = str(ts)
    signed_input = f"{ts_str}.".encode("utf-8") + raw_body
    signature = hmac.new(
        secret.encode("utf-8"), signed_input, hashlib.sha256
    ).hexdigest()
    return ts_str, signature


def verify_webhook_signature(
    raw_body: bytes,
    secret: str,
    timestamp_str: str,
    signature_hex: str,
    now_ts: int | None = None,
    max_skew_seconds: int = 60,
) -> bool:
    if not secret or not timestamp_str or not signature_hex:
        return False
    try:
        ts = int(timestamp_str)
    except ValueError:
        return False

    current = int(time.time()) if now_ts is None else int(now_ts)
    if abs(current - ts) > max_skew_seconds:
        return False

    _, expected_sig = sign_webhook_payload(raw_body, secret, timestamp=ts)
    return hmac.compare_digest(signature_hex.lower(), expected_sig.lower())
