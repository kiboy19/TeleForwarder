# Tahap 1: TDLib Internal Service (`tdlib-service`) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build and verify the internal Python FastAPI + TDLib (`libtdjson`) service, Docker build definitions, and live Stage-1 verification harness so Rajahemat can authenticate isolated personal Telegram accounts, read store-bot photo broadcasts, execute native immediate/scheduled forwards (including forum topics), cancel scheduled messages, reconcile offline status, and emit HMAC-signed webhooks to Laravel.

**Architecture:** A single-process async Python FastAPI service (`services/tdlib-service`) wraps `libtdjson` behind a thin `TdJsonBackend` protocol so all unit and contract tests run deterministically on Windows/Linux with a fake backend while production/live verification loads the real `libtdjson` shared library. A dedicated receiver thread polls `td_receive(1.0)` and dispatches updates per `client_id` into per-account state and an async HMAC-SHA256 webhook emitter. Docker build is split into a pinned `tdlib-base` image and a fast-rebuilding `tdlib-service` image.

**Tech Stack:** Python 3.12+ (tested locally on Python 3.14), FastAPI, Uvicorn (`--workers 1`), Pydantic v2 + `pydantic-settings`, HTTPX, Pytest, TDLib (`libtdjson`), Docker Compose (for Linux VPS deployment).

**Spec:** `docs/superpowers/specs/2026-12-01-rajahemat-forward-promo-design.md`

> **Scope Note (Multi-Stage Project):** Per Spec Section 11, this plan covers **Tahap 1 (Spike & Uji Integrasi TDLib)** as an independently testable subsystem and mandatory verification gate. Separate plans for **Tahap 2** (Laravel Dashboard, PostgreSQL, Multi-Akun, Grup Tersimpan), **Tahap 3** (Pengiriman, Worker, Jadwal, Riwayat), and **Tahap 4** (Fault Testing, Caddy HTTPS, Rilis Terbatas) will be created once Tahap 1 is built and its TDLib JSON contract is locked.

## Global Constraints

- Semua ID Telegram (`telegram_user_id`, `chat_id`, `topic_id`/`message_thread_id`, `message_id`) wajib integer 64-bit signed (termasuk supergroup negatif seperti `-100...`).
- Semua timestamp pada API dan komunikasi antar-layanan wajib UTC (Unix seconds atau ISO-8601 UTC).
- Semua endpoint HTTP internal (kecuali `GET /health`) wajib memvalidasi header `X-Internal-Token` secara *constant-time* (`hmac.compare_digest`).
- Semua webhook keluar ke Laravel wajib menyertakan `X-Timestamp` (Unix seconds) dan `X-Signature-256` (`HMAC-SHA256(webhook_secret, f"{timestamp}.{raw_body}")`).
- Field sensitif (`code`, `password`, `phone_number`, `encryption_key_b64`, `X-Internal-Token`, `X-Signature-256`) dilarang muncul dalam log atau pesan error.
- Kunci enkripsi database TDLib (`encryption_key_b64`) tidak pernah disimpan ke filesystem `tdlib-service`; hanya hidup di memori saat klien aktif.
- Direktori sesi TDLib dipisah ketat per `account_id` (UUID) di `{SESSIONS_DIR}/{account_id}/db` dan `{SESSIONS_DIR}/{account_id}/files`.
- `POST /accounts/{id}/forward` wajib selalu memakai *native forward* (`send_copy = False`).
- Daftar pesan dari chat bot toko hanya mengembalikan pesan yang memiliki foto (caption teks opsional).
- Hilangnya pesan dari antrean terjadwal tanpa kecocokan bukti di riwayat grup wajib menghasilkan `evidence = "inconclusive"` (bukan `"confirmed_sent"`).

## Review Focus

1. **Secret leakage in logs & nested payloads:** Passing `code`, `password`, `phone_number`, `encryption_key_b64`, or auth headers inside nested log extras must always output `[REDACTED]` — pinned in Task 1 (`test_security_and_logging.py`).
2. **Path traversal via `account_id`:** Supplying non-UUID or path-traversal strings like `../other` in `/accounts/{account_id}/...` must be rejected with HTTP 422 before any filesystem path is built — pinned in Task 3 (`test_client_manager_auth.py`).
3. **Negative 64-bit supergroup IDs & large message IDs:** `chat_id = -1001987654321`, `topic_id = 4294967296`, and `message_id = 900719925474099` must round-trip cleanly across query/path/JSON boundaries — pinned in Task 4 (`test_chats_and_messages.py`).
4. **Webhook target down / 500 error during TDLib update:** A failed or timed-out webhook delivery to Laravel must never crash the receiver loop or block updates for other accounts — pinned in Task 5 (`test_forward_schedule_cancel.py`).
5. **Reconciliation false-positive in busy LPM groups:** A message in `getChatHistory` with matching caption but sent by a different user, in a different forum topic, or outside `[expected_after_utc - 60, expected_after_utc + 300]` must return `inconclusive`, never `confirmed_sent` — pinned in Task 6 (`test_reconcile.py`).

---

## File Structure

