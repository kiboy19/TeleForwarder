from __future__ import annotations

import asyncio
import json
from pathlib import Path
import queue
import threading
import time
from typing import Any
from uuid import uuid4

import httpx
import pytest

from app.config import Settings


class FakeTdBackend:
    """Deterministic in-memory simulator for libtdjson used in automated tests."""

    def __init__(self, tmp_path: Path) -> None:
        self._tmp_path = tmp_path
        self._next_client_id = 1
        self._incoming: queue.Queue[dict[str, Any]] = queue.Queue()
        self.queries: list[tuple[int, dict[str, Any]]] = []
        self._next_forward_error: tuple[int, str] | None = None
        self._scheduled: dict[int, dict[int, dict[str, Any]]] = {}
        self._history: dict[int, list[dict[str, Any]]] = {}
        self._next_temp_msg_id = 500_000
        self._photo_file = tmp_path / "sample_promo.jpg"
        self._photo_file.write_bytes(b"\xff\xd8\xff\xe0\x00\x10JFIFfakejpgbytes")
        self.use_modern_tdlib_schema: bool = False
        self.protected_message_ids: set[int] = set()
        self.get_me_delay_seconds: float = 0.0
        self.return_pending_sending_state: bool = False
        self.fail_next_set_params: tuple[int, str] | None = None
        self.history_page_size: int | None = None
        self.drop_next_query_type: str | None = None
        self.invite_links: dict[str, dict[str, Any]] = {}
        self.public_chats: dict[str, dict[str, Any]] = {}
        self.supergroup_usernames: dict[int, str] = {}
        self.supergroup_invite_links: dict[int, str] = {}
        self.supergroup_statuses: dict[int, dict[str, Any]] = {}
        self.basic_group_statuses: dict[int, dict[str, Any]] = {}
        self.extra_chats: dict[int, dict[str, Any]] = {}
        self.unloaded_chat_ids: set[int] = set()
        self.missing_chat_ids: set[int] = set()
        self.left_chat_ids: list[int] = []
        self.leave_chat_errors: dict[int, tuple[int, str]] = {}

    def create_client_id(self) -> int:
        cid = self._next_client_id
        self._next_client_id += 1
        self._incoming.put(
            {
                "@client_id": cid,
                "@type": "updateAuthorizationState",
                "authorization_state": {"@type": "authorizationStateWaitTdlibParameters"},
            }
        )
        return cid

    def push_update(self, client_id: int, update: dict[str, Any]) -> None:
        item = dict(update)
        item["@client_id"] = client_id
        self._incoming.put(item)

    def push_auth_revoked(self, client_id: int) -> None:
        self.push_update(
            client_id,
            {
                "@type": "updateAuthorizationState",
                "authorization_state": {"@type": "authorizationStateWaitPhoneNumber"},
            },
        )

    def fail_next_forward(self, code: int, message: str) -> None:
        self._next_forward_error = (code, message)

    def seed_scheduled_message(self, chat_id: int, message_id: int) -> None:
        self._scheduled.setdefault(chat_id, {})[message_id] = {
            "@type": "message",
            "id": message_id,
            "chat_id": chat_id,
            "scheduling_state": {
                "@type": "messageSchedulingStateSendAtDate",
                "send_date": 1_900_000_000,
            },
        }

    def seed_history_messages(self, chat_id: int, messages: list[dict[str, Any]]) -> None:
        bucket = self._history.setdefault(chat_id, [])
        for m in messages:
            bucket.append(
                {
                    "@type": "message",
                    "id": m["id"],
                    "chat_id": chat_id,
                    "sender_id": {
                        "@type": "messageSenderUser",
                        "user_id": m["sender_user_id"],
                    },
                    "date": m["date"],
                    "message_thread_id": m.get("topic_id") or 0,
                    "content": {
                        "@type": "messagePhoto",
                        "caption": {"@type": "formattedText", "text": m.get("caption", "")},
                    },
                }
            )

    def last_query(self, query_type: str) -> dict[str, Any]:
        for _, q in reversed(self.queries):
            if q.get("@type") == query_type:
                return q
        raise AssertionError(f"No query of type {query_type!r} recorded")

    def _reply(self, client_id: int, extra: Any, payload: dict[str, Any]) -> None:
        resp = dict(payload)
        resp["@client_id"] = client_id
        if extra is not None:
            resp["@extra"] = extra
        self._incoming.put(resp)

    def send(self, client_id: int, query: dict[str, Any]) -> None:
        self.queries.append((client_id, dict(query)))
        qtype = query.get("@type")
        extra = query.get("@extra")

        if self.drop_next_query_type and qtype == self.drop_next_query_type:
            self.drop_next_query_type = None
            return

        if qtype == "setTdlibParameters":
            if self.fail_next_set_params is not None:
                code, msg = self.fail_next_set_params
                self.fail_next_set_params = None
                self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                return
            self._reply(client_id, extra, {"@type": "ok"})
            self.push_update(
                client_id,
                {
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateWaitPhoneNumber"},
                },
            )
            return

        if qtype == "setAuthenticationPhoneNumber":
            self._reply(client_id, extra, {"@type": "ok"})
            self.push_update(
                client_id,
                {
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateWaitCode"},
                },
            )
            return

        if qtype == "checkAuthenticationCode":
            self._reply(client_id, extra, {"@type": "ok"})
            self.push_update(
                client_id,
                {
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateWaitPassword"},
                },
            )
            return

        if qtype == "checkAuthenticationPassword":
            self._reply(client_id, extra, {"@type": "ok"})
            self.push_update(
                client_id,
                {
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateReady"},
                },
            )
            return

        if qtype == "getMe":
            payload = {
                "@type": "user",
                "id": 900000 + client_id,
                "usernames": {"editable_username": f"rajahemat_acc_{client_id}"},
            }
            if self.get_me_delay_seconds > 0:
                delay = self.get_me_delay_seconds
                threading.Timer(delay, self._reply, args=(client_id, extra, payload)).start()
            else:
                self._reply(client_id, extra, payload)
            return

        if qtype == "loadChats":
            self.unloaded_chat_ids.clear()
            self._reply(client_id, extra, {"@type": "ok"})
            return

        if qtype == "setOption":
            self._reply(client_id, extra, {"@type": "ok"})
            return

        if qtype in ("close", "logOut"):
            self._reply(client_id, extra, {"@type": "ok"})
            self.push_update(
                client_id,
                {
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateClosed"},
                },
            )
            return

        if qtype == "getChats":
            self._reply(
                client_id,
                extra,
                {"@type": "chats", "chat_ids": [-1001987654321, -1002222222222, 777000123456]},
            )
            return

        if qtype == "getChat":
            cid = int(query["chat_id"])
            if cid in self.missing_chat_ids or cid in self.unloaded_chat_ids:
                self._reply(client_id, extra, {"@type": "error", "code": 400, "message": "Chat not found"})
                return
            if cid in self.extra_chats:
                self._reply(client_id, extra, self.extra_chats[cid])
                return
            for info in self.invite_links.values():
                if int(info.get("chat_id", 0)) == cid and cid not in (-1001987654321, -1002222222222):
                    self._reply(
                        client_id,
                        extra,
                        {
                            "@type": "chat",
                            "id": cid,
                            "title": str(info.get("title", "Invite Group")),
                            "type": {
                                "@type": "chatTypeSupergroup",
                                "supergroup_id": abs(cid),
                                "is_channel": bool(info.get("is_channel", False)),
                            },
                            "permissions": {"can_send_photos": True, "can_send_basic_messages": True},
                        },
                    )
                    return
            if cid == -1001987654321:
                self._reply(
                    client_id,
                    extra,
                    {
                        "@type": "chat",
                        "id": cid,
                        "title": "LPM Rajahemat Forum",
                        "type": {
                            "@type": "chatTypeSupergroup",
                            "supergroup_id": 1987654321,
                            "is_channel": False,
                        },
                        "permissions": {"can_send_photos": True, "can_send_basic_messages": True},
                    },
                )
            elif cid == -1002222222222:
                self._reply(
                    client_id,
                    extra,
                    {
                        "@type": "chat",
                        "id": cid,
                        "title": "Channel Berita Only",
                        "type": {
                            "@type": "chatTypeSupergroup",
                            "supergroup_id": 2222222222,
                            "is_channel": True,
                        },
                        "permissions": {"can_send_photos": False},
                    },
                )
            else:
                self._reply(
                    client_id,
                    extra,
                    {
                        "@type": "chat",
                        "id": cid,
                        "title": "Rajahemat Store Bot",
                        "type": {"@type": "chatTypePrivate", "user_id": cid},
                        "permissions": {"can_send_photos": True},
                    },
                )
            return

        if qtype == "getSupergroup":
            sg_id = int(query["supergroup_id"])
            for info in self.public_chats.values():
                if int(info.get("supergroup_id", -1)) == sg_id:
                    status_obj: dict[str, Any] = {"@type": info.get("member_status", "chatMemberStatusLeft")}
                    if "is_member" in info:
                        status_obj["is_member"] = bool(info["is_member"])
                    self._reply(
                        client_id,
                        extra,
                        {
                            "@type": "supergroup",
                            "id": sg_id,
                            "is_forum": bool(info.get("is_forum", False)),
                            "is_channel": bool(info.get("is_channel", False)),
                            "status": status_obj,
                        },
                    )
                    return
            for info in self.invite_links.values():
                joined_cid = int(info.get("joined_chat_id", 0))
                existing_cid = int(info.get("chat_id", 0))
                if (joined_cid != 0 and abs(joined_cid) == sg_id) or (existing_cid != 0 and abs(existing_cid) == sg_id):
                    default_status = "chatMemberStatusMember" if existing_cid != 0 and int(info.get("accessible_for", 0)) == 0 else "chatMemberStatusLeft"
                    self._reply(
                        client_id,
                        extra,
                        {
                            "@type": "supergroup",
                            "id": sg_id,
                            "is_forum": bool(info.get("is_forum", False)) or sg_id == 1987654321,
                            "is_channel": bool(info.get("is_channel", False)),
                            "status": {"@type": info.get("member_status", default_status)},
                        },
                    )
                    return
            sg_payload: dict[str, Any] = {
                "@type": "supergroup",
                "id": sg_id,
                "is_forum": sg_id == 1987654321,
                "is_channel": sg_id == 2222222222,
                "status": self.supergroup_statuses.get(sg_id, {"@type": "chatMemberStatusMember"}),
            }
            if sg_id in self.supergroup_usernames:
                uname = self.supergroup_usernames[sg_id]
                sg_payload["usernames"] = {
                    "editable_username": uname,
                    "active_usernames": [uname],
                }
            self._reply(client_id, extra, sg_payload)
            return

        if qtype == "getBasicGroup":
            bg_id = int(query["basic_group_id"])
            self._reply(
                client_id,
                extra,
                {
                    "@type": "basicGroup",
                    "id": bg_id,
                    "status": self.basic_group_statuses.get(bg_id, {"@type": "chatMemberStatusMember"}),
                },
            )
            return

        if qtype == "getSupergroupFullInfo":
            sg_id = int(query["supergroup_id"])
            inv_url = self.supergroup_invite_links.get(sg_id)
            self._reply(
                client_id,
                extra,
                {
                    "@type": "supergroupFullInfo",
                    "invite_link": {"@type": "chatInviteLink", "invite_link": inv_url} if inv_url else None,
                },
            )
            return

        if qtype == "getBasicGroupFullInfo":
            self._reply(client_id, extra, {"@type": "basicGroupFullInfo", "invite_link": None})
            return

        if qtype == "getForumTopics":
            if self.use_modern_tdlib_schema:
                topic_info = {
                    "forum_topic_id": 4294967296,
                    "name": "Lapak Promo",
                    "is_closed": False,
                }
            else:
                topic_info = {
                    "message_thread_id": 4294967296,
                    "name": "Lapak Promo",
                    "is_closed": False,
                }
            self._reply(
                client_id,
                extra,
                {"@type": "forumTopics", "topics": [{"info": topic_info}]},
            )
            return

        if qtype == "getMessageProperties":
            mid = int(query["message_id"])
            self._reply(
                client_id,
                extra,
                {
                    "@type": "messageProperties",
                    "can_be_forwarded": mid not in self.protected_message_ids,
                },
            )
            return

        if qtype == "searchPublicChat":
            uname = str(query.get("username", "")).lstrip("@").lower()
            if uname in self.public_chats:
                info = self.public_chats[uname]
                if info.get("search_error"):
                    code, msg = info["search_error"]
                    self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                    return
                self._reply(
                    client_id,
                    extra,
                    {
                        "@type": "chat",
                        "id": int(info["chat_id"]),
                        "title": str(info["title"]),
                        "type": {
                            "@type": "chatTypeSupergroup",
                            "supergroup_id": int(info["supergroup_id"]),
                            "is_channel": bool(info.get("is_channel", False)),
                        },
                    },
                )
                return
            self._reply(
                client_id,
                extra,
                {
                    "@type": "chat",
                    "id": 777000123456,
                    "title": "Rajahemat Store Bot",
                    "type": {"@type": "chatTypePrivate", "user_id": 777000123456},
                },
            )
            return

        if qtype == "checkChatInviteLink":
            link = str(query.get("invite_link", ""))
            info = self.invite_links.get(link)
            if not info:
                self._reply(client_id, extra, {"@type": "error", "code": 400, "message": "INVITE_HASH_INVALID"})
                return
            if info.get("check_error"):
                code, msg = info["check_error"]
                self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                return
            chat_type_str = "inviteLinkChatTypeChannel" if info.get("is_channel") else "inviteLinkChatTypeSupergroup"
            self._reply(
                client_id,
                extra,
                {
                    "@type": "chatInviteLinkInfo",
                    "chat_id": int(info.get("chat_id", 0)),
                    "accessible_for": int(info.get("accessible_for", 0)),
                    "type": {"@type": chat_type_str},
                    "title": str(info.get("title", "Invite Group")),
                },
            )
            return

        if qtype == "joinChatByInviteLink":
            link = str(query.get("invite_link", ""))
            info = self.invite_links.get(link) or {}
            if info.get("join_error"):
                code, msg = info["join_error"]
                self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                return
            joined_cid = int(info.get("joined_chat_id", -1009990001))
            self._reply(
                client_id,
                extra,
                {
                    "@type": "chat",
                    "id": joined_cid,
                    "title": str(info.get("title", "Joined Group")),
                    "type": {
                        "@type": "chatTypeSupergroup",
                        "supergroup_id": abs(joined_cid),
                        "is_channel": False,
                    },
                },
            )
            return

        if qtype == "joinChat":
            cid = int(query.get("chat_id", 0))
            for info in self.public_chats.values():
                if int(info.get("chat_id", 0)) == cid and info.get("join_error"):
                    code, msg = info["join_error"]
                    self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                    return
            self._reply(client_id, extra, {"@type": "ok"})
            return

        if qtype == "getChatHistory":
            cid = query["chat_id"]
            if cid == 777000123456:
                from_mid = int(query.get("from_message_id", 0))
                photo_msg: dict[str, Any] = {
                    "@type": "message",
                    "id": 900719925474099,
                    "chat_id": cid,
                    "date": 1_800_000_000,
                    "content": {
                        "@type": "messagePhoto",
                        "caption": {
                            "@type": "formattedText",
                            "text": "PROMO RAJAHEMAT DISKON 50%",
                        },
                        "photo": {
                            "sizes": [
                                {"photo": {"id": 55000}},
                                {"photo": {"id": 55001}},
                            ]
                        },
                    },
                }
                if not self.use_modern_tdlib_schema:
                    photo_msg["can_be_forwarded"] = 900719925474099 not in self.protected_message_ids
                bot_msgs = [
                    photo_msg,
                    {
                        "@type": "message",
                        "id": 900719925474098,
                        "chat_id": cid,
                        "date": 1_799_999_900,
                        "content": {
                            "@type": "messageText",
                            "text": {"text": "Teks biasa tanpa foto"},
                        },
                    },
                ]
                if from_mid > 0:
                    bot_msgs = [m for m in bot_msgs if int(m["id"]) < from_mid]
                self._reply(client_id, extra, {"@type": "messages", "messages": bot_msgs})
            else:
                limit = int(query.get("limit", 50))
                if self.history_page_size is not None:
                    limit = min(limit, self.history_page_size)
                from_mid = int(query.get("from_message_id", 0))
                ordered = list(reversed(self._history.get(cid, [])))
                if from_mid > 0:
                    ordered = [m for m in ordered if int(m["id"]) < from_mid]
                self._reply(
                    client_id,
                    extra,
                    {"@type": "messages", "messages": ordered[:limit]},
                )
            return

        if qtype == "getMessage":
            if query["message_id"] == 900719925474099:
                msg_payload: dict[str, Any] = {
                    "@type": "message",
                    "id": 900719925474099,
                    "chat_id": query["chat_id"],
                    "content": {"@type": "messagePhoto"},
                }
                if not self.use_modern_tdlib_schema:
                    msg_payload["can_be_forwarded"] = (
                        900719925474099 not in self.protected_message_ids
                    )
                self._reply(client_id, extra, msg_payload)
            else:
                self._reply(
                    client_id,
                    extra,
                    {"@type": "error", "code": 404, "message": "Message not found"},
                )
            return

        if qtype == "downloadFile":
            self._reply(
                client_id,
                extra,
                {
                    "@type": "file",
                    "id": query["file_id"],
                    "local": {
                        "path": str(self._photo_file),
                        "is_downloading_completed": True,
                    },
                },
            )
            return

        if qtype == "forwardMessages":
            if self._next_forward_error is not None:
                code, msg = self._next_forward_error
                self._next_forward_error = None
                self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                return
            self._next_temp_msg_id += 1
            msg_id = self._next_temp_msg_id
            options = query.get("options") or {}
            sched = options.get("scheduling_state")
            msg_obj: dict[str, Any] = {
                "@type": "message",
                "id": msg_id,
                "chat_id": query["chat_id"],
                "scheduling_state": sched,
            }
            if self.return_pending_sending_state:
                msg_obj["sending_state"] = {"@type": "messageSendingStatePending"}
            self._reply(client_id, extra, {"@type": "messages", "messages": [msg_obj]})
            return

        if qtype == "getChatScheduledMessages":
            cid = query["chat_id"]
            if cid in self.missing_chat_ids or cid in self.unloaded_chat_ids:
                self._reply(client_id, extra, {"@type": "error", "code": 400, "message": "Chat not found"})
                return
            msgs = list(self._scheduled.get(cid, {}).values())
            self._reply(client_id, extra, {"@type": "messages", "messages": msgs})
            return

        if qtype == "deleteMessages":
            cid = query["chat_id"]
            for mid in query.get("message_ids", []):
                self._scheduled.get(cid, {}).pop(mid, None)
            self._reply(client_id, extra, {"@type": "ok"})
            return

        if qtype == "leaveChat":
            cid = int(query["chat_id"])
            if cid in self.leave_chat_errors:
                code, msg = self.leave_chat_errors[cid]
                self._reply(client_id, extra, {"@type": "error", "code": code, "message": msg})
                return
            self.left_chat_ids.append(cid)
            self._reply(client_id, extra, {"@type": "ok"})
            return

        self._reply(client_id, extra, {"@type": "error", "code": 400, "message": f"Unsupported fake query: {qtype}"})

    def receive(self, timeout: float) -> dict[str, Any] | None:
        try:
            return self._incoming.get(timeout=min(timeout, 0.05))
        except queue.Empty:
            return None

    def execute(self, query: dict[str, Any]) -> dict[str, Any] | None:
        return {"@type": "ok"}


