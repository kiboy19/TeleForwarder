from __future__ import annotations

import asyncio
from pathlib import Path
from uuid import uuid4

import pytest

from app.client_manager import ClientManager
from app.logging_utils import redact_sensitive


def test_c1_forum_topic_schema_and_get_message_properties_protected_content(
    api_client, fake_backend, ready_account_id
):
    """C1: Modern TDLib uses MessageTopic/forum_topic_id & getMessageProperties for can_be_forwarded."""
    headers = {"X-Internal-Token": "test-internal-token"}
    supergroup_id = -1001987654321
    topic_id = 4294967296
    bot_chat_id = 777000123456

    # Switch fake backend to modern TDLib schema (forum_topic_id + messageTopicForum + getMessageProperties)
    fake_backend.use_modern_tdlib_schema = True
    fake_backend.protected_message_ids.add(900719925474099)

    topics = api_client.get(
        f"/accounts/{ready_account_id}/chats/{supergroup_id}/topics", headers=headers
    )
    assert topics.status_code == 200
    assert topics.json()["topics"][0]["topic_id"] == topic_id

    # Protected message must be detected via getMessageProperties, NOT silently defaulted to True
    verify = api_client.get(
        f"/accounts/{ready_account_id}/chats/{bot_chat_id}/messages/900719925474099/verify",
        headers=headers,
    )
    assert verify.status_code == 200
    assert verify.json()["can_be_forwarded"] is False

    msgs = api_client.get(
        f"/accounts/{ready_account_id}/chats/{bot_chat_id}/messages?limit=30",
        headers=headers,
    )
    assert msgs.status_code == 200
    assert msgs.json()["messages"][0]["can_be_forwarded"] is False

    # forwardMessages must pass topic_id as messageTopicForum
    fwd = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": bot_chat_id,
            "message_id": 900719925474099,
            "to_chat_id": supergroup_id,
            "topic_id": topic_id,
        },
    )
    assert fwd.status_code == 200
    last_fwd = fake_backend.last_query("forwardMessages")
    assert last_fwd.get("topic_id") == {
        "@type": "messageTopicForum",
        "forum_topic_id": topic_id,
    }


def test_c2_http_422_and_pydantic_error_dicts_redact_secrets(api_client):
    """C2: Invalid auth payloads must never echo secrets in 422 response or redacted error dicts."""
    headers = {"X-Internal-Token": "test-internal-token"}
    acc_id = str(uuid4())

    # Phone too short triggers 422 RequestValidationError
    res_phone = api_client.post(
        f"/accounts/{acc_id}/auth/phone",
        headers=headers,
        json={"phone_number": "123"},
    )
    assert res_phone.status_code == 422
    assert "123" not in res_phone.text

    # Invalid OTP length triggers 422 RequestValidationError
    res_code = api_client.post(
        f"/accounts/{acc_id}/auth/code",
        headers=headers,
        json={"code": "9"},
    )
    assert res_code.status_code == 422
    assert '"input": "9"' not in res_code.text
    assert '"input":"9"' not in res_code.text

    # Pydantic validation error dict logged via redact_sensitive
    pydantic_err = {
        "type": "string_too_short",
        "loc": ["body", "password"],
        "msg": "String should have at least 1 character",
        "input": "super-secret-pw",
    }
    redacted = redact_sensitive(pydantic_err)
    assert redacted["input"] == "[REDACTED]"


@pytest.mark.asyncio
async def test_c3_ready_state_waits_for_get_me_and_populates_user_id(
    fake_backend, test_settings, webhook_recorder
):
    """C3: submit_password must not return ready before getMe populates telegram_user_id."""
    fake_backend.get_me_delay_seconds = 0.35
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5")
        await manager.submit_phone(acc_id, "+6281234")
        await manager.submit_code(acc_id, "12345")
        state = await manager.submit_password(acc_id, "pw-2fa")
        assert state.auth_status == "ready"
        assert state.telegram_user_id is not None
        assert state.username is not None
    finally:
        manager.stop()


def test_c4_forward_pending_scheduled_does_not_return_temp_id_as_scheduled_id(
    api_client, fake_backend, ready_account_id
):
    """C4: Pending forwardMessages returns temp_message_id only, not confirmed scheduled_message_id."""
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.return_pending_sending_state = True

    res = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": 777000123456,
            "message_id": 900719925474099,
            "to_chat_id": -1001987654321,
            "schedule_date_utc": 1_900_000_000,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["accepted"] is True
    assert body["temp_message_id"] is not None
    assert body["scheduled_message_id"] is None


@pytest.mark.asyncio
async def test_i1_reconnect_closes_old_client_and_set_params_error_sets_error_state(
    fake_backend, test_settings, webhook_recorder
):
    """I1: Reconnecting a revoked account closes old client_id; setTdlibParameters errors surface."""
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5")
        await manager.submit_phone(acc_id, "+628111")
        await manager.submit_code(acc_id, "11111")
        await manager.submit_password(acc_id, "pw")
        old_cid = manager.get_session(acc_id).client_id

        fake_backend.push_auth_revoked(old_cid)
        await webhook_recorder.wait_for_event(
            "auth_state_changed",
            predicate=lambda e: e["payload"].get("auth_status") == "revoked",
        )

        # Reconnecting must close old client_id first
        state = await manager.connect_account(acc_id, "a2V5")
        assert state.client_id != old_cid
        assert any(cid == old_cid and q.get("@type") == "close" for cid, q in fake_backend.queries)

        # Bad encryption key on setTdlibParameters must transition to error instead of hanging connecting
        acc_bad = uuid4()
        fake_backend.fail_next_set_params = (400, "Wrong encryption key")
        bad_state = await manager.connect_account(acc_bad, "YmFk")
        assert bad_state.auth_status == "error"
    finally:
        manager.stop()