- `.gitignore` — Ignores `.env`, Python venv/caches, TDLib local session directories, Laravel vendor/storage artifacts.
- `.env.example` — Documented environment variables for Stage 1 (`TELEGRAM_API_ID`, `TELEGRAM_API_HASH`, `TDLIB_INTERNAL_TOKEN`, `TDLIB_WEBHOOK_URL`, `TDLIB_WEBHOOK_SECRET`, `TDLIB_SESSIONS_DIR`, `TDLIB_LIBRARY_PATH`, PostgreSQL creds).
- `docker/tdlib-base/Dockerfile` — Multi-stage pinned TDLib C++ build producing `libtdjson.so` runtime base image.
- `docker/tdlib-service/Dockerfile` — Fast-build FastAPI image layered on `rajahemat-tdlib-base`.
- `docker-compose.yml` — Stage-1 internal network topology (`postgres` + `tdlib-service`, no public ports exposed) ready for Stage 2 services.
- `services/tdlib-service/pyproject.toml` — Python package metadata, runtime dependencies, and pytest configuration.
- `services/tdlib-service/app/__init__.py` — Package marker.
- `services/tdlib-service/app/config.py` — Typed `Settings` loaded from env via `pydantic-settings`.
- `services/tdlib-service/app/logging_utils.py` — JSON log formatter + recursive secret redaction filter.
- `services/tdlib-service/app/security.py` — Constant-time `X-Internal-Token` verification and HMAC-SHA256 webhook signer/verifier.
- `services/tdlib-service/app/errors.py` — Deterministic Telegram error string/code -> structured app `error_code` + `retry_after_seconds` mapper.
- `services/tdlib-service/app/tdlib_backend.py` — `TdJsonBackend` protocol and `CtypesTdJsonBackend` wrapping `td_create_client_id`, `td_send`, `td_receive`, `td_execute`.
- `services/tdlib-service/app/webhook.py` — Non-blocking HMAC-signed HTTP webhook dispatcher to Laravel `/internal/tdlib/events`.
- `services/tdlib-service/app/client_manager.py` — Multi-account TDLib client registry, per-account session paths, request/response correlation (`@extra`), receiver thread, auth state machine, and update routing.
- `services/tdlib-service/app/schemas.py` — Pydantic request/response models matching Spec Section 7.3.
- `services/tdlib-service/app/main.py` — FastAPI app factory (`create_app`), dependency wiring, and all internal HTTP endpoints.
- `services/tdlib-service/scripts/verify_stage1_live.py` — Interactive CLI test runner for the Stage-1 Acceptance Gate against real Telegram (1 account + 1 normal group + 1 forum group with topic).
- `services/tdlib-service/tests/conftest.py` — `FakeTdBackend` simulator, fake webhook sink, and FastAPI test client fixtures.
- `services/tdlib-service/tests/test_security_and_logging.py` — Unit tests for token auth, HMAC signing/replay check, and log redaction.
- `services/tdlib-service/tests/test_errors.py` — Unit tests for Telegram error mapping.
- `services/tdlib-service/tests/test_client_manager_auth.py` — Tests for connect, phone/OTP/2FA flow, disconnect vs logout, UUID validation, and account isolation.
- `services/tdlib-service/tests/test_chats_and_messages.py` — Tests for health, chats, forum topics, store-bot resolution, photo-only message filtering, verify, and file download.
- `services/tdlib-service/tests/test_forward_schedule_cancel.py` — Tests for native forward, scheduled forward, cancellation, error responses, and async webhook dispatch.
- `services/tdlib-service/tests/test_reconcile.py` — Tests for `still_scheduled`, `confirmed_sent`, `inconclusive`, strict matching rules, and `history_limit`.

---

### Task 1: Repo Initialization, Service Scaffold, Config, Security & Log Redaction

**Files:**
- Create: `.gitignore`
- Create: `.env.example`
- Create: `services/tdlib-service/pyproject.toml`
- Create: `services/tdlib-service/app/__init__.py`
- Create: `services/tdlib-service/app/config.py`
- Create: `services/tdlib-service/app/security.py`
- Create: `services/tdlib-service/app/logging_utils.py`
- Test: `services/tdlib-service/tests/test_security_and_logging.py`

**Interfaces:**
- Consumes: Environment variables defined in `.env.example`.
- Produces:
  - `Settings` in `app/config.py` (`telegram_api_id: int`, `telegram_api_hash: str`, `internal_token: str`, `webhook_url: str`, `webhook_secret: str`, `sessions_dir: Path`, `tdlib_library_path: str | None`, `request_timeout_seconds: float = 15.0`)
  - `verify_internal_token(provided: str | None, expected: str) -> bool` in `app/security.py`
  - `sign_webhook_payload(raw_body: bytes, secret: str, timestamp: int | None = None) -> tuple[str, str]` returning `(timestamp_str, signature_hex)` in `app/security.py`
  - `verify_webhook_signature(raw_body: bytes, secret: str, timestamp_str: str, signature_hex: str, now_ts: int | None = None, max_skew_seconds: int = 60) -> bool` in `app/security.py`
  - `redact_sensitive(value: Any) -> Any` and `configure_json_logging(level: str = "INFO") -> logging.Logger` in `app/logging_utils.py`

- [ ] **Step 1: Initialize Git repository, `.gitignore`, `.env.example`, and `services/tdlib-service/pyproject.toml`**

Initialize git (`git init`) if `.git` does not exist, create `.gitignore` (ignoring `.env`, `.venv/`, `__pycache__/`, `.pytest_cache/`, `data/sessions/`), `.env.example`, and `services/tdlib-service/pyproject.toml` with dependencies (`fastapi`, `uvicorn[standard]`, `httpx`, `pydantic`, `pydantic-settings`, dev: `pytest`, `pytest-asyncio`). Install the package/dependencies into a local virtual environment `services/tdlib-service/.venv`.

