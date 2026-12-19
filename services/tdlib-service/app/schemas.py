from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, Field


class ConnectRequest(BaseModel):
    encryption_key_b64: str = Field(min_length=1)


class PhoneRequest(BaseModel):
    phone_number: str = Field(min_length=4, max_length=32)


class CodeRequest(BaseModel):
    code: str = Field(min_length=2, max_length=16)


class PasswordRequest(BaseModel):
    password: str = Field(min_length=1)


class AuthStateResponse(BaseModel):
    auth_status: str
    telegram_user_id: int | None = None
    username: str | None = None


class ResolveStoreBotRequest(BaseModel):
    bot_username: str = Field(min_length=2, max_length=64)


class ResolveStoreBotResponse(BaseModel):
    chat_id: int
    title: str


class ChatSummary(BaseModel):
    chat_id: int
    title: str
    chat_type: str
    is_forum: bool
    can_send_photos: bool
    chat_link: str | None = None


class ChatsResponse(BaseModel):
    chats: list[ChatSummary]


class ResolveChatLinksRequest(BaseModel):
    chat_ids: list[int] = Field(min_length=1, max_length=200)


class ResolveChatLinksResponse(BaseModel):
    links: dict[str, str | None]


class CheckChatPermissionsRequest(BaseModel):
    chat_ids: list[int] = Field(min_length=1, max_length=200)


class CheckChatPermissionsResponse(BaseModel):
    permissions: dict[str, bool | None]


class LeaveChatsRequest(BaseModel):
    chat_ids: list[int] = Field(min_length=1, max_length=100)


class LeaveChatResult(BaseModel):
    chat_id: int
    outcome: Literal["left", "already_left", "skipped_not_group", "skipped_owner", "failed"]
    error_code: str | None = None
    error_detail: str | None = None


class LeaveChatsResponse(BaseModel):
    results: list[LeaveChatResult]


class ForumTopicSummary(BaseModel):
    topic_id: int
    title: str
    is_closed: bool


class ForumTopicsResponse(BaseModel):
    topics: list[ForumTopicSummary]


class PhotoMessageSummary(BaseModel):
    message_id: int
    date_utc: int
    caption: str
    can_be_forwarded: bool
    photo_file_id: int


class MessagesResponse(BaseModel):
    messages: list[PhotoMessageSummary]


class VerifyMessageResponse(BaseModel):
    exists: bool
    can_be_forwarded: bool
    has_photo: bool


class ForwardRequest(BaseModel):
    from_chat_id: int
    message_id: int
    to_chat_id: int
    topic_id: int | None = None
    schedule_date_utc: int | None = None
    idempotency_ref: str | None = None


class ForwardResponse(BaseModel):
    accepted: bool
    temp_message_id: int | None = None
    scheduled_message_id: int | None = None
    error_code: str | None = None
    retry_after_seconds: int | None = None
    error_detail: str | None = None


class CancelScheduledRequest(BaseModel):
    chat_id: int
    scheduled_message_id: int


class CancelScheduledResponse(BaseModel):
    cancelled: bool
    already_missing: bool
    error_code: str | None = None
    error_detail: str | None = None


class ReconcileRequest(BaseModel):
    chat_id: int
    topic_id: int | None = None
    scheduled_message_id: int | None = None
    expected_after_utc: int
    source_caption_prefix: str = ""
    sender_user_id: int = Field(gt=0)
    history_limit: int = Field(default=50, ge=1, le=100)


class ScheduledMessageSummary(BaseModel):
    message_id: int
    date_utc: int
    topic_id: int | None = None


class ScheduledMessagesResponse(BaseModel):
    messages: list[ScheduledMessageSummary]


class ReconcileResponse(BaseModel):
    evidence: Literal["still_scheduled", "confirmed_sent", "inconclusive"]
    sent_message_id: int | None = None


class JoinByLinkRequest(BaseModel):
    link: str = Field(min_length=3, max_length=255)
    link_kind: Literal["invite_link", "public_username"]


class JoinByLinkResponse(BaseModel):
    outcome: Literal["joined", "already_member", "join_request_sent", "failed"]
    chat_id: int | None = None
    chat_title: str | None = None
    is_forum: bool = False
    error_code: str | None = None
    retry_after_seconds: int | None = None
    error_detail: str | None = None
