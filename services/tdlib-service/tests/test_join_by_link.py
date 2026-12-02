from uuid import uuid4

from fastapi.testclient import TestClient

from app.main import create_app


def _connect_ready(client: TestClient, headers: dict[str, str]) -> str:
    acc = str(uuid4())
    assert client.post(f"/accounts/{acc}/connect", json={"encryption_key_b64": "a2V5"}, headers=headers).status_code == 200
    assert client.post(f"/accounts/{acc}/auth/phone", json={"phone_number": "+628111"}, headers=headers).status_code == 200
    assert client.post(f"/accounts/{acc}/auth/code", json={"code": "12345"}, headers=headers).status_code == 200
    assert client.post(f"/accounts/{acc}/auth/password", json={"password": "pw"}, headers=headers).status_code == 200
    return acc


def test_join_invite_link_joined_already_member_request_sent_and_expired(
    fake_backend, test_settings, webhook_recorder
):
    app = create_app(settings=test_settings, backend=fake_backend, webhook=webhook_recorder.dispatcher)
    headers = {"X-Internal-Token": test_settings.internal_token}

    with TestClient(app) as client:
        acc = _connect_ready(client, headers)

        # 1. Fresh invite link -> joined
        fake_backend.invite_links["https://t.me/+FreshLpm123"] = {
            "chat_id": 0,
            "title": "LPM Fresh Invite",
            "joined_chat_id": -1005550001,
            "is_forum": True,
        }
        r1 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+FreshLpm123", "link_kind": "invite_link"},
            headers=headers,
        )
        assert r1.status_code == 200
        d1 = r1.json()
        assert d1["outcome"] == "joined"
        assert d1["chat_id"] == -1005550001
        assert d1["chat_title"] == "LPM Fresh Invite"
        assert d1["is_forum"] is True

        # 2. Already member (checkChatInviteLink returns chat_id != 0 -> skips joinChatByInviteLink)
        fake_backend.invite_links["https://t.me/+AlreadyMember99"] = {
            "chat_id": -1005550002,
            "title": "LPM Sudah Masuk",
        }
        before_join_calls = sum(1 for _, q in fake_backend.queries if q.get("@type") == "joinChatByInviteLink")
        r2 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+AlreadyMember99", "link_kind": "invite_link"},
            headers=headers,
        )
        after_join_calls = sum(1 for _, q in fake_backend.queries if q.get("@type") == "joinChatByInviteLink")
        assert r2.status_code == 200
        assert r2.json()["outcome"] == "already_member"
        assert r2.json()["chat_id"] == -1005550002
        assert after_join_calls == before_join_calls

        # 3. Invite requires admin approval -> INVITE_REQUEST_SENT -> join_request_sent
        fake_backend.invite_links["https://t.me/+NeedsApproval"] = {
            "chat_id": 0,
            "title": "LPM Privat Approval",
            "join_error": (400, "INVITE_REQUEST_SENT"),
        }
        r3 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+NeedsApproval", "link_kind": "invite_link"},
            headers=headers,
        )
        assert r3.status_code == 200
        assert r3.json()["outcome"] == "join_request_sent"
        assert r3.json()["chat_title"] == "LPM Privat Approval"

        # 4. Expired invite link -> failed with INVITE_HASH_EXPIRED
        fake_backend.invite_links["https://t.me/+ExpiredHash"] = {
            "check_error": (400, "INVITE_HASH_EXPIRED"),
        }
        r4 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+ExpiredHash", "link_kind": "invite_link"},
            headers=headers,
        )
        assert r4.status_code == 200
        assert r4.json()["outcome"] == "failed"
        assert r4.json()["error_code"] == "INVITE_HASH_EXPIRED"