- [ ] **Step 2: Write the failing test in `services/tdlib-service/tests/test_security_and_logging.py`**

```python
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
```

- [ ] **Step 3: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_security_and_logging.py -v`
Expected: FAIL with `ModuleNotFoundError: No module named 'app'`

- [ ] **Step 4: Implement `config.py`, `security.py`, and `logging_utils.py`**

Implement:
- `services/tdlib-service/app/config.py`: `Settings(BaseSettings)` with env prefix `TDLIB_` plus explicit aliases for `TELEGRAM_API_ID` and `TELEGRAM_API_HASH`, and `get_settings() -> Settings`.
- `services/tdlib-service/app/security.py`: `verify_internal_token` rejecting empty expected tokens and using `hmac.compare_digest`; `sign_webhook_payload` and `verify_webhook_signature` computing `HMAC-SHA256(secret.encode(), f"{timestamp}.".encode() + raw_body)` with 60-second replay window.
- `services/tdlib-service/app/logging_utils.py`: `SENSITIVE_KEYS` (case-insensitive set containing `code`, `password`, `phone_number`, `encryption_key_b64`, `database_encryption_key`, `x-internal-token`, `x-signature-256`, `authorization`), `redact_sensitive(value)`, `JsonRedactingFormatter(logging.Formatter)`, and `configure_json_logging(level: str = "INFO")`.

- [ ] **Step 5: Run test to verify it passes**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_security_and_logging.py -v`
Expected: 3 passed

- [ ] **Step 6: Commit**

```bash
git add .gitignore .env.example services/tdlib-service/pyproject.toml services/tdlib-service/app/__init__.py services/tdlib-service/app/config.py services/tdlib-service/app/security.py services/tdlib-service/app/logging_utils.py services/tdlib-service/tests/test_security_and_logging.py
git commit -m "feat(tdlib-service): scaffold service with config, HMAC security, and log redaction"
```

---

### Task 2: Telegram Error Mapper & `TdJsonBackend` ctypes Wrapper

**Files:**
- Create: `services/tdlib-service/app/errors.py`
- Create: `services/tdlib-service/app/tdlib_backend.py`
- Test: `services/tdlib-service/tests/test_errors.py`

**Interfaces:**
- Consumes: Nothing from earlier tasks.
- Produces:
  - `MappedTelegramError` dataclass (`error_code: str`, `retry_after_seconds: int | None`, `error_detail: str`) and `map_tdlib_error(code: int, message: str) -> MappedTelegramError` in `app/errors.py`
  - `TdJsonBackend` Protocol (`create_client_id() -> int`, `send(client_id: int, query: dict[str, Any]) -> None`, `receive(timeout: float) -> dict[str, Any] | None`, `execute(query: dict[str, Any]) -> dict[str, Any] | None`) and `CtypesTdJsonBackend(library_path: str | None = None)` in `app/tdlib_backend.py`

- [ ] **Step 1: Write the failing test in `services/tdlib-service/tests/test_errors.py`**

```python
import pytest

from app.errors import map_tdlib_error


def test_map_flood_wait_extracts_retry_seconds():
    err = map_tdlib_error(420, "Too Many Requests: retry after 47")
    assert err.error_code == "FLOOD_WAIT"
    assert err.retry_after_seconds == 47

    err2 = map_tdlib_error(420, "FLOOD_WAIT_120")
    assert err2.error_code == "FLOOD_WAIT"
    assert err2.retry_after_seconds == 120


@pytest.mark.parametrize(
    ("code", "message", "expected"),
    [
        (400, "PEER_FLOOD", "PEER_FLOOD"),
        (400, "USER_RESTRICTED", "USER_RESTRICTED"),
        (401, "SESSION_REVOKED", "SESSION_REVOKED"),
        (401, "AUTH_KEY_UNREGISTERED", "AUTH_KEY_UNREGISTERED"),
        (403, "CHAT_WRITE_FORBIDDEN", "CHAT_WRITE_FORBIDDEN"),
        (400, "USER_BANNED_IN_CHANNEL", "USER_BANNED_IN_CHANNEL"),
        (400, "CHANNEL_PRIVATE", "CHANNEL_PRIVATE"),
        (400, "TOPIC_CLOSED", "TOPIC_CLOSED"),
        (400, "CHAT_FORWARDS_RESTRICTED", "PROTECTED_CONTENT"),
        (400, "MESSAGE_ID_INVALID", "MESSAGE_NOT_FOUND"),
        (400, "SCHEDULE_TOO_MUCH", "SCHEDULE_TOO_MUCH"),
        (400, "SCHEDULE_DATE_INVALID", "SCHEDULE_DATE_INVALID"),
        (500, "Something unexpected", "TDLIB_ERROR"),
    ],
)
def test_map_known_and_unknown_tdlib_errors(code: int, message: str, expected: str):
    mapped = map_tdlib_error(code, message)
    assert mapped.error_code == expected
    assert mapped.retry_after_seconds is None
```

