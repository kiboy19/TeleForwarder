from pathlib import Path
from uuid import uuid4

import pytest

from app.client_manager import ClientManager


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
        assert marker_a.exists()
        assert marker_b.exists()

        assert await manager.logout_account(acc_b) is True
        assert not (Path(test_settings.sessions_dir) / str(acc_b)).exists()
        assert marker_a.exists()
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
        await webhook_recorder.wait_for_event(
            "auth_state_changed",
            predicate=lambda e: e["payload"].get("auth_status") == "revoked",
        )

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


@pytest.mark.asyncio
async def test_connect_account_sends_initial_request_to_activate_real_tdlib_client(
    fake_backend, test_settings, webhook_recorder
):
    """Real libtdjson does not emit authorizationStateWaitTdlibParameters until the first request is sent."""
    # Override create_client_id so it only emits WaitTdlibParameters upon first send() (like real libtdjson).
    activated: set[int] = set()
    orig_send = fake_backend.send

    def lazy_create_client_id() -> int:
        cid = fake_backend._next_client_id
        fake_backend._next_client_id += 1
        return cid

    def activating_send(client_id: int, query: dict) -> None:
        if client_id not in activated:
            activated.add(client_id)
            fake_backend._incoming.put(
                {
                    "@client_id": client_id,
                    "@type": "updateAuthorizationState",
                    "authorization_state": {"@type": "authorizationStateWaitTdlibParameters"},
                }
            )
        orig_send(client_id, query)

    fake_backend.create_client_id = lazy_create_client_id
    fake_backend.send = activating_send

    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        state = await manager.connect_account(acc_id, "a2V5LXRlc3Q=")
        assert state.auth_status == "awaiting_phone"
        assert any(q.get("@type") == "getOption" for _, q in fake_backend.queries)
        assert any(q.get("@type") == "setTdlibParameters" for _, q in fake_backend.queries)
        params = fake_backend.last_query("setTdlibParameters")
        assert params["use_message_database"] is False
        assert params["use_chat_info_database"] is True
        assert params["use_file_database"] is True
    finally:
        manager.stop()


@pytest.mark.asyncio
async def test_ready_session_enables_storage_optimizer_and_disables_message_database(
    fake_backend, test_settings, webhook_recorder
):
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5LXRlc3Q=")
        await manager.submit_phone(acc_id, "+628123456789")
        await manager.submit_code(acc_id, "12345")
        state = await manager.submit_password(acc_id, "secret-pw")
        assert state.auth_status == "ready"

        params = fake_backend.last_query("setTdlibParameters")
        assert params["use_message_database"] is False

        opt = fake_backend.last_query("setOption")
        assert opt["name"] == "use_storage_optimizer"
        assert opt["value"] == {"@type": "optionValueBoolean", "value": True}

        option_names = [q["name"] for _, q in fake_backend.queries if q.get("@type") == "setOption"]
        assert "ignore_inline_thumbnails" in option_names
        assert "disable_network_statistics" in option_names
        assert "disable_animated_emoji" in option_names
    finally:
        manager.stop()


@pytest.mark.asyncio
async def test_noisy_tdlib_updates_are_filtered_before_scheduling_tasks(
    fake_backend, test_settings, webhook_recorder
):
    manager = ClientManager(fake_backend, test_settings, webhook_recorder.dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5LXRlc3Q=")
        await manager.submit_phone(acc_id, "+628123456789")
        await manager.submit_code(acc_id, "12345")
        await manager.submit_password(acc_id, "secret-pw")
        cid = manager.get_session(acc_id).client_id

        assert manager._should_dispatch_update(cid, {"@type": "updateUserStatus"}) is False
        assert manager._should_dispatch_update(cid, {"@type": "updateChatLastMessage"}) is False
        assert (
            manager._should_dispatch_update(
                cid,
                {
                    "@type": "updateNewMessage",
                    "message": {
                        "sender_id": {"@type": "messageSenderUser", "user_id": 123456},
                        "content": {"@type": "messagePhoto"},
                    },
                },
            )
            is False
        )
        assert (
            manager._should_dispatch_update(
                cid,
                {
                    "@type": "updateNewMessage",
                    "message": {
                        "sender_id": {"@type": "messageSenderUser", "user_id": 900001},
                        "sending_state": None,
                        "scheduling_state": None,
                        "content": {"@type": "messagePhoto"},
                    },
                },
            )
            is True
        )
        assert (
            manager._should_dispatch_update(
                cid,
                {"@type": "updateDeleteMessages", "is_permanent": True, "from_cache": True},
            )
            is False
        )
        assert (
            manager._should_dispatch_update(
                cid,
                {"@type": "updateDeleteMessages", "is_permanent": True, "from_cache": False},
            )
            is True
        )

        # Verify WebhookDispatcher reuses a single AsyncClient across multiple emissions
        first_client = webhook_recorder.dispatcher._get_client()
        second_client = webhook_recorder.dispatcher._get_client()
        assert first_client is second_client
        await webhook_recorder.dispatcher.aclose()
        assert webhook_recorder.dispatcher._client is None
    finally:
        manager.stop()
