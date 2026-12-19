from uuid import uuid4

import pytest

from app.client_manager import ClientManager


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

    fake_backend.fail_next_forward(400, "CHAT_FORWARDS_RESTRICTED")
    res2 = api_client.post(
        f"/accounts/{ready_account_id}/forward",
        headers=headers,
        json={
            "from_chat_id": 777000123456,
            "message_id": 900719925474099,
            "to_chat_id": -1001987654321,
        },
    )
    assert res2.status_code == 200
    assert res2.json()["accepted"] is False
    assert res2.json()["error_code"] == "PROTECTED_CONTENT"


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
    assert ok.json() == {
        "cancelled": True,
        "already_missing": False,
        "error_code": None,
        "error_detail": None,
    }

    missing = api_client.post(
        f"/accounts/{ready_account_id}/scheduled/cancel",
        headers=headers,
        json={"chat_id": -1001987654321, "scheduled_message_id": 88001},
    )
    assert missing.status_code == 200
    assert missing.json()["cancelled"] is False
    assert missing.json()["already_missing"] is True


def test_cancel_scheduled_auto_loads_unloaded_chat_and_surfaces_chat_not_found_detail(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    quiet_chat_id = -1002500274140
    fake_backend.seed_scheduled_message(quiet_chat_id, 99001)
    # Simulate quiet chat not loaded in TDLib memory yet (returns "Chat not found" until loadChats runs)
    fake_backend.unloaded_chat_ids.add(quiet_chat_id)

    ok = api_client.post(
        f"/accounts/{ready_account_id}/scheduled/cancel",
        headers=headers,
        json={"chat_id": quiet_chat_id, "scheduled_message_id": 99001},
    )
    assert ok.status_code == 200
    assert ok.json()["cancelled"] is True
    assert any(q.get("@type") == "loadChats" for _, q in fake_backend.queries)

    # Simulate permanently missing/inaccessible chat -> returns CHAT_NOT_FOUND + error_detail
    gone_chat_id = -1009999999999
    fake_backend.missing_chat_ids.add(gone_chat_id)
    gone = api_client.post(
        f"/accounts/{ready_account_id}/scheduled/cancel",
        headers=headers,
        json={"chat_id": gone_chat_id, "scheduled_message_id": 99002},
    )
    assert gone.status_code == 200
    assert gone.json()["cancelled"] is False
    assert gone.json()["error_code"] == "CHAT_NOT_FOUND"
    assert gone.json()["error_detail"] == "Chat not found"


@pytest.mark.asyncio
async def test_webhook_failure_never_crashes_update_loop(
    fake_backend, test_settings, failing_webhook_dispatcher
):
    manager = ClientManager(fake_backend, test_settings, failing_webhook_dispatcher)
    manager.start()
    try:
        acc_id = uuid4()
        await manager.connect_account(acc_id, "a2V5")
        client_id = manager.get_session(acc_id).client_id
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
        res = await manager.send_request(acc_id, {"@type": "getMe"})
        assert res["@type"] == "user"
    finally:
        manager.stop()