- [ ] **Step 2: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_errors.py -v`
Expected: FAIL with `ModuleNotFoundError: No module named 'app.errors'`

- [ ] **Step 3: Implement `errors.py` and `tdlib_backend.py`**

Implement:
- `services/tdlib-service/app/errors.py`: regex extraction for `FLOOD_WAIT_(\d+)` and `retry after (\d+)`, deterministic mapping covering every error code in Spec Section 8.3 (including TDLib's `CHAT_FORWARDS_RESTRICTED` -> `PROTECTED_CONTENT` and `MESSAGE_ID_INVALID` / `Message not found` -> `MESSAGE_NOT_FOUND`), sanitizing `error_detail` to max 300 chars.
- `services/tdlib-service/app/tdlib_backend.py`: `TdJsonBackend` `typing.Protocol` and `CtypesTdJsonBackend` loading `libtdjson.so` / `tdjson.dll` via `ctypes.CDLL`, configuring `argtypes`/`restype` for `td_create_client_id`, `td_send`, `td_receive`, `td_execute`, and setting TDLib log verbosity to 1 (`setLogVerbosityLevel`) on init so TDLib C++ stdout never leaks secrets.

- [ ] **Step 4: Run test to verify it passes**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_errors.py -v`
Expected: 14 passed

- [ ] **Step 5: Commit**

```bash
git add services/tdlib-service/app/errors.py services/tdlib-service/app/tdlib_backend.py services/tdlib-service/tests/test_errors.py
git commit -m "feat(tdlib-service): add Telegram error mapper and ctypes libtdjson backend"
```

---

### Task 3: Per-Account `ClientManager`, Auth Flow, Isolation & Webhook Emitter

**Files:**
- Create: `services/tdlib-service/app/webhook.py`
- Create: `services/tdlib-service/app/client_manager.py`
- Create: `services/tdlib-service/tests/conftest.py`
- Test: `services/tdlib-service/tests/test_client_manager_auth.py`

**Interfaces:**
- Consumes: `Settings` (`app/config.py`), `sign_webhook_payload` (`app/security.py`), `TdJsonBackend` (`app/tdlib_backend.py`), `map_tdlib_error` (`app/errors.py`).
- Produces:
  - `WebhookDispatcher(webhook_url: str, webhook_secret: str, transport: httpx.AsyncBaseTransport | None = None)` with `async def emit(event: str, account_id: str, payload: dict[str, Any]) -> bool` in `app/webhook.py`
  - `AccountSessionState` dataclass (`account_id: str`, `client_id: int`, `auth_status: str`, `telegram_user_id: int | None`, `username: str | None`) in `app/client_manager.py`
  - `ClientManager(backend: TdJsonBackend, settings: Settings, webhook: WebhookDispatcher)` with:
    - `start() -> None` / `stop() -> None`
    - `list_active_accounts() -> list[dict[str, Any]]`
    - `get_session(account_id: UUID) -> AccountSessionState | None`
    - `async def connect_account(account_id: UUID, encryption_key_b64: str) -> AccountSessionState`
    - `async def submit_phone(account_id: UUID, phone_number: str) -> AccountSessionState`
    - `async def submit_code(account_id: UUID, code: str) -> AccountSessionState`
    - `async def submit_password(account_id: UUID, password: str) -> AccountSessionState`
    - `async def disconnect_account(account_id: UUID) -> bool`
    - `async def logout_account(account_id: UUID) -> bool`
    - `async def send_request(account_id: UUID, query: dict[str, Any], timeout: float | None = None) -> dict[str, Any]`
    - `register_update_handler(handler: Callable[[str, dict[str, Any]], Awaitable[None]]) -> None`

- [ ] **Step 1: Write `services/tdlib-service/tests/conftest.py` (FakeTdBackend) and failing test in `services/tdlib-service/tests/test_client_manager_auth.py`**

Build a deterministic `FakeTdBackend` in `conftest.py` using a thread-safe queue so `ClientManager`'s real receiver loop and `@extra` correlation run unchanged during tests. Write failing tests:

```python
from pathlib import Path
from uuid import uuid4

import pytest

from app.client_manager import ClientManager
from app.webhook import WebhookDispatcher


@pytest.mark.asyncio
async def test_connect_and_full_auth_flow_isolates_disk_and_never_writes_key(
    fake_backend, test_settings, webhook_recorder
):
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        key_b64 = "MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY="

        state = await manager.connect_account(acc_id, key_b64)
        assert state.auth_status == "awaiting_phone"

        state = await manager.submit_phone(acc_id, "+628123456789")
        assert state.auth_status == "awaiting_code"

        state = await manager.submit_code(acc_id, "55555")
        assert state.auth_status == "awaiting_password"

        state = await manager.submit_password(acc_id, "super-secret-2fa")
        assert state.auth_status == "ready"
        assert state.telegram_user_id == 900001

        session_dir = Path(test_settings.sessions_dir) / str(acc_id)
        assert (session_dir / "db").is_dir()
        assert (session_dir / "files").is_dir()
        for file_path in session_dir.rglob("*"):
            if file_path.is_file():
                assert key_b64 not in file_path.read_text(errors="ignore")
    finally:
        manager.stop()


@pytest.mark.asyncio
async def test_disconnect_preserves_session_files_while_logout_deletes_them(
    fake_backend, test_settings, webhook_recorder
):
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_a = uuid4()
        acc_b = uuid4()
        await manager.connect_account(acc_a, "a2V5LWE=")
        await manager.connect_account(acc_b, "a2V5LWI=")

        marker_a = Path(test_settings.sessions_dir) / str(acc_a) / "db" / "td.binlog"
        marker_b = Path(test_settings.sessions_dir) / str(acc_b) / "db" / "td.binlog"
        marker_a.write_text("encrypted-a")
        marker_b.write_text("encrypted-b")

        assert await manager.disconnect_account(acc_a) is True
        assert marker_a.exists()  # temporary disconnect preserves encrypted session
        assert marker_b.exists()  # account B untouched

        assert await manager.logout_account(acc_b) is True
        assert not (Path(test_settings.sessions_dir) / str(acc_b)).exists()
        assert marker_a.exists()  # account A still untouched
    finally:
        manager.stop()


@pytest.mark.asyncio
async def test_unexpected_session_revocation_marks_only_affected_account_and_emits_webhook(
    fake_backend, test_settings, webhook_recorder
):
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_a = uuid4()
        acc_b = uuid4()
        await manager.connect_account(acc_a, "a2V5LWE=")
        await manager.submit_phone(acc_a, "+628111")
        await manager.submit_code(acc_a, "11111")
        await manager.submit_password(acc_a, "pw1")

        await manager.connect_account(acc_b, "a2V5LWI=")
        await manager.submit_phone(acc_b, "+628222")
        await manager.submit_code(acc_b, "22222")
        await manager.submit_password(acc_b, "pw2")

        fake_backend.push_auth_revoked(manager.get_session(acc_a).client_id)
        await webhook_recorder.wait_for_event("auth_state_changed")

        assert manager.get_session(acc_a).auth_status == "revoked"
        assert manager.get_session(acc_b).auth_status == "ready"
        assert any(
            e["event"] == "auth_state_changed"
            and e["account_id"] == str(acc_a)
            and e["payload"]["auth_status"] == "revoked"
            for e in webhook_recorder.events
        )
    finally:
        manager.stop()
```