def test_i2_and_i3_reconcile_paginates_history_and_blocks_false_positives(
    api_client, fake_backend, ready_account_id
):
    """I2 & I3: Paginate getChatHistory, reject topic mismatch when topic_id=None, and strict empty caption."""
    headers = {"X-Internal-Token": "test-internal-token"}
    chat_id = -1001987654321

    # Seed 2 messages so pagination (1 per page) must fetch page 2 to find the match
    fake_backend.history_page_size = 1
    fake_backend.seed_history_messages(
        chat_id,
        [
            {
                "id": 8101,
                "sender_user_id": 900001,
                "date": 1_800_000_010,
                "topic_id": 0,
                "caption": "",  # captionless promo photo
            },
            {
                "id": 8102,
                "sender_user_id": 900001,
                "date": 1_800_000_020,
                "topic_id": 4294967296,  # inside a forum topic
                "caption": "UNRELATED PHOTO WITH CAPTION",
            },
        ],
    )

    # Asking for non-topic (topic_id=None) + captionless (source_caption_prefix="")
    # must NOT match 8102 (wrong topic AND non-empty caption), and MUST paginate to find 8101!
    res = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "topic_id": None,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "",
            "sender_user_id": 900001,
            "history_limit": 50,
        },
    )
    assert res.status_code == 200
    assert res.json() == {"evidence": "confirmed_sent", "sent_message_id": 8101}

    # sender_user_id=0 must be rejected with 422
    bad_sender = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "",
            "sender_user_id": 0,
            "history_limit": 50,
        },
    )
    assert bad_sender.status_code == 422


@pytest.mark.asyncio
async def test_i4_ignores_pending_non_photo_and_from_cache_delete_updates(
    fake_backend, test_settings, webhook_recorder
):
    """I4: Do not emit scheduled_message_published for pending/text messages or scheduled_message_deleted for from_cache."""
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5")
        await manager.submit_phone(acc_id, "+628111")
        await manager.submit_code(acc_id, "11111")
        await manager.submit_password(acc_id, "pw")
        cid = manager.get_session(acc_id).client_id
        webhook_recorder.events.clear()

        # 1. Pending photo message -> must NOT emit scheduled_message_published
        fake_backend.push_update(
            cid,
            {
                "@type": "updateNewMessage",
                "message": {
                    "id": 111,
                    "chat_id": -1001987654321,
                    "sender_id": {"@type": "messageSenderUser", "user_id": 900001},
                    "sending_state": {"@type": "messageSendingStatePending"},
                    "scheduling_state": None,
                    "content": {"@type": "messagePhoto"},
                },
            },
        )
        # 2. Sent text message -> must NOT emit scheduled_message_published
        fake_backend.push_update(
            cid,
            {
                "@type": "updateNewMessage",
                "message": {
                    "id": 112,
                    "chat_id": -1001987654321,
                    "sender_id": {"@type": "messageSenderUser", "user_id": 900001},
                    "sending_state": None,
                    "scheduling_state": None,
                    "content": {"@type": "messageText"},
                },
            },
        )
        # 3. Cache eviction delete -> must NOT emit scheduled_message_deleted
        fake_backend.push_update(
            cid,
            {
                "@type": "updateDeleteMessages",
                "chat_id": -1001987654321,
                "message_ids": [113],
                "is_permanent": True,
                "from_cache": True,
            },
        )
        await asyncio.sleep(0.15)
        assert webhook_recorder.events == []
    finally:
        manager.stop()


def test_i5_timeout_returns_504_and_i6_chats_loads_and_filters_before_get_supergroup(
    api_client, fake_backend, ready_account_id
):
    """I5 & I6: TimeoutError -> 504; /chats calls loadChats and skips getSupergroup for non-matching titles."""
    headers = {"X-Internal-Token": "test-internal-token"}

    # Query doesn't match 'LPM Rajahemat Forum', so getSupergroup should NOT be called
    fake_backend.queries.clear()
    res = api_client.get(
        f"/accounts/{ready_account_id}/chats?query=NOMATCHXYZ", headers=headers
    )
    assert res.status_code == 200
    assert res.json()["chats"] == []
    assert any(q.get("@type") == "loadChats" for _, q in fake_backend.queries)
    assert not any(q.get("@type") == "getSupergroup" for _, q in fake_backend.queries)

    # Simulate timeout on getChats -> HTTP 504
    fake_backend.drop_next_query_type = "getChats"
    api_client.app.state.settings.request_timeout_seconds = 0.08
    res_timeout = api_client.get(f"/accounts/{ready_account_id}/chats", headers=headers)
    assert res_timeout.status_code == 504