def test_join_public_username_handles_joined_already_member_not_a_group_and_flood_wait(
    fake_backend, test_settings, webhook_recorder
):
    app = create_app(settings=test_settings, backend=fake_backend, webhook=webhook_recorder.dispatcher)
    headers = {"X-Internal-Token": test_settings.internal_token}

    with TestClient(app) as client:
        acc = _connect_ready(client, headers)

        # 1. Public supergroup not yet joined -> joined
        fake_backend.public_chats["lpm_publik_baru"] = {
            "chat_id": -1006660001,
            "supergroup_id": 6660001,
            "title": "LPM Publik Baru",
            "is_forum": False,
            "member_status": "chatMemberStatusLeft",
        }
        r1 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_publik_baru", "link_kind": "public_username"},
            headers=headers,
        )
        assert r1.status_code == 200
        assert r1.json()["outcome"] == "joined"
        assert r1.json()["chat_id"] == -1006660001
        assert r1.json()["chat_title"] == "LPM Publik Baru"

        # 2. Public supergroup already joined -> already_member
        fake_backend.public_chats["lpm_sudah_join"] = {
            "chat_id": -1006660002,
            "supergroup_id": 6660002,
            "title": "LPM Sudah Join",
            "is_forum": False,
            "member_status": "chatMemberStatusMember",
        }
        r2 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_sudah_join", "link_kind": "public_username"},
            headers=headers,
        )
        assert r2.status_code == 200
        assert r2.json()["outcome"] == "already_member"
        assert r2.json()["chat_id"] == -1006660002

        # 3. Private user / bot username -> NOT_A_GROUP
        r3 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/rajahemat_bot", "link_kind": "public_username"},
            headers=headers,
        )
        assert r3.status_code == 200
        assert r3.json()["outcome"] == "failed"
        assert r3.json()["error_code"] == "NOT_A_GROUP"

        # 4. FLOOD_WAIT on joinChat -> failed with retry_after_seconds
        fake_backend.public_chats["lpm_flood"] = {
            "chat_id": -1006660003,
            "supergroup_id": 6660003,
            "title": "LPM Flood",
            "is_forum": False,
            "member_status": "chatMemberStatusLeft",
            "join_error": (429, "Too Many Requests: retry after 120"),
        }
        r4 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_flood", "link_kind": "public_username"},
            headers=headers,
        )
        assert r4.status_code == 200
        assert r4.json()["outcome"] == "failed"
        assert r4.json()["error_code"] == "FLOOD_WAIT"
        assert r4.json()["retry_after_seconds"] == 120

        # 5. CHANNELS_TOO_MUCH mapped properly
        fake_backend.public_chats["lpm_full"] = {
            "chat_id": -1006660004,
            "supergroup_id": 6660004,
            "title": "LPM Quota Full",
            "is_forum": False,
            "member_status": "chatMemberStatusLeft",
            "join_error": (400, "CHANNELS_TOO_MUCH"),
        }
        r5 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_full", "link_kind": "public_username"},
            headers=headers,
        )
        assert r5.status_code == 200
        assert r5.json()["outcome"] == "failed"
        assert r5.json()["error_code"] == "CHANNELS_TOO_MUCH"

        # 6. Missing internal token -> 401
        r6 = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_publik_baru", "link_kind": "public_username"},
        )
        assert r6.status_code == 401


def test_review_fixes_invite_accessible_for_restricted_member_and_channel_rejection(
    fake_backend, test_settings, webhook_recorder
):
    app = create_app(settings=test_settings, backend=fake_backend, webhook=webhook_recorder.dispatcher)
    headers = {"X-Internal-Token": test_settings.internal_token}

    with TestClient(app) as client:
        acc = _connect_ready(client, headers)

        # C1a: Invite link with chat_id != 0 BUT accessible_for > 0 (preview access, not member yet) MUST still join!
        fake_backend.invite_links["https://t.me/+PreviewOnly123"] = {
            "chat_id": -1007770001,
            "accessible_for": 300,
            "title": "LPM Preview Access",
            "joined_chat_id": -1007770001,
            "is_forum": False,
        }
        r_preview = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+PreviewOnly123", "link_kind": "invite_link"},
            headers=headers,
        )
        assert r_preview.status_code == 200
        assert r_preview.json()["outcome"] == "joined"

        # C1b: Already-member forum via invite link resolves is_forum=True via getChat+getSupergroup (not chatInviteLinkInfo.is_forum)
        fake_backend.invite_links["https://t.me/+AlreadyForum123"] = {
            "chat_id": -1001987654321,  # existing forum supergroup in FakeTdBackend
            "accessible_for": 0,
            "title": "LPM Rajahemat Forum",
            "member_status": "chatMemberStatusMember",
            "omit_is_forum_on_invite_info": True,
        }
        r_forum = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/+AlreadyForum123", "link_kind": "invite_link"},
            headers=headers,
        )
        assert r_forum.status_code == 200
        assert r_forum.json()["outcome"] == "already_member"
        assert r_forum.json()["is_forum"] is True

        # I2a: chatMemberStatusRestricted with is_member=True is treated as already_member
        fake_backend.public_chats["lpm_restricted_member"] = {
            "chat_id": -1007770002,
            "supergroup_id": 7770002,
            "title": "LPM Restricted",
            "is_forum": False,
            "member_status": "chatMemberStatusRestricted",
            "is_member": True,
        }
        r_rest = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/lpm_restricted_member", "link_kind": "public_username"},
            headers=headers,
        )
        assert r_rest.status_code == 200
        assert r_rest.json()["outcome"] == "already_member"

        # I2b: Broadcast channel rejected with NOT_A_GROUP
        fake_backend.public_chats["channel_berita_only"] = {
            "chat_id": -1007770003,
            "supergroup_id": 7770003,
            "title": "Channel Berita",
            "is_forum": False,
            "is_channel": True,
            "member_status": "chatMemberStatusLeft",
        }
        r_chan = client.post(
            f"/accounts/{acc}/chats/join-link",
            json={"link": "https://t.me/channel_berita_only", "link_kind": "public_username"},
            headers=headers,
        )
        assert r_chan.status_code == 200
        assert r_chan.json()["outcome"] == "failed"
        assert r_chan.json()["error_code"] == "NOT_A_GROUP"
