from __future__ import annotations

from contextlib import asynccontextmanager
import mimetypes
from pathlib import Path
from typing import Any
from uuid import UUID

from fastapi import Depends, FastAPI, Header, HTTPException, Query, Response, status

from app.client_manager import (
    AccountNotConnectedError,
    ClientManager,
    TdLibRequestError,
)
from app.config import Settings, get_settings
from app.logging_utils import configure_json_logging
from app.schemas import (
    AuthStateResponse,
    CancelScheduledRequest,
    CancelScheduledResponse,
    ChatsResponse,
    ChatSummary,
    CodeRequest,
    ConnectRequest,
    ForwardRequest,
    ForwardResponse,
    ForumTopicsResponse,
    ForumTopicSummary,
    MessagesResponse,
    PasswordRequest,
    PhoneRequest,
    PhotoMessageSummary,
    ReconcileRequest,
    ReconcileResponse,
    ResolveStoreBotRequest,
    ResolveStoreBotResponse,
    VerifyMessageResponse,
)
from app.security import verify_internal_token
from app.tdlib_backend import CtypesTdJsonBackend, TdJsonBackend
from app.webhook import WebhookDispatcher


def create_app(
    settings: Settings | None = None,
    backend: TdJsonBackend | None = None,
    webhook: WebhookDispatcher | None = None,
) -> FastAPI:
    cfg = settings or get_settings()
    configure_json_logging(cfg.log_level)

    td_backend = backend or CtypesTdJsonBackend(cfg.tdlib_library_path)
    wh = webhook or WebhookDispatcher(cfg.webhook_url, cfg.webhook_secret)
    manager = ClientManager(td_backend, cfg, wh)

    @asynccontextmanager
    async def lifespan(_app: FastAPI):
        manager.start()
        try:
            yield
        finally:
            manager.stop()

    app = FastAPI(title="Rajahemat TDLib Internal Service", lifespan=lifespan)
    app.state.manager = manager
    app.state.settings = cfg

    def require_internal_token(
        x_internal_token: str | None = Header(default=None, alias="X-Internal-Token"),
    ) -> None:
        if not verify_internal_token(x_internal_token, cfg.internal_token):
            raise HTTPException(
                status_code=status.HTTP_401_UNAUTHORIZED,
                detail="Invalid internal token",
            )

    def _handle_manager_error(exc: Exception) -> HTTPException:
        if isinstance(exc, AccountNotConnectedError):
            return HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc))
        if isinstance(exc, TdLibRequestError):
            return HTTPException(
                status_code=status.HTTP_400_BAD_REQUEST,
                detail={
                    "error_code": exc.mapped.error_code,
                    "retry_after_seconds": exc.mapped.retry_after_seconds,
                    "error_detail": exc.mapped.error_detail,
                },
            )
        return HTTPException(status_code=status.HTTP_500_INTERNAL_SERVER_ERROR, detail="Internal error")

    @app.get("/health")
    async def health() -> dict[str, Any]:
        return {
            "status": "ok",
            "active_accounts": manager.list_active_accounts(),
        }

    @app.post(
        "/accounts/{account_id}/connect",
        response_model=AuthStateResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def connect_account(account_id: UUID, body: ConnectRequest) -> AuthStateResponse:
        try:
            state = await manager.connect_account(account_id, body.encryption_key_b64)
            return AuthStateResponse(
                auth_status=state.auth_status,
                telegram_user_id=state.telegram_user_id,
                username=state.username,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/auth/phone",
        response_model=AuthStateResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def auth_phone(account_id: UUID, body: PhoneRequest) -> AuthStateResponse:
        try:
            state = await manager.submit_phone(account_id, body.phone_number)
            return AuthStateResponse(
                auth_status=state.auth_status,
                telegram_user_id=state.telegram_user_id,
                username=state.username,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/auth/code",
        response_model=AuthStateResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def auth_code(account_id: UUID, body: CodeRequest) -> AuthStateResponse:
        try:
            state = await manager.submit_code(account_id, body.code)
            return AuthStateResponse(
                auth_status=state.auth_status,
                telegram_user_id=state.telegram_user_id,
                username=state.username,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/auth/password",
        response_model=AuthStateResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def auth_password(account_id: UUID, body: PasswordRequest) -> AuthStateResponse:
        try:
            state = await manager.submit_password(account_id, body.password)
            return AuthStateResponse(
                auth_status=state.auth_status,
                telegram_user_id=state.telegram_user_id,
                username=state.username,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/disconnect",
        dependencies=[Depends(require_internal_token)],
    )
    async def disconnect_account(account_id: UUID) -> dict[str, bool]:
        disconnected = await manager.disconnect_account(account_id)
        return {"disconnected": disconnected}

    @app.post(
        "/accounts/{account_id}/logout",
        dependencies=[Depends(require_internal_token)],
    )
    async def logout_account(account_id: UUID) -> dict[str, bool]:
        logged_out = await manager.logout_account(account_id)
        return {"logged_out": logged_out}

    @app.get(
        "/accounts/{account_id}/chats",
        response_model=ChatsResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def list_chats(
        account_id: UUID,
        query: str = Query(default=""),
        limit: int = Query(default=100, ge=1, le=500),
    ) -> ChatsResponse:
        try:
            chats_res = await manager.send_request(
                account_id, {"@type": "getChats", "limit": limit}
            )
            results: list[ChatSummary] = []
            q_lower = query.strip().lower()

            for cid in chats_res.get("chat_ids", []):
                chat = await manager.send_request(
                    account_id, {"@type": "getChat", "chat_id": int(cid)}
                )
                ctype_obj = chat.get("type") or {}
                ctype = ctype_obj.get("@type", "")

                if ctype == "chatTypeBasicGroup":
                    is_forum = False
                    chat_kind = "basic_group"
                elif ctype == "chatTypeSupergroup":
                    if ctype_obj.get("is_channel", False):
                        continue
                    sg = await manager.send_request(
                        account_id,
                        {
                            "@type": "getSupergroup",
                            "supergroup_id": int(ctype_obj["supergroup_id"]),
                        },
                    )
                    if sg.get("is_channel", False):
                        continue
                    is_forum = bool(sg.get("is_forum", False))
                    chat_kind = "supergroup"
                else:
                    continue

                title = str(chat.get("title", ""))
                if q_lower and q_lower not in title.lower():
                    continue

                perms = chat.get("permissions") or {}
                can_send_photos = bool(
                    perms.get("can_send_photos", perms.get("can_send_media_messages", True))
                )
                results.append(
                    ChatSummary(
                        chat_id=int(chat["id"]),
                        title=title,
                        chat_type=chat_kind,
                        is_forum=is_forum,
                        can_send_photos=can_send_photos,
                    )
                )

            return ChatsResponse(chats=results)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.get(
        "/accounts/{account_id}/chats/{chat_id}/topics",
        response_model=ForumTopicsResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def list_forum_topics(
        account_id: UUID,
        chat_id: int,
        query: str = Query(default=""),
        limit: int = Query(default=100, ge=1, le=100),
    ) -> ForumTopicsResponse:
        try:
            res = await manager.send_request(
                account_id,
                {
                    "@type": "getForumTopics",
                    "chat_id": chat_id,
                    "query": query,
                    "offset_date": 0,
                    "offset_message_id": 0,
                    "offset_message_thread_id": 0,
                    "limit": limit,
                },
            )
            topics: list[ForumTopicSummary] = []
            for item in res.get("topics", []):
                info = item.get("info") or {}
                topics.append(
                    ForumTopicSummary(
                        topic_id=int(info["message_thread_id"]),
                        title=str(info.get("name", "")),
                        is_closed=bool(info.get("is_closed", False)),
                    )
                )
            return ForumTopicsResponse(topics=topics)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/store-bot/resolve",
        response_model=ResolveStoreBotResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def resolve_store_bot(
        account_id: UUID, body: ResolveStoreBotRequest
    ) -> ResolveStoreBotResponse:
        username = body.bot_username.strip().lstrip("@")
        try:
            chat = await manager.send_request(
                account_id, {"@type": "searchPublicChat", "username": username}
            )
            return ResolveStoreBotResponse(
                chat_id=int(chat["id"]), title=str(chat.get("title", ""))
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.get(
        "/accounts/{account_id}/chats/{chat_id}/messages",
        response_model=MessagesResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def list_photo_messages(
        account_id: UUID,
        chat_id: int,
        limit: int = Query(default=30, ge=1, le=100),
        from_message_id: int = Query(default=0),
    ) -> MessagesResponse:
        try:
            res = await manager.send_request(
                account_id,
                {
                    "@type": "getChatHistory",
                    "chat_id": chat_id,
                    "from_message_id": from_message_id,
                    "offset": 0,
                    "limit": limit,
                    "only_local": False,
                },
            )
            items: list[PhotoMessageSummary] = []
            for msg in res.get("messages", []):
                content = msg.get("content") or {}
                if content.get("@type") != "messagePhoto":
                    continue
                photo = content.get("photo") or {}
                sizes = photo.get("sizes") or []
                if not sizes:
                    continue
                largest = sizes[-1].get("photo") or {}
                photo_file_id = int(largest["id"])
                caption_obj = content.get("caption") or {}
                items.append(
                    PhotoMessageSummary(
                        message_id=int(msg["id"]),
                        date_utc=int(msg.get("date", 0)),
                        caption=str(caption_obj.get("text", "")),
                        can_be_forwarded=bool(msg.get("can_be_forwarded", True)),
                        photo_file_id=photo_file_id,
                    )
                )
            return MessagesResponse(messages=items)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.get(
        "/accounts/{account_id}/chats/{chat_id}/messages/{message_id}/verify",
        response_model=VerifyMessageResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def verify_message(
        account_id: UUID, chat_id: int, message_id: int
    ) -> VerifyMessageResponse:
        try:
            msg = await manager.send_request(
                account_id,
                {"@type": "getMessage", "chat_id": chat_id, "message_id": message_id},
            )
            content = msg.get("content") or {}
            return VerifyMessageResponse(
                exists=True,
                can_be_forwarded=bool(msg.get("can_be_forwarded", True)),
                has_photo=content.get("@type") == "messagePhoto",
            )
        except TdLibRequestError as exc:
            if exc.mapped.error_code == "MESSAGE_NOT_FOUND" or exc.code == 404:
                return VerifyMessageResponse(
                    exists=False, can_be_forwarded=False, has_photo=False
                )
            raise _handle_manager_error(exc) from exc
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.get(
        "/accounts/{account_id}/files/{file_id}/download",
        dependencies=[Depends(require_internal_token)],
    )
    async def download_file(account_id: UUID, file_id: int) -> Response:
        try:
            file_obj = await manager.send_request(
                account_id,
                {
                    "@type": "downloadFile",
                    "file_id": file_id,
                    "priority": 16,
                    "offset": 0,
                    "limit": 0,
                    "synchronous": True,
                },
            )
            local = file_obj.get("local") or {}
            local_path = Path(str(local.get("path", "")))
            if not local_path.is_file():
                raise HTTPException(
                    status_code=status.HTTP_404_NOT_FOUND, detail="Downloaded file not found"
                )
            media_type, _ = mimetypes.guess_type(local_path.name)
            return Response(
                content=local_path.read_bytes(),
                media_type=media_type or "application/octet-stream",
            )
        except HTTPException:
            raise
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/forward",
        response_model=ForwardResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def forward_message(account_id: UUID, body: ForwardRequest) -> ForwardResponse:
        options: dict[str, Any] = {"@type": "messageSendOptions"}
        if body.schedule_date_utc is not None:
            options["scheduling_state"] = {
                "@type": "messageSchedulingStateSendAtDate",
                "send_date": body.schedule_date_utc,
            }

        query: dict[str, Any] = {
            "@type": "forwardMessages",
            "chat_id": body.to_chat_id,
            "from_chat_id": body.from_chat_id,
            "message_ids": [body.message_id],
            "options": options,
            "send_copy": False,
            "remove_caption": False,
        }
        if body.topic_id is not None:
            query["message_thread_id"] = body.topic_id

        try:
            res = await manager.send_request(account_id, query)
            msgs = res.get("messages") or []
            first = msgs[0] if msgs and msgs[0] else None
            if first is None:
                return ForwardResponse(
                    accepted=False,
                    error_code="TDLIB_ERROR",
                    error_detail="TDLib returned empty messages list on forward",
                )
            msg_id = int(first["id"])
            is_scheduled = first.get("scheduling_state") is not None
            return ForwardResponse(
                accepted=True,
                temp_message_id=msg_id,
                scheduled_message_id=msg_id if is_scheduled else None,
            )
        except TdLibRequestError as exc:
            return ForwardResponse(
                accepted=False,
                error_code=exc.mapped.error_code,
                retry_after_seconds=exc.mapped.retry_after_seconds,
                error_detail=exc.mapped.error_detail,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/scheduled/cancel",
        response_model=CancelScheduledResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def cancel_scheduled_message(
        account_id: UUID, body: CancelScheduledRequest
    ) -> CancelScheduledResponse:
        try:
            sched_res = await manager.send_request(
                account_id,
                {"@type": "getChatScheduledMessages", "chat_id": body.chat_id},
            )
            scheduled_ids = {
                int(m["id"]) for m in (sched_res.get("messages") or []) if m and "id" in m
            }
            if body.scheduled_message_id not in scheduled_ids:
                return CancelScheduledResponse(
                    cancelled=False, already_missing=True, error_code=None
                )

            manager.mark_client_initiated_cancel(
                account_id, body.chat_id, body.scheduled_message_id
            )
            await manager.send_request(
                account_id,
                {
                    "@type": "deleteMessages",
                    "chat_id": body.chat_id,
                    "message_ids": [body.scheduled_message_id],
                    "revoke": True,
                },
            )
            return CancelScheduledResponse(
                cancelled=True, already_missing=False, error_code=None
            )
        except TdLibRequestError as exc:
            return CancelScheduledResponse(
                cancelled=False,
                already_missing=False,
                error_code=exc.mapped.error_code,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/reconcile",
        response_model=ReconcileResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def reconcile_target(
        account_id: UUID, body: ReconcileRequest
    ) -> ReconcileResponse:
        try:
            if body.scheduled_message_id is not None:
                sched_res = await manager.send_request(
                    account_id,
                    {"@type": "getChatScheduledMessages", "chat_id": body.chat_id},
                )
                scheduled_ids = {
                    int(m["id"])
                    for m in (sched_res.get("messages") or [])
                    if m and "id" in m
                }
                if body.scheduled_message_id in scheduled_ids:
                    return ReconcileResponse(
                        evidence="still_scheduled", sent_message_id=None
                    )

            limit = min(max(body.history_limit, 1), 100)
            hist_res = await manager.send_request(
                account_id,
                {
                    "@type": "getChatHistory",
                    "chat_id": body.chat_id,
                    "from_message_id": 0,
                    "offset": 0,
                    "limit": limit,
                    "only_local": False,
                },
            )
            prefix_norm = " ".join(body.source_caption_prefix.split()).lower()
            window_start = body.expected_after_utc - 60
            window_end = body.expected_after_utc + 300

            for msg in hist_res.get("messages") or []:
                if not msg:
                    continue
                sender = msg.get("sender_id") or {}
                if (
                    sender.get("@type") != "messageSenderUser"
                    or int(sender.get("user_id", 0)) != body.sender_user_id
                ):
                    continue

                msg_date = int(msg.get("date", 0))
                if not (window_start <= msg_date <= window_end):
                    continue

                if body.topic_id is not None:
                    if int(msg.get("message_thread_id") or 0) != body.topic_id:
                        continue

                content = msg.get("content") or {}
                if content.get("@type") != "messagePhoto":
                    continue

                if prefix_norm:
                    caption_text = str((content.get("caption") or {}).get("text", ""))
                    caption_norm = " ".join(caption_text.split()).lower()
                    if prefix_norm not in caption_norm:
                        continue

                return ReconcileResponse(
                    evidence="confirmed_sent", sent_message_id=int(msg["id"])
                )

            return ReconcileResponse(evidence="inconclusive", sent_message_id=None)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    return app
