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


def test_list_chats_includes_public_chat_link_and_resolve_links_returns_public_or_invite(
    api_client, ready_account_id, fake_backend
):
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.supergroup_usernames[1987654321] = "lpm_rajahemat_forum"

    chats = api_client.get(f"/accounts/{ready_account_id}/chats?query=LPM", headers=headers)
    assert chats.status_code == 200
    found = next(c for c in chats.json()["chats"] if c["chat_id"] == -1001987654321)
    assert found["chat_link"] == "https://t.me/lpm_rajahemat_forum"

    # Resolve links batch: public supergroup + private invite supergroup + private no-permission group
    fake_backend.supergroup_invite_links[3333333333] = "https://t.me/+PrivateInvite999"
    fake_backend.extra_chats[-1003333333333] = {
        "@type": "chat",
        "id": -1003333333333,
        "title": "LPM Privat Admin",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 3333333333, "is_channel": False},
    }
    fake_backend.extra_chats[-1004444444444] = {
        "@type": "chat",
        "id": -1004444444444,
        "title": "LPM Privat Member",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 4444444444, "is_channel": False},
    }

    res = api_client.post(
        f"/accounts/{ready_account_id}/chats/resolve-links",
        headers=headers,
        json={"chat_ids": [-1001987654321, -1003333333333, -1004444444444]},
    )
    assert res.status_code == 200
    links = res.json()["links"]
    assert links["-1001987654321"] == "https://t.me/lpm_rajahemat_forum"
    assert links["-1003333333333"] == "https://t.me/+PrivateInvite999"
    assert links["-1004444444444"] is None


def test_check_permissions_evaluates_group_default_admin_and_restricted_statuses(
    api_client, ready_account_id, fake_backend
):
    headers = {"X-Internal-Token": "test-internal-token"}

    # 1. Group disallows photos by default, normal member -> False
    fake_backend.extra_chats[-1005111111111] = {
        "@type": "chat",
        "id": -1005111111111,
        "title": "LPM Text Only",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 5111111111, "is_channel": False},
        "permissions": {"can_send_photos": False, "can_send_basic_messages": True},
    }
    fake_backend.supergroup_statuses[5111111111] = {"@type": "chatMemberStatusMember"}

    # 2. Group disallows photos by default, but account is admin -> True
    fake_backend.extra_chats[-1005222222222] = {
        "@type": "chat",
        "id": -1005222222222,
        "title": "LPM Admin Override",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 5222222222, "is_channel": False},
        "permissions": {"can_send_photos": False, "can_send_basic_messages": True},
    }
    fake_backend.supergroup_statuses[5222222222] = {"@type": "chatMemberStatusAdministrator"}

    # 3. Group allows photos by default, but account is individually restricted -> False
    fake_backend.extra_chats[-1005333333333] = {
        "@type": "chat",
        "id": -1005333333333,
        "title": "LPM User Restricted",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 5333333333, "is_channel": False},
        "permissions": {"can_send_photos": True, "can_send_basic_messages": True},
    }
    fake_backend.supergroup_statuses[5333333333] = {
        "@type": "chatMemberStatusRestricted",
        "is_member": True,
        "permissions": {"can_send_photos": False, "can_send_basic_messages": True},
    }

    # 4. Basic group allowing photos -> True
    fake_backend.extra_chats[-998877] = {
        "@type": "chat",
        "id": -998877,
        "title": "Basic Group Photo OK",
        "type": {"@type": "chatTypeBasicGroup", "basic_group_id": 998877},
        "permissions": {"can_send_photos": True, "can_send_basic_messages": True},
    }
    fake_backend.basic_group_statuses[998877] = {"@type": "chatMemberStatusMember"}

    # 5. Account was banned/left -> False
    fake_backend.extra_chats[-1005444444444] = {
        "@type": "chat",
        "id": -1005444444444,
        "title": "LPM Left",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 5444444444, "is_channel": False},
        "permissions": {"can_send_photos": True},
    }
    fake_backend.supergroup_statuses[5444444444] = {"@type": "chatMemberStatusLeft"}

    res = api_client.post(
        f"/accounts/{ready_account_id}/chats/check-permissions",
        headers=headers,
        json={
            "chat_ids": [
                -1001987654321,
                -1005111111111,
                -1005222222222,
                -1005333333333,
                -998877,
                -1005444444444,
            ]
        },
    )
    assert res.status_code == 200
    perms = res.json()["permissions"]
    assert perms["-1001987654321"] is True
    assert perms["-1005111111111"] is False
    assert perms["-1005222222222"] is True
    assert perms["-1005333333333"] is False
    assert perms["-998877"] is True
    assert perms["-1005444444444"] is False


def test_leave_chats_handles_group_owner_non_group_already_left_and_errors(
    api_client, ready_account_id, fake_backend
):
    headers = {"X-Internal-Token": "test-internal-token"}

    # 1. Normal supergroup member -> left
    fake_backend.extra_chats[-1006111111111] = {
        "@type": "chat",
        "id": -1006111111111,
        "title": "LPM No Foto",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 6111111111, "is_channel": False},
    }
    fake_backend.supergroup_statuses[6111111111] = {"@type": "chatMemberStatusMember"}

    # 2. Group owned by account -> skipped_owner (protected!)
    fake_backend.extra_chats[-1006222222222] = {
        "@type": "chat",
        "id": -1006222222222,
        "title": "Official Rajahemat",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 6222222222, "is_channel": False},
    }
    fake_backend.supergroup_statuses[6222222222] = {"@type": "chatMemberStatusCreator"}

    # 3. Already left -> already_left
    fake_backend.extra_chats[-1006333333333] = {
        "@type": "chat",
        "id": -1006333333333,
        "title": "LPM Sudah Keluar",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 6333333333, "is_channel": False},
    }
    fake_backend.supergroup_statuses[6333333333] = {"@type": "chatMemberStatusLeft"}

    # 4. Private chat -> skipped_not_group
    # 777000123456 is Store Bot (chatTypePrivate)

    # 5. Missing chat -> already_left
    fake_backend.missing_chat_ids.add(-1006444444444)

    # 6. TDLib error on leave -> failed
    fake_backend.extra_chats[-1006555555555] = {
        "@type": "chat",
        "id": -1006555555555,
        "title": "LPM Flood",
        "type": {"@type": "chatTypeSupergroup", "supergroup_id": 6555555555, "is_channel": False},
    }
    fake_backend.supergroup_statuses[6555555555] = {"@type": "chatMemberStatusMember"}
    fake_backend.leave_chat_errors[-1006555555555] = (420, "FLOOD_WAIT_30")

    res = api_client.post(
        f"/accounts/{ready_account_id}/chats/leave",
        headers=headers,
        json={
            "chat_ids": [
                -1006111111111,
                -1006222222222,
                -1006333333333,
                777000123456,
                -1006444444444,
                -1006555555555,
            ]
        },
    )
    assert res.status_code == 200
    by_id = {r["chat_id"]: r for r in res.json()["results"]}
    assert by_id[-1006111111111]["outcome"] == "left"
    assert by_id[-1006222222222]["outcome"] == "skipped_owner"
    assert by_id[-1006333333333]["outcome"] == "already_left"
    assert by_id[777000123456]["outcome"] == "skipped_not_group"
    assert by_id[-1006444444444]["outcome"] == "already_left"
    assert by_id[-1006555555555]["outcome"] == "failed"
    assert by_id[-1006555555555]["error_code"] == "FLOOD_WAIT"
    assert fake_backend.left_chat_ids == [-1006111111111]
