from __future__ import annotations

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


class ChatsResponse(BaseModel):
    chats: list[ChatSummary]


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