class WebhookRecorder:
    def __init__(self, secret: str = "test-webhook-secret") -> None:
        from app.webhook import WebhookDispatcher

        self.events: list[dict[str, Any]] = []
        self.headers: list[dict[str, str]] = []
        self._arrived = asyncio.Event()

        async def _handler(request: httpx.Request) -> httpx.Response:
            self.headers.append(dict(request.headers))
            self.events.append(json.loads(request.content.decode("utf-8")))
            self._arrived.set()
            return httpx.Response(200, json={"ok": True})

        self.dispatcher = WebhookDispatcher(
            webhook_url="http://laravel.internal/internal/tdlib/events",
            webhook_secret=secret,
            transport=httpx.MockTransport(_handler),
        )

    async def wait_for_event(
        self,
        event_name: str,
        predicate=None,
        timeout: float = 2.0,
    ) -> dict[str, Any]:
        deadline = asyncio.get_running_loop().time() + timeout
        while True:
            for ev in self.events:
                if ev.get("event") == event_name and (predicate is None or predicate(ev)):
                    return ev
            remaining = deadline - asyncio.get_running_loop().time()
            if remaining <= 0:
                raise TimeoutError(f"Timed out waiting for webhook event {event_name!r}")
            self._arrived.clear()
            await asyncio.wait_for(self._arrived.wait(), timeout=min(remaining, 0.2))