- [ ] **Step 2: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_client_manager_auth.py -v`
Expected: FAIL with `ModuleNotFoundError: No module named 'app.client_manager'`

- [ ] **Step 3: Implement `webhook.py` and `client_manager.py`**

Implement:
- `services/tdlib-service/app/webhook.py`: `WebhookDispatcher` posting JSON `{"event": ..., "account_id": ..., "payload": ...}` with `X-Timestamp` and `X-Signature-256`, catching HTTP/network exceptions without propagating them so receiver loop never crashes.
- `services/tdlib-service/app/client_manager.py`:
  - Strict `UUID` handling (session directory always `sessions_dir / str(account_id)` with `db/` and `files/` created cleanly).
  - Automatic TDLib handshake upon `updateAuthorizationState`: `authorizationStateWaitTdlibParameters` -> sends `setTdlibParameters` (with `database_directory`, `files_directory`, `database_encryption_key` from in-memory map, `api_id`, `api_hash`, `use_message_database=True`, `use_secret_chats=False`), maps TDLib states to Spec enum (`awaiting_phone`, `awaiting_code`, `awaiting_password`, `ready`, `disconnected`, `revoked`, `error`), calls `getMe` once `authorizationStateReady` arrives.
  - Unexpected `authorizationStateWaitPhoneNumber` or `authorizationStateClosed` while previously `ready` (and not initiated by `/disconnect` or `/logout`) transitions `auth_status = "revoked"` and emits `auth_state_changed` webhook.
  - `disconnect_account` calls TDLib `close` and keeps session directory; `logout_account` calls TDLib `logOut` and deletes `{sessions_dir}/{account_id}` with `shutil.rmtree(..., ignore_errors=True)`.

- [ ] **Step 4: Run test to verify it passes**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_client_manager_auth.py -v`
Expected: 3 passed

- [ ] **Step 5: Commit**

```bash
git add services/tdlib-service/app/webhook.py services/tdlib-service/app/client_manager.py services/tdlib-service/tests/conftest.py services/tdlib-service/tests/test_client_manager_auth.py
git commit -m "feat(tdlib-service): implement multi-account ClientManager, auth flow, and HMAC webhook emitter"
```

---

### Task 4: FastAPI Endpoints — Health, Auth, Chats, Forum Topics, Store Bot & Photo Messages

**Files:**
- Create: `services/tdlib-service/app/schemas.py`
- Create: `services/tdlib-service/app/main.py`
- Test: `services/tdlib-service/tests/test_chats_and_messages.py`

**Interfaces:**
- Consumes: `Settings`, `verify_internal_token`, `ClientManager`, `map_tdlib_error`.
- Produces:
  - `create_app(settings: Settings | None = None, backend: TdJsonBackend | None = None, webhook: WebhookDispatcher | None = None) -> FastAPI` in `app/main.py`
  - Authenticated HTTP endpoints (header `X-Internal-Token`; `GET /health` unauthenticated):
    - `GET /health`
    - `POST /accounts/{account_id}/connect`, `/auth/phone`, `/auth/code`, `/auth/password`, `/disconnect`, `/logout`
    - `GET /accounts/{account_id}/chats?query=&limit=100`
    - `GET /accounts/{account_id}/chats/{chat_id}/topics?query=&limit=100`
    - `POST /accounts/{account_id}/store-bot/resolve`
    - `GET /accounts/{account_id}/chats/{chat_id}/messages?limit=30&from_message_id=0`
    - `GET /accounts/{account_id}/chats/{chat_id}/messages/{message_id}/verify`
    - `GET /accounts/{account_id}/files/{file_id}/download`

- [ ] **Step 1: Write the failing test in `services/tdlib-service/tests/test_chats_and_messages.py`**

