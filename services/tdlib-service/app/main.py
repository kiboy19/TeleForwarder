from __future__ import annotations

from contextlib import asynccontextmanager
import logging
import mimetypes
from pathlib import Path
import time
from typing import Any
from uuid import UUID

from fastapi import Depends, FastAPI, Header, HTTPException, Query, Request, Response, status
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse

from app.client_manager import (
    AccountNotConnectedError,
    ClientManager,
    TdLibRequestError,
    extract_message_topic_id,
)
from app.config import Settings, get_settings
from app.logging_utils import configure_json_logging, redact_sensitive
from app.schemas import (
    AuthStateResponse,
    CancelScheduledRequest,
    CancelScheduledResponse,
    CheckChatPermissionsRequest,
    CheckChatPermissionsResponse,
    ChatsResponse,
    ChatSummary,
    CodeRequest,
    ConnectRequest,
    ForwardRequest,
    ForwardResponse,
    ForumTopicsResponse,
    ForumTopicSummary,
    JoinByLinkRequest,
    JoinByLinkResponse,
    LeaveChatResult,
    LeaveChatsRequest,
    LeaveChatsResponse,
    MessagesResponse,
    PasswordRequest,
    PhoneRequest,
    PhotoMessageSummary,
    ReconcileRequest,
    ReconcileResponse,
    ResolveChatLinksRequest,
    ResolveChatLinksResponse,
    ResolveStoreBotRequest,
    ResolveStoreBotResponse,
    ScheduledMessagesResponse,
    ScheduledMessageSummary,
    VerifyMessageResponse,
)
from app.security import verify_internal_token
from app.tdlib_backend import CtypesTdJsonBackend, TdJsonBackend
from app.webhook import WebhookDispatcher

