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