```python
from uuid import uuid4


def test_internal_token_guard_and_uuid_path_traversal_rejected(api_client):
    assert api_client.get("/health").status_code == 200

    unauth = api_client.get(f"/accounts/{uuid4()}/chats")
    assert unauth.status_code == 401

    traversal = api_client.post(
        "/accounts/..%2Fother/connect",
        headers={"X-Internal-Token": "test-internal-token"},
        json={"encryption_key_b64": "a2V5"},
    )
    assert traversal.status_code in (404, 422)


def test_chats_topics_store_bot_photo_filter_and_64bit_ids(api_client, ready_account_id):
    headers = {"X-Internal-Token": "test-internal-token"}
    supergroup_id = -1001987654321
    topic_id = 4294967296
    bot_chat_id = 777000123456
    photo_msg_id = 900719925474099

    chats = api_client.get(f"/accounts/{ready_account_id}/chats?query=LPM", headers=headers)
    assert chats.status_code == 200
    items = chats.json()["chats"]
    assert any(c["chat_id"] == supergroup_id and c["is_forum"] is True for c in items)

    topics = api_client.get(
        f"/accounts/{ready_account_id}/chats/{supergroup_id}/topics", headers=headers
    )
    assert topics.status_code == 200
    assert any(t["topic_id"] == topic_id and t["title"] == "Lapak Promo" for t in topics.json()["topics"])

    resolved = api_client.post(
        f"/accounts/{ready_account_id}/store-bot/resolve",
        headers=headers,
        json={"bot_username": "@rajahemat_bot"},
    )
    assert resolved.status_code == 200
    assert resolved.json()["chat_id"] == bot_chat_id

    msgs = api_client.get(
        f"/accounts/{ready_account_id}/chats/{bot_chat_id}/messages?limit=30",
        headers=headers,
    )
    assert msgs.status_code == 200
    msg_list = msgs.json()["messages"]
    # Only photo messages returned (text-only and video excluded in V1)
    assert len(msg_list) == 1
    assert msg_list[0]["message_id"] == photo_msg_id
    assert msg_list[0]["can_be_forwarded"] is True
    assert msg_list[0]["photo_file_id"] == 55001

    verify = api_client.get(
        f"/accounts/{ready_account_id}/chats/{bot_chat_id}/messages/{photo_msg_id}/verify",
        headers=headers,
    )
    assert verify.status_code == 200
    assert verify.json() == {"exists": True, "can_be_forwarded": True, "has_photo": True}

    dl = api_client.get(
        f"/accounts/{ready_account_id}/files/55001/download", headers=headers
    )
    assert dl.status_code == 200
    assert dl.content.startswith(b"\xff\xd8\xff")
```

- [ ] **Step 2: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_chats_and_messages.py -v`
Expected: FAIL with `ModuleNotFoundError: No module named 'app.main'`

- [ ] **Step 3: Implement `schemas.py` and `main.py` (endpoints above)**

Implement:
- `services/tdlib-service/app/schemas.py`: Pydantic v2 models for all Spec Section 7.3 payloads using `UUID` for `account_id` and `int` (arbitrary precision in Python, 64-bit safe) for Telegram IDs.
- `services/tdlib-service/app/main.py`: FastAPI `create_app(...)` with lifespan starting/stopping `ClientManager`, `Depends(require_internal_token)` on all account routes, `GET /chats` using `getChats` + `getChat` filtering to basic groups & supergroups (`is_channel == False`), `GET /topics` calling `getForumTopics`, `POST /store-bot/resolve` calling `searchPublicChat`, `GET /messages` calling `getChatHistory` and returning **only** `content["@type"] == "messagePhoto"` items, `GET /verify` calling `getMessage`, and `GET /files/{file_id}/download` calling `downloadFile(..., synchronous=True)` and streaming bytes with `image/jpeg` (or detected media type).

- [ ] **Step 4: Run test to verify it passes**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_chats_and_messages.py -v`
Expected: 2 passed

- [ ] **Step 5: Commit**

```bash
git add services/tdlib-service/app/schemas.py services/tdlib-service/app/main.py services/tdlib-service/tests/conftest.py services/tdlib-service/tests/test_chats_and_messages.py
git commit -m "feat(tdlib-service): add health, auth, chats, forum topics, photo messages, and download endpoints"
```

---

### Task 5: Native Forward, Scheduled Send, Cancellation & Async Webhook Updates

**Files:**
- Modify: `services/tdlib-service/app/client_manager.py`
- Modify: `services/tdlib-service/app/schemas.py`
- Modify: `services/tdlib-service/app/main.py`
- Test: `services/tdlib-service/tests/test_forward_schedule_cancel.py`

**Interfaces:**
- Consumes: `ClientManager.send_request`, `WebhookDispatcher.emit`, `map_tdlib_error`.
- Produces:
  - `POST /accounts/{account_id}/forward` -> `ForwardResponse(accepted: bool, temp_message_id: int | None, scheduled_message_id: int | None, error_code: str | None, retry_after_seconds: int | None, error_detail: str | None)`
  - `POST /accounts/{account_id}/scheduled/cancel` -> `CancelScheduledResponse(cancelled: bool, already_missing: bool, error_code: str | None)`
  - Async TDLib update forwarding to webhook for: `message_send_succeeded`, `message_send_failed`, `scheduled_message_published`, `scheduled_message_deleted`.

- [ ] **Step 1: Write the failing test in `services/tdlib-service/tests/test_forward_schedule_cancel.py`**