logger = logging.getLogger("tdlib_service.api")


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
            await wh.aclose()

    app = FastAPI(title="Rajahemat TDLib Internal Service", lifespan=lifespan)
    app.state.manager = manager
    app.state.settings = cfg

    @app.exception_handler(RequestValidationError)
    async def validation_exception_handler(
        _request: Request, exc: RequestValidationError
    ) -> JSONResponse:
        sanitized_errors = redact_sensitive(exc.errors())
        return JSONResponse(
            status_code=422,
            content={"detail": sanitized_errors},
        )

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
        if isinstance(exc, TimeoutError):
            return HTTPException(
                status_code=status.HTTP_504_GATEWAY_TIMEOUT,
                detail="TDLib request timed out",
            )
        if isinstance(exc, TdLibRequestError):
            return HTTPException(
                status_code=status.HTTP_400_BAD_REQUEST,
                detail={
                    "error_code": exc.mapped.error_code,
                    "retry_after_seconds": exc.mapped.retry_after_seconds,
                    "error_detail": exc.mapped.error_detail,
                },
            )
        logger.error(
            "unexpected internal error",
            extra={"context": {"error_type": type(exc).__name__}},
        )
        return HTTPException(
            status_code=status.HTTP_500_INTERNAL_SERVER_ERROR, detail="Internal error"
        )

    loaded_all_chats_at: dict[str, float] = {}

    async def _load_chat_list(
        account_id: UUID, chat_list: dict[str, Any], max_pages: int = 5, limit: int = 200
    ) -> None:
        for _ in range(max_pages):
            try:
                await manager.send_request(
                    account_id,
                    {"@type": "loadChats", "chat_list": chat_list, "limit": limit},
                )
            except TdLibRequestError as exc:
                # TDLib returns 404 when all chats in this list have been loaded.
                if exc.code == 404:
                    break
                break

    async def _ensure_chat_loaded(account_id: UUID, chat_id: int) -> None:
        try:
            await manager.send_request(account_id, {"@type": "getChat", "chat_id": chat_id})
            return
        except TdLibRequestError as exc:
            if exc.mapped.error_code != "CHAT_NOT_FOUND":
                return

        acc_key = str(account_id)
        now_mono = time.monotonic()
        if now_mono - loaded_all_chats_at.get(acc_key, 0.0) >= 60.0:
            await _load_chat_list(account_id, {"@type": "chatListMain"}, max_pages=5, limit=200)
            await _load_chat_list(account_id, {"@type": "chatListArchive"}, max_pages=3, limit=200)
            loaded_all_chats_at[acc_key] = time.monotonic()

        try:
            await manager.send_request(account_id, {"@type": "getChat", "chat_id": chat_id})
            return
        except TdLibRequestError as exc:
            if exc.mapped.error_code != "CHAT_NOT_FOUND":
                return

        if chat_id < -1_000_000_000_000:
            sg_id = abs(chat_id) - 1_000_000_000_000
            try:
                await manager.send_request(
                    account_id,
                    {"@type": "createSupergroupChat", "supergroup_id": sg_id, "force": False},
                )
            except TdLibRequestError:
                pass

    async def _resolve_can_be_forwarded(
        account_id: UUID, chat_id: int, msg: dict[str, Any]
    ) -> bool:
        if "can_be_forwarded" in msg:
            return bool(msg["can_be_forwarded"])
        try:
            props = await manager.send_request(
                account_id,
                {
                    "@type": "getMessageProperties",
                    "chat_id": chat_id,
                    "message_id": int(msg["id"]),
                },
            )
            return bool(props.get("can_be_forwarded", False))
        except TdLibRequestError:
            return False

    async def _fetch_chat_history(
        account_id: UUID,
        chat_id: int,
        limit: int,
        from_message_id: int = 0,
        max_pages: int = 10,
    ) -> list[dict[str, Any]]:
        collected: list[dict[str, Any]] = []
        seen_ids: set[int] = set()
        cursor = from_message_id
        for _ in range(max_pages):
            remaining = limit - len(collected)
            if remaining <= 0:
                break
            res = await manager.send_request(
                account_id,
                {
                    "@type": "getChatHistory",
                    "chat_id": chat_id,
                    "from_message_id": cursor,
                    "offset": 0,
                    "limit": remaining,
                    "only_local": False,
                },
            )
            batch = [m for m in (res.get("messages") or []) if m and "id" in m]
            if not batch:
                break
            added = 0
            for m in batch:
                mid = int(m["id"])
                if mid not in seen_ids:
                    seen_ids.add(mid)
                    collected.append(m)
                    added += 1
            if added == 0:
                break
            oldest_id = int(batch[-1]["id"])
            if oldest_id == cursor:
                break
            cursor = oldest_id
        return collected[:limit]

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
        try:
            disconnected = await manager.disconnect_account(account_id)
            return {"disconnected": disconnected}
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/logout",
        dependencies=[Depends(require_internal_token)],
    )
    async def logout_account(account_id: UUID) -> dict[str, bool]:
        try:
            logged_out = await manager.logout_account(account_id)
            return {"logged_out": logged_out}
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    def _evaluate_can_send_photos(
        chat: dict[str, Any], member_status: dict[str, Any] | None
    ) -> bool:
        perms = chat.get("permissions") or {}
        default_allowed = bool(
            perms.get("can_send_photos", perms.get("can_send_media_messages", True))
        )
        status_type = (member_status or {}).get("@type", "")
        if status_type in ("chatMemberStatusCreator", "chatMemberStatusAdministrator"):
            return True
        if status_type in ("chatMemberStatusLeft", "chatMemberStatusBanned"):
            return False
        if status_type == "chatMemberStatusRestricted":
            if not bool((member_status or {}).get("is_member", True)):
                return False
            r_perms = (member_status or {}).get("permissions") or {}
            return bool(
                r_perms.get(
                    "can_send_photos",
                    r_perms.get("can_send_media_messages", default_allowed),
                )
            )
        return default_allowed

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
            try:
                await manager.send_request(
                    account_id, {"@type": "loadChats", "limit": limit}
                )
            except TdLibRequestError as exc:
                # TDLib returns 404 when all chats have already been loaded.
                if exc.code != 404:
                    raise

            chats_res = await manager.send_request(
                account_id, {"@type": "getChats", "limit": limit}
            )
            results: list[ChatSummary] = []
            q_lower = query.strip().lower()

            for cid in chats_res.get("chat_ids", []):
                chat = await manager.send_request(
                    account_id, {"@type": "getChat", "chat_id": int(cid)}
                )
                title = str(chat.get("title", ""))
                if q_lower and q_lower not in title.lower():
                    continue

                ctype_obj = chat.get("type") or {}
                ctype = ctype_obj.get("@type", "")

                chat_link: str | None = None
                member_status: dict[str, Any] | None = None
                if ctype == "chatTypeBasicGroup":
                    is_forum = False
                    chat_kind = "basic_group"
                    if ctype_obj.get("basic_group_id"):
                        try:
                            bg = await manager.send_request(
                                account_id,
                                {
                                    "@type": "getBasicGroup",
                                    "basic_group_id": int(ctype_obj["basic_group_id"]),
                                },
                            )
                            member_status = bg.get("status")
                        except TdLibRequestError:
                            member_status = None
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
                    member_status = sg.get("status")
                    usernames = sg.get("usernames") or {}
                    active_names = usernames.get("active_usernames") or []
                    uname = (
                        usernames.get("editable_username")
                        or (active_names[0] if active_names else None)
                        or sg.get("username")
                    )
                    if isinstance(uname, str) and uname.strip():
                        chat_link = f"https://t.me/{uname.strip().lstrip('@')}"
                else:
                    continue

                can_send_photos = _evaluate_can_send_photos(chat, member_status)
                results.append(
                    ChatSummary(
                        chat_id=int(chat["id"]),
                        title=title,
                        chat_type=chat_kind,
                        is_forum=is_forum,
                        can_send_photos=can_send_photos,
                        chat_link=chat_link,
                    )
                )

            return ChatsResponse(chats=results)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/chats/check-permissions",
        response_model=CheckChatPermissionsResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def check_chat_permissions(
        account_id: UUID, body: CheckChatPermissionsRequest
    ) -> CheckChatPermissionsResponse:
        session = manager.get_session(account_id)
        if session is None:
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail="Account is not connected",
            )
        if session.auth_status != "ready":
            raise HTTPException(
                status_code=status.HTTP_409_CONFLICT,
                detail=f"Account is not ready (status: {session.auth_status})",
            )

        permissions: dict[str, bool | None] = {}
        seen: set[int] = set()
        for raw_cid in body.chat_ids:
            cid = int(raw_cid)
            if cid in seen:
                continue
            seen.add(cid)
            can_send: bool | None = None
            try:
                await _ensure_chat_loaded(account_id, cid)
                chat = await manager.send_request(account_id, {"@type": "getChat", "chat_id": cid})
                ctype_obj = chat.get("type") or {}
                ctype = ctype_obj.get("@type", "")
                member_status: dict[str, Any] | None = None

                if ctype == "chatTypeSupergroup" and ctype_obj.get("supergroup_id"):
                    sg = await manager.send_request(
                        account_id,
                        {
                            "@type": "getSupergroup",
                            "supergroup_id": int(ctype_obj["supergroup_id"]),
                        },
                    )
                    member_status = sg.get("status")
                elif ctype == "chatTypeBasicGroup" and ctype_obj.get("basic_group_id"):
                    try:
                        bg = await manager.send_request(
                            account_id,
                            {
                                "@type": "getBasicGroup",
                                "basic_group_id": int(ctype_obj["basic_group_id"]),
                            },
                        )
                        member_status = bg.get("status")
                    except TdLibRequestError:
                        member_status = None

                can_send = _evaluate_can_send_photos(chat, member_status)
            except TdLibRequestError:
                can_send = None
            permissions[str(cid)] = can_send

        return CheckChatPermissionsResponse(permissions=permissions)

    @app.post(
        "/accounts/{account_id}/chats/leave",
        response_model=LeaveChatsResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def leave_chats(
        account_id: UUID, body: LeaveChatsRequest
    ) -> LeaveChatsResponse:
        session = manager.get_session(account_id)
        if session is None:
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail="Account is not connected",
            )
        if session.auth_status != "ready":
            raise HTTPException(
                status_code=status.HTTP_409_CONFLICT,
                detail=f"Account is not ready (status: {session.auth_status})",
            )

        results: list[LeaveChatResult] = []
        seen: set[int] = set()

        for raw_cid in body.chat_ids:
            cid = int(raw_cid)
            if cid in seen:
                continue
            seen.add(cid)

            try:
                await _ensure_chat_loaded(account_id, cid)
                chat = await manager.send_request(account_id, {"@type": "getChat", "chat_id": cid})
            except TdLibRequestError as exc:
                if exc.mapped.error_code in ("CHAT_NOT_FOUND", "CHANNEL_PRIVATE"):
                    results.append(LeaveChatResult(chat_id=cid, outcome="already_left"))
                else:
                    results.append(
                        LeaveChatResult(
                            chat_id=cid,
                            outcome="failed",
                            error_code=exc.mapped.error_code,
                            error_detail=exc.mapped.error_detail,
                        )
                    )
                continue

            ctype_obj = chat.get("type") or {}
            ctype = ctype_obj.get("@type", "")
            member_status_type = ""

            if ctype == "chatTypeSupergroup":
                if ctype_obj.get("is_channel", False):
                    results.append(
                        LeaveChatResult(
                            chat_id=cid,
                            outcome="skipped_not_group",
                            error_code="NOT_A_GROUP",
                            error_detail="Channel tidak diproses oleh fitur keluar grup.",
                        )
                    )
                    continue
                if ctype_obj.get("supergroup_id"):
                    try:
                        sg = await manager.send_request(
                            account_id,
                            {
                                "@type": "getSupergroup",
                                "supergroup_id": int(ctype_obj["supergroup_id"]),
                            },
                        )
                        if sg.get("is_channel", False):
                            results.append(
                                LeaveChatResult(
                                    chat_id=cid,
                                    outcome="skipped_not_group",
                                    error_code="NOT_A_GROUP",
                                    error_detail="Channel tidak diproses oleh fitur keluar grup.",
                                )
                            )
                            continue
                        member_status_type = str((sg.get("status") or {}).get("@type", ""))
                    except TdLibRequestError:
                        member_status_type = ""
            elif ctype == "chatTypeBasicGroup":
                if ctype_obj.get("basic_group_id"):
                    try:
                        bg = await manager.send_request(
                            account_id,
                            {
                                "@type": "getBasicGroup",
                                "basic_group_id": int(ctype_obj["basic_group_id"]),
                            },
                        )
                        member_status_type = str((bg.get("status") or {}).get("@type", ""))
                    except TdLibRequestError:
                        member_status_type = ""
            else:
                results.append(
                    LeaveChatResult(
                        chat_id=cid,
                        outcome="skipped_not_group",
                        error_code="NOT_A_GROUP",
                        error_detail="Hanya grup Telegram yang dapat ditinggalkan.",
                    )
                )
                continue

            if member_status_type in ("chatMemberStatusLeft", "chatMemberStatusBanned"):
                results.append(LeaveChatResult(chat_id=cid, outcome="already_left"))
                continue

            if member_status_type == "chatMemberStatusCreator":
                results.append(
                    LeaveChatResult(
                        chat_id=cid,
                        outcome="skipped_owner",
                        error_code="CHAT_OWNER",
                        error_detail="Akun adalah pemilik (Creator) grup ini.",
                    )
                )
                continue

            try:
                await manager.send_request(account_id, {"@type": "leaveChat", "chat_id": cid})
                results.append(LeaveChatResult(chat_id=cid, outcome="left"))
            except TdLibRequestError as exc:
                raw_upper = (exc.mapped.error_detail or "").upper()
                if (
                    exc.mapped.error_code in ("CHAT_NOT_FOUND", "CHANNEL_PRIVATE")
                    or "USER_NOT_PARTICIPANT" in raw_upper
                    or "NOT A MEMBER" in raw_upper
                ):
                    results.append(LeaveChatResult(chat_id=cid, outcome="already_left"))
                else:
                    results.append(
                        LeaveChatResult(
                            chat_id=cid,
                            outcome="failed",
                            error_code=exc.mapped.error_code,
                            error_detail=exc.mapped.error_detail,
                        )
                    )

        return LeaveChatsResponse(results=results)

    @app.post(
        "/accounts/{account_id}/chats/resolve-links",
        response_model=ResolveChatLinksResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def resolve_chat_links(
        account_id: UUID, body: ResolveChatLinksRequest
    ) -> ResolveChatLinksResponse:
        session = manager.get_session(account_id)
        if session is None:
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail="Account is not connected",
            )
        if session.auth_status != "ready":
            raise HTTPException(
                status_code=status.HTTP_409_CONFLICT,
                detail=f"Account is not ready (status: {session.auth_status})",
            )

        links: dict[str, str | None] = {}
        seen: set[int] = set()
        for raw_cid in body.chat_ids:
            cid = int(raw_cid)
            if cid in seen:
                continue
            seen.add(cid)
            resolved_link: str | None = None
            try:
                await _ensure_chat_loaded(account_id, cid)
                chat = await manager.send_request(account_id, {"@type": "getChat", "chat_id": cid})
                ctype_obj = chat.get("type") or {}
                ctype = ctype_obj.get("@type", "")

                if ctype == "chatTypeSupergroup" and ctype_obj.get("supergroup_id"):
                    sg_id = int(ctype_obj["supergroup_id"])
                    sg = await manager.send_request(
                        account_id, {"@type": "getSupergroup", "supergroup_id": sg_id}
                    )
                    usernames = sg.get("usernames") or {}
                    active_names = usernames.get("active_usernames") or []
                    uname = (
                        usernames.get("editable_username")
                        or (active_names[0] if active_names else None)
                        or sg.get("username")
                    )
                    if isinstance(uname, str) and uname.strip():
                        resolved_link = f"https://t.me/{uname.strip().lstrip('@')}"
                    else:
                        try:
                            full = await manager.send_request(
                                account_id,
                                {"@type": "getSupergroupFullInfo", "supergroup_id": sg_id},
                            )
                            inv = (full.get("invite_link") or {}).get("invite_link")
                            if isinstance(inv, str) and inv.strip():
                                resolved_link = inv.strip()
                        except TdLibRequestError:
                            pass
                elif ctype == "chatTypeBasicGroup" and ctype_obj.get("basic_group_id"):
                    bg_id = int(ctype_obj["basic_group_id"])
                    try:
                        full = await manager.send_request(
                            account_id,
                            {"@type": "getBasicGroupFullInfo", "basic_group_id": bg_id},
                        )
                        inv = (full.get("invite_link") or {}).get("invite_link")
                        if isinstance(inv, str) and inv.strip():
                            resolved_link = inv.strip()
                    except TdLibRequestError:
                        pass
            except TdLibRequestError:
                resolved_link = None
            links[str(cid)] = resolved_link

        return ResolveChatLinksResponse(links=links)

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
                    "offset_forum_topic_id": 0,
                    "offset_message_thread_id": 0,
                    "limit": limit,
                },
            )
            topics: list[ForumTopicSummary] = []
            for item in res.get("topics", []):
                info = item.get("info") or {}
                raw_topic_id = info.get("forum_topic_id") or info.get("message_thread_id")
                if raw_topic_id is None:
                    continue
                topics.append(
                    ForumTopicSummary(
                        topic_id=int(raw_topic_id),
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
            raw_msgs = await _fetch_chat_history(
                account_id, chat_id, limit=limit, from_message_id=from_message_id
            )
            items: list[PhotoMessageSummary] = []
            for msg in raw_msgs:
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
                can_forward = await _resolve_can_be_forwarded(account_id, chat_id, msg)
                items.append(
                    PhotoMessageSummary(
                        message_id=int(msg["id"]),
                        date_utc=int(msg.get("date", 0)),
                        caption=str(caption_obj.get("text", "")),
                        can_be_forwarded=can_forward,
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
            can_forward = await _resolve_can_be_forwarded(account_id, chat_id, msg)
            return VerifyMessageResponse(
                exists=True,
                can_be_forwarded=can_forward,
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

    @app.get(
        "/accounts/{account_id}/chats/{chat_id}/scheduled",
        response_model=ScheduledMessagesResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def list_scheduled_messages(
        account_id: UUID, chat_id: int
    ) -> ScheduledMessagesResponse:
        try:
            await _ensure_chat_loaded(account_id, chat_id)
            res = await manager.send_request(
                account_id,
                {"@type": "getChatScheduledMessages", "chat_id": chat_id},
            )
            items = [
                ScheduledMessageSummary(
                    message_id=int(m["id"]),
                    date_utc=int(
                        (m.get("scheduling_state") or {}).get("send_date")
                        or m.get("date", 0)
                    ),
                    topic_id=extract_message_topic_id(m),
                )
                for m in (res.get("messages") or [])
                if m and "id" in m
            ]
            return ScheduledMessagesResponse(messages=items)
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
            # Support both modern TDLib (`topic_id`) and legacy (`message_thread_id`).
            query["topic_id"] = {
                "@type": "messageTopicForum",
                "forum_topic_id": body.topic_id,
            }
            query["message_thread_id"] = body.topic_id

        try:
            await _ensure_chat_loaded(account_id, body.to_chat_id)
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
            is_confirmed_server_id = first.get("sending_state") is None
            return ForwardResponse(
                accepted=True,
                temp_message_id=msg_id,
                scheduled_message_id=(
                    msg_id if (is_scheduled and is_confirmed_server_id) else None
                ),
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
        marked = False
        try:
            await _ensure_chat_loaded(account_id, body.chat_id)
            sched_res = await manager.send_request(
                account_id,
                {"@type": "getChatScheduledMessages", "chat_id": body.chat_id},
            )
            scheduled_ids = {
                int(m["id"]) for m in (sched_res.get("messages") or []) if m and "id" in m
            }
            if body.scheduled_message_id not in scheduled_ids:
                return CancelScheduledResponse(
                    cancelled=False, already_missing=True, error_code=None, error_detail=None
                )

            manager.mark_client_initiated_cancel(
                account_id, body.chat_id, body.scheduled_message_id
            )
            marked = True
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
                cancelled=True, already_missing=False, error_code=None, error_detail=None
            )
        except TdLibRequestError as exc:
            if marked:
                manager.unmark_client_initiated_cancel(
                    account_id, body.chat_id, body.scheduled_message_id
                )
            return CancelScheduledResponse(
                cancelled=False,
                already_missing=False,
                error_code=exc.mapped.error_code,
                error_detail=exc.mapped.error_detail,
            )
        except Exception as exc:
            if marked:
                manager.unmark_client_initiated_cancel(
                    account_id, body.chat_id, body.scheduled_message_id
                )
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
            await _ensure_chat_loaded(account_id, body.chat_id)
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
            history_msgs = await _fetch_chat_history(account_id, body.chat_id, limit=limit)
            prefix_norm = " ".join(body.source_caption_prefix.split()).lower()
            window_start = body.expected_after_utc - 60
            window_end = body.expected_after_utc + 300

            for msg in history_msgs:
                sender = msg.get("sender_id") or {}
                raw_uid = sender.get("user_id")
                if (
                    sender.get("@type") != "messageSenderUser"
                    or raw_uid is None
                    or int(raw_uid) != body.sender_user_id
                ):
                    continue

                msg_date = int(msg.get("date", 0))
                if not (window_start <= msg_date <= window_end):
                    continue

                msg_topic_id = extract_message_topic_id(msg)
                if body.topic_id is not None:
                    if msg_topic_id != body.topic_id:
                        continue
                else:
                    if msg_topic_id is not None:
                        continue

                content = msg.get("content") or {}
                if content.get("@type") != "messagePhoto":
                    continue

                caption_text = str((content.get("caption") or {}).get("text", ""))
                caption_norm = " ".join(caption_text.split()).lower()
                if prefix_norm:
                    if prefix_norm not in caption_norm:
                        continue
                else:
                    if caption_norm != "":
                        continue

                return ReconcileResponse(
                    evidence="confirmed_sent", sent_message_id=int(msg["id"])
                )

            return ReconcileResponse(evidence="inconclusive", sent_message_id=None)
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

    @app.post(
        "/accounts/{account_id}/chats/join-link",
        response_model=JoinByLinkResponse,
        dependencies=[Depends(require_internal_token)],
    )
    async def join_chat_by_link(
        account_id: UUID, body: JoinByLinkRequest
    ) -> JoinByLinkResponse:
        session = manager.get_session(account_id)
        if session is None:
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail="Account is not connected",
            )
        if session.auth_status != "ready":
            raise HTTPException(
                status_code=status.HTTP_409_CONFLICT,
                detail=f"Account is not ready (status: {session.auth_status})",
            )

        def _status_is_member(status_obj: dict[str, Any] | None) -> bool:
            st = (status_obj or {}).get("@type", "")
            if st in (
                "chatMemberStatusMember",
                "chatMemberStatusAdministrator",
                "chatMemberStatusCreator",
            ):
                return True
            if st == "chatMemberStatusRestricted":
                return bool((status_obj or {}).get("is_member", False))
            return False

        async def _inspect_chat(chat_obj: dict[str, Any]) -> tuple[bool, bool, bool]:
            """Returns (is_group, is_member, is_forum)."""
            ctype_obj = chat_obj.get("type") or {}
            ctype = ctype_obj.get("@type", "")

            if ctype in ("chatTypePrivate", "chatTypeSecret"):
                return (False, False, False)

            if ctype == "chatTypeSupergroup":
                if bool(ctype_obj.get("is_channel", False)):
                    return (False, False, False)
                sg_id = ctype_obj.get("supergroup_id")
                if sg_id:
                    try:
                        sg = await manager.send_request(
                            account_id,
                            {"@type": "getSupergroup", "supergroup_id": int(sg_id)},
                        )
                        if bool(sg.get("is_channel", False)):
                            return (False, False, False)
                        return (
                            True,
                            _status_is_member(sg.get("status")),
                            bool(sg.get("is_forum", False)),
                        )
                    except TdLibRequestError:
                        return (True, False, False)
                return (True, False, False)

            if ctype == "chatTypeBasicGroup":
                bg_id = ctype_obj.get("basic_group_id")
                if bg_id:
                    try:
                        bg = await manager.send_request(
                            account_id,
                            {"@type": "getBasicGroup", "basic_group_id": int(bg_id)},
                        )
                        return (True, _status_is_member(bg.get("status")), False)
                    except TdLibRequestError:
                        return (True, False, False)
                return (True, False, False)

            return (False, False, False)

        if body.link_kind == "invite_link":
            info_title: str | None = None
            try:
                info = await manager.send_request(
                    account_id,
                    {"@type": "checkChatInviteLink", "invite_link": body.link.strip()},
                )
            except TdLibRequestError as exc:
                return JoinByLinkResponse(
                    outcome="failed",
                    error_code=exc.mapped.error_code,
                    retry_after_seconds=exc.mapped.retry_after_seconds,
                    error_detail=exc.mapped.error_detail,
                )
            except Exception as exc:
                raise _handle_manager_error(exc) from exc

            info_title = str(info.get("title") or "") or None
            invite_chat_type = (info.get("type") or {}).get("@type", "")
            if invite_chat_type == "inviteLinkChatTypeChannel":
                return JoinByLinkResponse(
                    outcome="failed",
                    chat_title=info_title,
                    error_code="NOT_A_GROUP",
                    error_detail="Link mengarah ke channel broadcast, bukan grup Telegram.",
                )

            existing_chat_id = int(info.get("chat_id") or 0)
            accessible_for = int(info.get("accessible_for") or 0)
            if existing_chat_id != 0 and accessible_for == 0:
                try:
                    existing_chat = await manager.send_request(
                        account_id, {"@type": "getChat", "chat_id": existing_chat_id}
                    )
                    is_group, is_member, is_forum = await _inspect_chat(existing_chat)
                    if not is_group:
                        return JoinByLinkResponse(
                            outcome="failed",
                            chat_id=existing_chat_id,
                            chat_title=info_title,
                            error_code="NOT_A_GROUP",
                            error_detail="Link mengarah ke channel broadcast/akun pribadi, bukan grup Telegram.",
                        )
                    if is_member:
                        return JoinByLinkResponse(
                            outcome="already_member",
                            chat_id=existing_chat_id,
                            chat_title=str(existing_chat.get("title") or "") or info_title,
                            is_forum=is_forum,
                        )
                except TdLibRequestError:
                    pass

            try:
                joined_chat = await manager.send_request(
                    account_id,
                    {"@type": "joinChatByInviteLink", "invite_link": body.link.strip()},
                )
            except TdLibRequestError as exc:
                if exc.mapped.error_code == "INVITE_REQUEST_SENT":
                    return JoinByLinkResponse(
                        outcome="join_request_sent",
                        chat_title=info_title,
                    )
                if exc.mapped.error_code == "USER_ALREADY_PARTICIPANT":
                    return JoinByLinkResponse(
                        outcome="already_member",
                        chat_title=info_title,
                    )
                return JoinByLinkResponse(
                    outcome="failed",
                    chat_title=info_title,
                    error_code=exc.mapped.error_code,
                    retry_after_seconds=exc.mapped.retry_after_seconds,
                    error_detail=exc.mapped.error_detail,
                )
            except Exception as exc:
                raise _handle_manager_error(exc) from exc

            _, _, joined_is_forum = await _inspect_chat(joined_chat)
            return JoinByLinkResponse(
                outcome="joined",
                chat_id=int(joined_chat["id"]) if joined_chat.get("id") is not None else None,
                chat_title=str(joined_chat.get("title") or "") or info_title,
                is_forum=joined_is_forum,
            )

        # public_username flow
        raw_link = body.link.strip().split("#", 1)[0].split("?", 1)[0]
        username = raw_link.rstrip("/").split("/")[-1].lstrip("@")
        try:
            chat = await manager.send_request(
                account_id,
                {"@type": "searchPublicChat", "username": username},
            )
        except TdLibRequestError as exc:
            return JoinByLinkResponse(
                outcome="failed",
                error_code=exc.mapped.error_code,
                retry_after_seconds=exc.mapped.retry_after_seconds,
                error_detail=exc.mapped.error_detail,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

        chat_id = int(chat["id"])
        chat_title = str(chat.get("title") or "") or None
        is_group, is_member, is_forum = await _inspect_chat(chat)

        if not is_group:
            return JoinByLinkResponse(
                outcome="failed",
                chat_id=chat_id,
                chat_title=chat_title,
                error_code="NOT_A_GROUP",
                error_detail="Link mengarah ke channel broadcast, akun pribadi, atau bot (bukan grup Telegram).",
            )

        if is_member:
            return JoinByLinkResponse(
                outcome="already_member",
                chat_id=chat_id,
                chat_title=chat_title,
                is_forum=is_forum,
            )

        try:
            await manager.send_request(account_id, {"@type": "joinChat", "chat_id": chat_id})
        except TdLibRequestError as exc:
            if exc.mapped.error_code == "INVITE_REQUEST_SENT":
                return JoinByLinkResponse(
                    outcome="join_request_sent",
                    chat_id=chat_id,
                    chat_title=chat_title,
                    is_forum=is_forum,
                )
            if exc.mapped.error_code == "USER_ALREADY_PARTICIPANT":
                return JoinByLinkResponse(
                    outcome="already_member",
                    chat_id=chat_id,
                    chat_title=chat_title,
                    is_forum=is_forum,
                )
            return JoinByLinkResponse(
                outcome="failed",
                chat_id=chat_id,
                chat_title=chat_title,
                is_forum=is_forum,
                error_code=exc.mapped.error_code,
                retry_after_seconds=exc.mapped.retry_after_seconds,
                error_detail=exc.mapped.error_detail,
            )
        except Exception as exc:
            raise _handle_manager_error(exc) from exc

        return JoinByLinkResponse(
            outcome="joined",
            chat_id=chat_id,
            chat_title=chat_title,
            is_forum=is_forum,
        )

    return app
