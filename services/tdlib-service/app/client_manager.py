from __future__ import annotations

import asyncio
from collections.abc import Awaitable, Callable
from dataclasses import dataclass, field
import logging
from pathlib import Path
import shutil
import threading
from typing import Any
from uuid import UUID, uuid4

from app.config import Settings
from app.errors import map_tdlib_error
from app.tdlib_backend import TdJsonBackend
from app.webhook import WebhookDispatcher

logger = logging.getLogger("tdlib_service.client_manager")

UpdateHandler = Callable[[str, dict[str, Any]], Awaitable[None]]

_TDLIB_AUTH_STATE_MAP: dict[str, str] = {
    "authorizationStateWaitTdlibParameters": "connecting",
    "authorizationStateWaitPhoneNumber": "awaiting_phone",
    "authorizationStateWaitCode": "awaiting_code",
    "authorizationStateWaitPassword": "awaiting_password",
    "authorizationStateReady": "ready",
    "authorizationStateLoggingOut": "disconnected",
    "authorizationStateClosing": "disconnected",
    "authorizationStateClosed": "disconnected",
}


def extract_message_topic_id(msg: dict[str, Any]) -> int | None:
    """Extract forum topic ID across both modern TDLib (`topic_id`) and legacy (`message_thread_id`)."""
    topic_obj = msg.get("topic_id")
    if isinstance(topic_obj, dict):
        if topic_obj.get("@type") == "messageTopicForum" and topic_obj.get("forum_topic_id"):
            return int(topic_obj["forum_topic_id"])
        return None
    thread_id = msg.get("message_thread_id")
    if thread_id:
        return int(thread_id)
    return None


class AccountNotConnectedError(RuntimeError):
    """Raised when an operation targets an account with no active TDLib client."""


class TdLibRequestError(RuntimeError):
    """Raised when TDLib responds with an @type=error object."""

    def __init__(self, code: int, message: str) -> None:
        self.code = code
        self.raw_message = message
        self.mapped = map_tdlib_error(code, message)
        super().__init__(f"{self.mapped.error_code}: {self.mapped.error_detail}")


_MAX_PENDING_UPDATE_TASKS = 500
_MAX_CANCELS_PER_ACCOUNT = 2000
_STORAGE_OPTIMIZE_INTERVAL_SECONDS = 1800.0

_HANDLED_ALWAYS_EVENTS: frozenset[str] = frozenset(
    {
        "updateAuthorizationState",
        "updateMessageSendSucceeded",
        "updateMessageSendFailed",
    }
)


@dataclass
class AccountSessionState:
    account_id: str
    client_id: int
    auth_status: str = "connecting"
    telegram_user_id: int | None = None
    username: str | None = None
    _auth_event: asyncio.Event = field(default_factory=asyncio.Event, repr=False)
    _closed_event: asyncio.Event = field(default_factory=asyncio.Event, repr=False)
    _update_lock: asyncio.Lock = field(default_factory=asyncio.Lock, repr=False)