```python
import pytest


def test_native_forward_immediate_and_scheduled_with_topic(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    supergroup_id = -1001987654321
    topic_id = 4294967296

    res_now = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": 777000123456,
            "message_id": 900719925474099,
            "to_chat_id": supergroup_id,
            "topic_id": topic_id,
        },
    )
    assert res_now.status_code == 200
    body = res_now.json()
    assert body["accepted"] is True
    assert body["temp_message_id"] is not None
    last_q = fake_backend.last_query("forwardMessages")
    assert last_q["send_copy"] is False
    assert last_q["message_thread_id"] == topic_id
    assert "scheduling_state" not in (last_q.get("options") or {})

    res_sched = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": 777000123456,
            "message_id": 900719925474099,
            "to_chat_id": supergroup_id,
            "schedule_date_utc": 1_900_000_000,
        },
    )
    assert res_sched.status_code == 200
    assert res_sched.json()["accepted"] is True
    sched_q = fake_backend.last_query("forwardMessages")
    assert sched_q["send_copy"] is False
    assert sched_q["options"]["scheduling_state"] == {
        "@type": "messageSchedulingStateSendAtDate",
        "send_date": 1_900_000_000,
    }


def test_forward_maps_flood_wait_and_protected_content(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.fail_next_forward(420, "FLOOD_WAIT_35")
    res = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": 777000123456,
            "message_id": 900719925474099,
            "to_chat_id": -1001987654321,
        },
    )
    assert res.status_code == 200
    assert res.json()["accepted"] is False
    assert res.json()["error_code"] == "FLOOD_WAIT"
    assert res.json()["retry_after_seconds"] == 35


def test_cancel_scheduled_distinguishes_deleted_vs_already_missing(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.seed_scheduled_message(-1001987654321, 88001)

    ok = api_client.post(
        f"/accounts/{ready_account_id}/scheduled/cancel",
        headers=headers,
        json={"chat_id": -1001987654321, "scheduled_message_id": 88001},
    )
    assert ok.status_code == 200
    assert ok.json() == {"cancelled": True, "already_missing": False, "error_code": None}

    missing = api_client.post(
        f"/accounts/{ready_account_id}/scheduled/cancel",
        headers=headers,
        json={"chat_id": -1001987654321, "scheduled_message_id": 88001},
    )
    assert missing.status_code == 200
    assert missing.json()["cancelled"] is False
    assert missing.json()["already_missing"] is True


@pytest.mark.asyncio
async def test_webhook_failure_never_crashes_update_loop(
    fake_backend, test_settings, failing_webhook_dispatcher
):
    from uuid import uuid4
    from app.client_manager import ClientManager

    manager = ClientManager(fake_backend, test_settings, failing_webhook_dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5")
        client_id = manager.get_session(acc_id).client_id
        # Push a send-succeeded update while Laravel webhook returns HTTP 500
        fake_backend.push_update(
            client_id,
            {
                "@type": "updateMessageSendSucceeded",
                "old_message_id": 1001,
                "message": {
                    "id": 2002,
                    "chat_id": -1001987654321,
                    "scheduling_state": None,
                },
            },
        )
        # Subsequent request on the same client must still work cleanly
        res = await manager.send_request(acc_id, {"@type": "getMe"})
        assert res["@type"] == "user"
    finally:
        manager.stop()
```

- [ ] **Step 2: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_forward_schedule_cancel.py -v`
Expected: FAIL (404 on `/forward` and `/scheduled/cancel`)

- [ ] **Step 3: Implement `/forward`, `/scheduled/cancel`, and TDLib update-to-webhook routing**

Implement:
- `POST /accounts/{account_id}/forward`: calls TDLib `forwardMessages` with `chat_id=to_chat_id`, `from_chat_id=from_chat_id`, `message_ids=[message_id]`, `send_copy=False`, `remove_caption=False`, optional `message_thread_id=topic_id`, and `options={"@type": "messageSendOptions", "scheduling_state": {"@type": "messageSchedulingStateSendAtDate", "send_date": schedule_date_utc}}` when scheduled. Extracts `temp_message_id` (and `scheduled_message_id` if already confirmed) or maps TDLib error via `map_tdlib_error`.
- `POST /accounts/{account_id}/scheduled/cancel`: first checks `getChatScheduledMessages(chat_id)` to detect `already_missing` cleanly before calling `deleteMessages(chat_id, [scheduled_message_id], revoke=True)`. Records the cancelled ID in a short-lived in-memory set (`client_initiated_cancellations`) so the subsequent `updateDeleteMessages` is not misreported as an external `scheduled_message_deleted`.
- Update handlers in `ClientManager`: translate `updateMessageSendSucceeded`, `updateMessageSendFailed`, `updateNewMessage` (outgoing scheduled publication), and non-self-initiated `updateDeleteMessages` into HMAC-signed webhook payloads dispatched asynchronously without blocking or crashing the receiver loop.

- [ ] **Step 4: Run test to verify it passes**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_forward_schedule_cancel.py -v`
Expected: 4 passed

- [ ] **Step 5: Commit**

```bash
git add services/tdlib-service/app/client_manager.py services/tdlib-service/app/schemas.py services/tdlib-service/app/main.py services/tdlib-service/tests/conftest.py services/tdlib-service/tests/test_forward_schedule_cancel.py
git commit -m "feat(tdlib-service): implement native forward, scheduled send, cancel, and webhook updates"
```

---

### Task 6: Reconciliation Endpoint, Docker Build Stack & Live Stage-1 Verification Script

**Files:**
- Modify: `services/tdlib-service/app/schemas.py`
- Modify: `services/tdlib-service/app/main.py`
- Create: `docker/tdlib-base/Dockerfile`
- Create: `docker/tdlib-service/Dockerfile`
- Create: `docker-compose.yml`
- Create: `services/tdlib-service/scripts/verify_stage1_live.py`
- Test: `services/tdlib-service/tests/test_reconcile.py`