@pytest.fixture
def test_settings(tmp_path: Path) -> Settings:
    return Settings(
        TELEGRAM_API_ID=123456,
        TELEGRAM_API_HASH="test_api_hash",
        TDLIB_INTERNAL_TOKEN="test-internal-token",
        TDLIB_WEBHOOK_URL="http://laravel.internal/internal/tdlib/events",
        TDLIB_WEBHOOK_SECRET="test-webhook-secret",
        TDLIB_SESSIONS_DIR=tmp_path / "sessions",
        TDLIB_REQUEST_TIMEOUT_SECONDS=3.0,
    )


@pytest.fixture
def fake_backend(tmp_path: Path) -> FakeTdBackend:
    return FakeTdBackend(tmp_path)


@pytest.fixture
def webhook_recorder() -> WebhookRecorder:
    return WebhookRecorder()


@pytest.fixture
def failing_webhook_dispatcher():
    from app.webhook import WebhookDispatcher

    async def _fail_handler(request: httpx.Request) -> httpx.Response:
        return httpx.Response(500, text="Laravel down")

    return WebhookDispatcher(
        webhook_url="http://laravel.internal/internal/tdlib/events",
        webhook_secret="test-webhook-secret",
        transport=httpx.MockTransport(_fail_handler),
    )


@pytest.fixture
def api_client(test_settings: Settings, fake_backend: FakeTdBackend, webhook_recorder: WebhookRecorder):
    from fastapi.testclient import TestClient
    from app.main import create_app

    app = create_app(
        settings=test_settings,
        backend=fake_backend,
        webhook=webhook_recorder.dispatcher,
    )
    with TestClient(app) as client:
        yield client


@pytest.fixture
def ready_account_id(api_client) -> str:
    acc_id = str(uuid4())
    headers = {"X-Internal-Token": "test-internal-token"}
    api_client.post(f"/accounts/{acc_id}/connect", headers=headers, json={"encryption_key_b64": "a2V5"})
    api_client.post(f"/accounts/{acc_id}/auth/phone", headers=headers, json={"phone_number": "+62812345"})
    api_client.post(f"/accounts/{acc_id}/auth/code", headers=headers, json={"code": "12345"})
    api_client.post(f"/accounts/{acc_id}/auth/password", headers=headers, json={"password": "pw"})
    return acc_id