class ClientManager:
    """Manages isolated per-account TDLib clients, receiver loop, and update routing."""

    def __init__(
        self,
        backend: TdJsonBackend,
        settings: Settings,
        webhook: WebhookDispatcher,
    ) -> None:
        self._backend = backend
        self._settings = settings
        self._webhook = webhook

        self._sessions: dict[str, AccountSessionState] = {}
        self._client_to_account: dict[int, str] = {}
        self._encryption_keys: dict[str, str] = {}
        self._expected_close: set[str] = set()
        self._client_initiated_cancels: dict[str, set[tuple[int, int]]] = {}

        self._pending: dict[str, tuple[asyncio.AbstractEventLoop, asyncio.Future[dict[str, Any]]]] = {}
        self._pending_lock = threading.Lock()
        self._update_handlers: list[UpdateHandler] = []
        self._background_tasks: set[asyncio.Task[Any]] = set()

        self._loop: asyncio.AbstractEventLoop | None = None
        self._stop_event = threading.Event()
        self._receiver_thread: threading.Thread | None = None
        self._maintenance_task: asyncio.Task[Any] | None = None
        self._dropped_update_count: int = 0

    def start(self) -> None:
        if self._receiver_thread and self._receiver_thread.is_alive():
            return
        try:
            self._loop = asyncio.get_running_loop()
        except RuntimeError:
            self._loop = None
        self._stop_event.clear()
        self._receiver_thread = threading.Thread(
            target=self._receive_loop, name="tdlib-receiver", daemon=True
        )
        self._receiver_thread.start()
        if self._loop is not None and (
            self._maintenance_task is None or self._maintenance_task.done()
        ):
            self._maintenance_task = self._loop.create_task(self._periodic_storage_optimize())

    def stop(self) -> None:
        self._stop_event.set()
        if self._maintenance_task is not None and not self._maintenance_task.done():
            self._maintenance_task.cancel()
        self._maintenance_task = None
        if self._receiver_thread and self._receiver_thread.is_alive():
            self._receiver_thread.join(timeout=2.0)
        self._receiver_thread = None
        self._encryption_keys.clear()

    def register_update_handler(self, handler: UpdateHandler) -> None:
        self._update_handlers.append(handler)

    def mark_client_initiated_cancel(self, account_id: UUID, chat_id: int, message_id: int) -> None:
        bucket = self._client_initiated_cancels.setdefault(str(account_id), set())
        if len(bucket) >= _MAX_CANCELS_PER_ACCOUNT:
            bucket.clear()
        bucket.add((chat_id, message_id))

    def unmark_client_initiated_cancel(self, account_id: UUID, chat_id: int, message_id: int) -> None:
        bucket = self._client_initiated_cancels.get(str(account_id))
        if bucket:
            bucket.discard((chat_id, message_id))

    def consume_client_initiated_cancel(self, account_id: str, chat_id: int, message_id: int) -> bool:
        bucket = self._client_initiated_cancels.get(account_id)
        if not bucket or (chat_id, message_id) not in bucket:
            return False
        bucket.discard((chat_id, message_id))
        return True

    def get_session(self, account_id: UUID) -> AccountSessionState | None:
        return self._sessions.get(str(account_id))

    def list_active_accounts(self) -> list[dict[str, Any]]:
        return [
            {
                "account_id": s.account_id,
                "auth_status": s.auth_status,
                "telegram_user_id": s.telegram_user_id,
                "username": s.username,
            }
            for s in self._sessions.values()
        ]

    def _account_dir(self, account_id: UUID) -> Path:
        base = Path(self._settings.sessions_dir).resolve()
        target = (base / str(account_id)).resolve()
        if base not in target.parents:
            raise ValueError("Invalid account session path")
        return target

    def _ensure_loop(self) -> asyncio.AbstractEventLoop:
        running = asyncio.get_running_loop()
        if self._loop is None:
            self._loop = running
        return running

    def _receive_loop(self) -> None:
        while not self._stop_event.is_set():
            try:
                event = self._backend.receive(0.2)
            except Exception as exc:
                logger.error(
                    "td_receive error",
                    extra={"context": {"error": type(exc).__name__}},
                )
                continue

            if not event:
                continue

            extra = event.get("@extra")
            if extra is not None:
                with self._pending_lock:
                    waiter = self._pending.pop(str(extra), None)
                if waiter is not None:
                    loop, fut = waiter
                    if not fut.done():
                        loop.call_soon_threadsafe(fut.set_result, event)
                    continue

            client_id = event.get("@client_id")
            if client_id is None:
                continue
            cid = int(client_id)
            if not self._should_dispatch_update(cid, event):
                continue
            if self._loop is not None and not self._loop.is_closed():
                self._loop.call_soon_threadsafe(self._schedule_update, cid, event)

    def _should_dispatch_update(self, client_id: int, event: dict[str, Any]) -> bool:
        """Drop high-volume noisy TDLib group updates before touching the asyncio loop."""
        if self._update_handlers:
            return True

        etype = event.get("@type")
        if etype in _HANDLED_ALWAYS_EVENTS:
            return True

        if etype == "updateDeleteMessages":
            return bool(event.get("is_permanent", False) and not event.get("from_cache", False))

        if etype == "updateNewMessage":
            msg = event.get("message")
            if not isinstance(msg, dict):
                return False
            if msg.get("sending_state") is not None or msg.get("scheduling_state") is not None:
                return False
            content = msg.get("content")
            if not isinstance(content, dict) or content.get("@type") != "messagePhoto":
                return False
            sender = msg.get("sender_id")
            if not isinstance(sender, dict) or sender.get("@type") != "messageSenderUser":
                return False
            account_id = self._client_to_account.get(client_id)
            session = self._sessions.get(account_id) if account_id else None
            if session is None or session.telegram_user_id is None:
                return False
            return sender.get("user_id") == session.telegram_user_id

        return False

    def _schedule_update(self, client_id: int, event: dict[str, Any]) -> None:
        if (
            len(self._background_tasks) >= _MAX_PENDING_UPDATE_TASKS
            and event.get("@type") != "updateAuthorizationState"
        ):
            self._dropped_update_count += 1
            if self._dropped_update_count == 1 or self._dropped_update_count % 100 == 0:
                logger.warning(
                    "dropped tdlib update due to backpressure",
                    extra={
                        "context": {
                            "client_id": client_id,
                            "event_type": event.get("@type"),
                            "pending_tasks": len(self._background_tasks),
                            "total_dropped": self._dropped_update_count,
                        }
                    },
                )
            return
        task = asyncio.create_task(self._handle_update(client_id, event))
        self._background_tasks.add(task)
        task.add_done_callback(self._background_tasks.discard)

    async def _periodic_storage_optimize(self) -> None:
        try:
            while not self._stop_event.is_set():
                await asyncio.sleep(_STORAGE_OPTIMIZE_INTERVAL_SECONDS)
                for session in list(self._sessions.values()):
                    if session.auth_status != "ready":
                        continue
                    try:
                        await self._send_on_client(
                            session.client_id,
                            {
                                "@type": "optimizeStorage",
                                "size": 50 * 1024 * 1024,
                                "ttl": 3600,
                                "count": 200,
                                "immunity_delay": 600,
                                "return_deleted_file_statistics": False,
                                "chat_limit": 20,
                            },
                            timeout=10.0,
                        )
                    except Exception:
                        pass
        except asyncio.CancelledError:
            return

    async def _handle_update(self, client_id: int, event: dict[str, Any]) -> None:
        account_id = self._client_to_account.get(client_id)
        if not account_id:
            return
        session = self._sessions.get(account_id)
        if not session or session.client_id != client_id:
            return

        async with session._update_lock:
            if session.client_id != client_id:
                return
            await self._dispatch_account_update(session, event)

    async def _dispatch_account_update(
        self, session: AccountSessionState, event: dict[str, Any]
    ) -> None:
        account_id = session.account_id
        etype = event.get("@type")

        if etype == "updateAuthorizationState":
            await self._handle_auth_state_update(session, event.get("authorization_state") or {})
            return

        if etype == "updateMessageSendSucceeded":
            msg = event.get("message") or {}
            await self._webhook.emit(
                "message_send_succeeded",
                account_id,
                {
                    "chat_id": msg.get("chat_id"),
                    "old_message_id": event.get("old_message_id"),
                    "new_message_id": msg.get("id"),
                    "is_scheduled": msg.get("scheduling_state") is not None,
                },
            )
        elif etype == "updateMessageSendFailed":
            msg = event.get("message") or {}
            err = event.get("error") or {}
            mapped = map_tdlib_error(int(err.get("code", 0)), str(err.get("message", "")))
            await self._webhook.emit(
                "message_send_failed",
                account_id,
                {
                    "chat_id": msg.get("chat_id"),
                    "old_message_id": event.get("old_message_id"),
                    "error_code": mapped.error_code,
                    "retry_after_seconds": mapped.retry_after_seconds,
                    "error_message": mapped.error_detail,
                },
            )
        elif etype == "updateNewMessage":
            msg = event.get("message") or {}
            sender = msg.get("sender_id") or {}
            content = msg.get("content") or {}
            if (
                session.telegram_user_id is not None
                and sender.get("@type") == "messageSenderUser"
                and sender.get("user_id") == session.telegram_user_id
                and msg.get("sending_state") is None
                and msg.get("scheduling_state") is None
                and content.get("@type") == "messagePhoto"
            ):
                caption = (content.get("caption") or {}).get("text", "")
                await self._webhook.emit(
                    "scheduled_message_published",
                    account_id,
                    {
                        "chat_id": msg.get("chat_id"),
                        "message_id": msg.get("id"),
                        "topic_id": extract_message_topic_id(msg),
                        "date_utc": msg.get("date"),
                        "caption": caption,
                    },
                )
        elif etype == "updateDeleteMessages":
            if event.get("from_cache", False) or not event.get("is_permanent", False):
                return
            chat_id = int(event.get("chat_id", 0))
            raw_ids = [int(mid) for mid in event.get("message_ids", [])]
            external_ids = [
                mid
                for mid in raw_ids
                if not self.consume_client_initiated_cancel(account_id, chat_id, mid)
            ]
            if external_ids:
                await self._webhook.emit(
                    "scheduled_message_deleted",
                    account_id,
                    {"chat_id": chat_id, "message_ids": external_ids},
                )

        for handler in list(self._update_handlers):
            try:
                await handler(account_id, event)
            except Exception as exc:
                logger.error(
                    "custom update handler failed",
                    extra={"context": {"account_id": account_id, "error": type(exc).__name__}},
                )

    async def _handle_auth_state_update(
        self, session: AccountSessionState, auth_state: dict[str, Any]
    ) -> None:
        td_type = str(auth_state.get("@type", ""))
        prev_status = session.auth_status

        if td_type == "authorizationStateClosed":
            session._closed_event.set()

        if td_type == "authorizationStateWaitTdlibParameters":
            key_b64 = self._encryption_keys.get(session.account_id, "")
            acc_dir = self._account_dir(UUID(session.account_id))
            (acc_dir / "db").mkdir(parents=True, exist_ok=True)
            (acc_dir / "files").mkdir(parents=True, exist_ok=True)
            try:
                await self._send_on_client(
                    session.client_id,
                    {
                        "@type": "setTdlibParameters",
                        "use_test_dc": False,
                        "database_directory": str(acc_dir / "db"),
                        "files_directory": str(acc_dir / "files"),
                        "database_encryption_key": key_b64,
                        "use_file_database": True,
                        "use_chat_info_database": True,
                        # Keep chat/user metadata cached without persisting gigabytes of
                        # incoming public LPM group message history into db.sqlite.
                        "use_message_database": False,
                        "use_secret_chats": False,
                        "api_id": self._settings.telegram_api_id,
                        "api_hash": self._settings.telegram_api_hash,
                        "system_language_code": "id",
                        "device_model": "Rajahemat Server",
                        "system_version": "Linux",
                        "application_version": "1.0.0",
                    },
                )
            except TdLibRequestError as exc:
                logger.error(
                    "setTdlibParameters failed",
                    extra={
                        "context": {
                            "account_id": session.account_id,
                            "error_code": exc.mapped.error_code,
                            "error_detail": exc.mapped.error_detail,
                        }
                    },
                )
                session.auth_status = "error"
                session._auth_event.set()
            return

        new_status = _TDLIB_AUTH_STATE_MAP.get(td_type, "error")

        if (
            prev_status == "ready"
            and td_type in ("authorizationStateWaitPhoneNumber", "authorizationStateClosed")
            and session.account_id not in self._expected_close
        ):
            new_status = "revoked"

        # Fetch getMe BEFORE transitioning session.auth_status to "ready" so callers never observe
        # auth_status=="ready" with telegram_user_id=None.
        if new_status == "ready":
            for option_name in (
                "ignore_inline_thumbnails",
                "disable_network_statistics",
                "disable_animated_emoji",
                "use_storage_optimizer",
            ):
                try:
                    await self._send_on_client(
                        session.client_id,
                        {
                            "@type": "setOption",
                            "name": option_name,
                            "value": {"@type": "optionValueBoolean", "value": True},
                        },
                    )
                except Exception as exc:
                    logger.warning(
                        "failed to enable tdlib memory/storage option",
                        extra={
                            "context": {
                                "account_id": session.account_id,
                                "option": option_name,
                                "error": type(exc).__name__,
                            }
                        },
                    )
            try:
                me = await self._send_on_client(session.client_id, {"@type": "getMe"})
                session.telegram_user_id = int(me["id"])
                usernames = me.get("usernames") or {}
                session.username = usernames.get("editable_username") or me.get("username")
            except Exception as exc:
                logger.warning(
                    "failed to fetch getMe on ready",
                    extra={"context": {"account_id": session.account_id, "error": type(exc).__name__}},
                )

        session.auth_status = new_status
        session._auth_event.set()

        if new_status != prev_status and new_status in ("ready", "revoked", "disconnected", "error"):
            await self._webhook.emit(
                "auth_state_changed",
                session.account_id,
                {
                    "auth_status": new_status,
                    "telegram_user_id": session.telegram_user_id,
                    "username": session.username,
                },
            )

    async def _send_on_client(
        self,
        client_id: int,
        query: dict[str, Any],
        timeout: float | None = None,
    ) -> dict[str, Any]:
        loop = self._ensure_loop()
        extra = uuid4().hex
        req = dict(query)
        req["@extra"] = extra

        fut: asyncio.Future[dict[str, Any]] = loop.create_future()
        with self._pending_lock:
            self._pending[extra] = (loop, fut)

        try:
            self._backend.send(client_id, req)
            result = await asyncio.wait_for(
                fut, timeout=timeout or self._settings.request_timeout_seconds
            )
        except Exception:
            with self._pending_lock:
                self._pending.pop(extra, None)
            raise

        if result.get("@type") == "error":
            raise TdLibRequestError(
                int(result.get("code", 0)), str(result.get("message", "Unknown TDLib error"))
            )
        return result

    async def send_request(
        self,
        account_id: UUID,
        query: dict[str, Any],
        timeout: float | None = None,
    ) -> dict[str, Any]:
        session = self._sessions.get(str(account_id))
        if session is None:
            raise AccountNotConnectedError(f"Account {account_id} is not connected")
        return await self._send_on_client(session.client_id, query, timeout=timeout)

    async def _close_existing_session(self, session: AccountSessionState) -> None:
        acc_str = session.account_id
        self._expected_close.add(acc_str)
        try:
            await self._send_on_client(session.client_id, {"@type": "close"}, timeout=3.0)
            await asyncio.wait_for(session._closed_event.wait(), timeout=2.0)
        except Exception:
            pass
        finally:
            self._client_to_account.pop(session.client_id, None)
            self._client_initiated_cancels.pop(acc_str, None)
            if self._sessions.get(acc_str) is session:
                self._sessions.pop(acc_str, None)

    async def _wait_for_auth_transition(
        self, session: AccountSessionState, previous: str, timeout: float = 5.0
    ) -> AccountSessionState:
        deadline = asyncio.get_running_loop().time() + timeout
        while session.auth_status == previous:
            remaining = deadline - asyncio.get_running_loop().time()
            if remaining <= 0:
                break
            session._auth_event.clear()
            try:
                await asyncio.wait_for(session._auth_event.wait(), timeout=min(remaining, 0.25))
            except TimeoutError:
                pass
        return session

    async def connect_account(
        self, account_id: UUID, encryption_key_b64: str
    ) -> AccountSessionState:
        self._ensure_loop()
        acc_str = str(account_id)
        existing = self._sessions.get(acc_str)
        if existing is not None:
            if existing.auth_status not in ("disconnected", "revoked", "error", "connecting"):
                return existing
            await self._close_existing_session(existing)

        acc_dir = self._account_dir(account_id)
        (acc_dir / "db").mkdir(parents=True, exist_ok=True)
        (acc_dir / "files").mkdir(parents=True, exist_ok=True)

        self._expected_close.discard(acc_str)
        self._encryption_keys[acc_str] = encryption_key_b64
        client_id = self._backend.create_client_id()
        session = AccountSessionState(account_id=acc_str, client_id=client_id, auth_status="connecting")
        self._sessions[acc_str] = session
        self._client_to_account[client_id] = acc_str

        # Real libtdjson does not activate a newly created client or emit
        # updateAuthorizationState until the first request is sent to that client_id.
        self._backend.send(client_id, {"@type": "getOption", "name": "version"})

        return await self._wait_for_auth_transition(session, previous="connecting")

    async def submit_phone(self, account_id: UUID, phone_number: str) -> AccountSessionState:
        session = self._sessions.get(str(account_id))
        if session is None:
            raise AccountNotConnectedError(f"Account {account_id} is not connected")
        prev = session.auth_status
        session._auth_event.clear()
        await self.send_request(
            account_id,
            {"@type": "setAuthenticationPhoneNumber", "phone_number": phone_number},
        )
        return await self._wait_for_auth_transition(session, previous=prev)

    async def submit_code(self, account_id: UUID, code: str) -> AccountSessionState:
        session = self._sessions.get(str(account_id))
        if session is None:
            raise AccountNotConnectedError(f"Account {account_id} is not connected")
        prev = session.auth_status
        session._auth_event.clear()
        await self.send_request(
            account_id,
            {"@type": "checkAuthenticationCode", "code": code},
        )
        return await self._wait_for_auth_transition(session, previous=prev)

    async def submit_password(self, account_id: UUID, password: str) -> AccountSessionState:
        session = self._sessions.get(str(account_id))
        if session is None:
            raise AccountNotConnectedError(f"Account {account_id} is not connected")
        prev = session.auth_status
        session._auth_event.clear()
        await self.send_request(
            account_id,
            {"@type": "checkAuthenticationPassword", "password": password},
        )
        return await self._wait_for_auth_transition(session, previous=prev)

    async def disconnect_account(self, account_id: UUID) -> bool:
        acc_str = str(account_id)
        session = self._sessions.get(acc_str)
        if session is None:
            return True
        try:
            await self._close_existing_session(session)
        finally:
            self._encryption_keys.pop(acc_str, None)
        return True

    async def logout_account(self, account_id: UUID) -> bool:
        acc_str = str(account_id)
        session = self._sessions.get(acc_str)
        self._expected_close.add(acc_str)
        try:
            if session is not None:
                await self._send_on_client(session.client_id, {"@type": "logOut"})
                try:
                    await asyncio.wait_for(session._closed_event.wait(), timeout=2.0)
                except TimeoutError:
                    pass
        finally:
            self._encryption_keys.pop(acc_str, None)
            self._client_initiated_cancels.pop(acc_str, None)
            if session is not None:
                self._client_to_account.pop(session.client_id, None)
            self._sessions.pop(acc_str, None)
            acc_dir = self._account_dir(account_id)
            if acc_dir.exists():
                shutil.rmtree(acc_dir, ignore_errors=True)
        return True