**Interfaces:**
- Consumes: `ClientManager.send_request`.
- Produces:
  - `POST /accounts/{account_id}/reconcile` -> `ReconcileResponse(evidence: Literal["still_scheduled", "confirmed_sent", "inconclusive"], sent_message_id: int | None)`
  - Production-ready `docker/tdlib-base/Dockerfile`, `docker/tdlib-service/Dockerfile`, `docker-compose.yml`
  - Interactive Stage-1 live Telegram verification CLI `services/tdlib-service/scripts/verify_stage1_live.py`

- [ ] **Step 1: Write the failing test in `services/tdlib-service/tests/test_reconcile.py`**

```python
def test_reconcile_still_scheduled(api_client, fake_backend, ready_account_id):
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.seed_scheduled_message(-1001987654321, 99001)

    res = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": -1001987654321,
            "scheduled_message_id": 99001,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 50,
        },
    )
    assert res.status_code == 200
    assert res.json() == {"evidence": "still_scheduled", "sent_message_id": None}


def test_reconcile_confirmed_sent_requires_sender_topic_window_and_caption(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    chat_id = -1001987654321
    topic_id = 4294967296

    # Non-matching distractors: wrong sender, wrong topic, outside time window
    fake_backend.seed_history_messages(
        chat_id,
        [
            {
                "id": 7001,
                "sender_user_id": 111111,  # wrong sender
                "date": 1_800_000_010,
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
            {
                "id": 7002,
                "sender_user_id": 900001,
                "date": 1_800_000_010,
                "topic_id": 99999,  # wrong topic
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
            {
                "id": 7003,
                "sender_user_id": 900001,
                "date": 1_800_000_500,  # > +300s outside window
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
        ],
    )

    inconclusive = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "topic_id": topic_id,
            "scheduled_message_id": 99002,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 100,
        },
    )
    assert inconclusive.status_code == 200
    assert inconclusive.json() == {"evidence": "inconclusive", "sent_message_id": None}
    assert fake_backend.last_query("getChatHistory")["limit"] == 100

    # Now add the genuine published message
    fake_backend.seed_history_messages(
        chat_id,
        [
            {
                "id": 7004,
                "sender_user_id": 900001,
                "date": 1_800_000_025,
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            }
        ],
    )
    confirmed = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "topic_id": topic_id,
            "scheduled_message_id": 99002,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 50,
        },
    )
    assert confirmed.status_code == 200
    assert confirmed.json() == {"evidence": "confirmed_sent", "sent_message_id": 7004}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests/test_reconcile.py -v`
Expected: FAIL (404 on `/reconcile`)

- [ ] **Step 3: Implement `/reconcile`, Dockerfiles, `docker-compose.yml`, and `verify_stage1_live.py`**

Implement:
- `POST /accounts/{account_id}/reconcile`:
  1. If `scheduled_message_id` is provided, call `getChatScheduledMessages(chat_id)`; if present -> return `evidence="still_scheduled"`.
  2. Call `getChatHistory(chat_id, limit=min(max(history_limit, 1), 100))` and check each message against ALL criteria:
     - `sender_id` matches `sender_user_id`
     - `expected_after_utc - 60 <= message.date <= expected_after_utc + 300`
     - If `topic_id is not None`: `message.message_thread_id == topic_id`
     - If `source_caption_prefix` is non-empty: normalized message caption starts with or contains normalized `source_caption_prefix`
  3. Return `confirmed_sent` with `sent_message_id` on match, otherwise `inconclusive`.
- `docker/tdlib-base/Dockerfile`: Multi-stage Debian bookworm build compiling a modern pinned TDLib 1.8.x commit (`ARG TDLIB_COMMIT`, >= 1.8.29 so `getForumTopics`, `message_thread_id`, and scheduled messages are supported; verified and locked during Stage-1 live check) into `/usr/local/lib/libtdjson.so`.
- `docker/tdlib-service/Dockerfile`: Layered on `rajahemat-tdlib-base`, installing Python 3.12 + `pyproject.toml` deps, running `uvicorn app.main:app --host 0.0.0.0 --port 8000 --workers 1` as non-root user.
- `docker-compose.yml`: `postgres` (PostgreSQL 16) + `tdlib-service` on `internal_net` with persistent volumes `pg_data` and `tdlib_sessions` (ready to add `web`, `worker`, `scheduler`, `caddy` in Tahap 2–4).
- `services/tdlib-service/scripts/verify_stage1_live.py`: Interactive script guiding the owner through the Stage-1 Acceptance Gate against real Telegram (connect + phone/OTP/2FA -> resolve store bot -> pick latest photo promo -> immediate forward to test group + forum topic -> scheduled forward +5 min -> cancel test -> print exact TDLib JSON contract observations).

- [ ] **Step 4: Run full Stage-1 test suite**

Run: `services\tdlib-service\.venv\Scripts\pytest.exe services/tdlib-service/tests -v`
Expected: ALL tests pass (0 failed)

- [ ] **Step 5: Commit**

```bash
git add services/tdlib-service/app/schemas.py services/tdlib-service/app/main.py services/tdlib-service/tests/conftest.py services/tdlib-service/tests/test_reconcile.py docker/tdlib-base/Dockerfile docker/tdlib-service/Dockerfile docker-compose.yml services/tdlib-service/scripts/verify_stage1_live.py
git commit -m "feat(tdlib-service): add reconcile endpoint, Docker build stack, and Stage-1 live verification script"
```
