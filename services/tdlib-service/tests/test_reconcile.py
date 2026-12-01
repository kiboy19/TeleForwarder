def test_reconcile_still_scheduled(api_client, fake_backend, ready_account_id):
    headers = {"X-Internal-Token": "test-internal-token"}
    fake_backend.seed_scheduled_message(-1001987654321, 99001)

    res = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": -1001987654321,
            "scheduled_message_id": 99001,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 50,
        },
    )
    assert res.status_code == 200
    assert res.json() == {"evidence": "still_scheduled", "sent_message_id": None}


def test_reconcile_confirmed_sent_requires_sender_topic_window_and_caption(
    api_client, fake_backend, ready_account_id
):
    headers = {"X-Internal-Token": "test-internal-token"}
    chat_id = -1001987654321
    topic_id = 4294967296

    # Non-matching distractors: wrong sender, wrong topic, outside time window
    fake_backend.seed_history_messages(
        chat_id,
        [
            {
                "id": 7001,
                "sender_user_id": 111111,  # wrong sender
                "date": 1_800_000_010,
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
            {
                "id": 7002,
                "sender_user_id": 900001,
                "date": 1_800_000_010,
                "topic_id": 99999,  # wrong topic
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
            {
                "id": 7003,
                "sender_user_id": 900001,
                "date": 1_800_000_500,  # > +300s outside window
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            },
        ],
    )

    inconclusive = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "topic_id": topic_id,
            "scheduled_message_id": 99002,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 100,
        },
    )
    assert inconclusive.status_code == 200
    assert inconclusive.json() == {"evidence": "inconclusive", "sent_message_id": None}
    assert any(
        q.get("@type") == "getChatHistory" and q.get("limit") == 100
        for _, q in fake_backend.queries
    )

    # Now add the genuine published message
    fake_backend.seed_history_messages(
        chat_id,
        [
            {
                "id": 7004,
                "sender_user_id": 900001,
                "date": 1_800_000_025,
                "topic_id": topic_id,
                "caption": "PROMO RAJAHEMAT DISKON 50%",
            }
        ],
    )
    confirmed = api_client.post(
        f"/accounts/{ready_account_id}/reconcile",
        headers=headers,
        json={
            "chat_id": chat_id,
            "topic_id": topic_id,
            "scheduled_message_id": 99002,
            "expected_after_utc": 1_800_000_000,
            "source_caption_prefix": "PROMO RAJAHEMAT",
            "sender_user_id": 900001,
            "history_limit": 50,
        },
    )
    assert confirmed.status_code == 200
    assert confirmed.json() == {"evidence": "confirmed_sent", "sent_message_id": 7004}
