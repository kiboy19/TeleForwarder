#!/usr/bin/env python3
"""Interactive Stage-1 Acceptance Gate verification runner against a live tdlib-service.

Usage:
    TDLIB_BASE_URL=http://127.0.0.1:8000 \
    TDLIB_INTERNAL_TOKEN=<token> \
    python services/tdlib-service/scripts/verify_stage1_live.py

Tests:
1. Account login (phone -> OTP -> optional 2FA password) with encrypted per-account session.
2. Resolve Rajahemat store bot chat and list latest photo+caption broadcast messages.
3. Immediate native forward to a test group (and optional forum topic).
4. Scheduled native forward (+5 minutes UTC) + reconcile check + cancellation test.
"""

from __future__ import annotations

import base64
import getpass
import os
import secrets
import sys
import time
from uuid import uuid4

import httpx


def _prompt(label: str, default: str = "") -> str:
    suffix = f" [{default}]" if default else ""
    val = input(f"{label}{suffix}: ").strip()
    return val or default


def main() -> int:
    base_url = os.environ.get("TDLIB_BASE_URL", "http://127.0.0.1:8000").rstrip("/")
    token = os.environ.get("TDLIB_INTERNAL_TOKEN", "")
    if not token:
        print("ERROR: Set TDLIB_INTERNAL_TOKEN before running.", file=sys.stderr)
        return 1

    headers = {"X-Internal-Token": token}
    account_id = _prompt("Account UUID (blank = generate new)", str(uuid4()))
    key_b64 = _prompt(
        "Base64 32-byte encryption key (blank = generate new)",
        base64.b64encode(secrets.token_bytes(32)).decode("ascii"),
    )

    with httpx.Client(base_url=base_url, headers=headers, timeout=30.0) as client:
        print("\n[1/5] Checking /health ...")
        print(client.get("/health").json())

        print("\n[2/5] Connecting TDLib client ...")
        state = client.post(
            f"/accounts/{account_id}/connect", json={"encryption_key_b64": key_b64}
        ).json()
        print("Initial auth_status:", state)

        if state["auth_status"] == "awaiting_phone":
            phone = _prompt("Telegram phone number (+62...)")
            state = client.post(
                f"/accounts/{account_id}/auth/phone", json={"phone_number": phone}
            ).json()
            print("After phone:", state)

        if state["auth_status"] == "awaiting_code":
            code = _prompt("Telegram OTP code")
            state = client.post(
                f"/accounts/{account_id}/auth/code", json={"code": code}
            ).json()
            print("After code:", state)

        if state["auth_status"] == "awaiting_password":
            pw = getpass.getpass("Telegram 2FA password: ")
            state = client.post(
                f"/accounts/{account_id}/auth/password", json={"password": pw}
            ).json()
            print("After 2FA:", state)

        if state["auth_status"] != "ready":
            print("STOP: Account did not reach ready state:", state, file=sys.stderr)
            return 1

        sender_user_id = state["telegram_user_id"]
        bot_username = _prompt("\n[3/5] Store bot username", "@rajahemat_bot")
        bot = client.post(
            f"/accounts/{account_id}/store-bot/resolve",
            json={"bot_username": bot_username},
        ).json()
        print("Resolved store bot:", bot)

        msgs = client.get(
            f"/accounts/{account_id}/chats/{bot['chat_id']}/messages?limit=10"
        ).json()["messages"]
        if not msgs:
            print("STOP: No photo messages found in store bot chat.", file=sys.stderr)
            return 1

        for idx, m in enumerate(msgs):
            preview = m["caption"].replace("\n", " ")[:60]
            print(f"  [{idx}] id={m['message_id']} forwardable={m['can_be_forwarded']} caption={preview!r}")

        choice = int(_prompt("Pick message index", "0"))
        chosen = msgs[choice]

        chats = client.get(f"/accounts/{account_id}/chats?limit=50").json()["chats"]
        print("\n[4/5] Available groups:")
        for idx, c in enumerate(chats[:25]):
            print(f"  [{idx}] chat_id={c['chat_id']} forum={c['is_forum']} title={c['title']!r}")

        target_chat = chats[int(_prompt("Pick test group index", "0"))]
        topic_id = None
        if target_chat["is_forum"]:
            topics = client.get(
                f"/accounts/{account_id}/chats/{target_chat['chat_id']}/topics"
            ).json()["topics"]
            for idx, t in enumerate(topics):
                print(f"    topic [{idx}] id={t['topic_id']} closed={t['is_closed']} title={t['title']!r}")
            t_idx = _prompt("Pick topic index (blank = none)", "")
            if t_idx != "":
                topic_id = topics[int(t_idx)]["topic_id"]

        print("\nTesting IMMEDIATE native forward ...")
        fwd_now = client.post(
            f"/accounts/{account_id}/forward",
            json={
                "from_chat_id": bot["chat_id"],
                "message_id": chosen["message_id"],
                "to_chat_id": target_chat["chat_id"],
                "topic_id": topic_id,
            },
        ).json()
        print("Immediate forward response:", fwd_now)

        print("\n[5/5] Testing SCHEDULED native forward (+5 min UTC) + cancel ...")
        sched_ts = int(time.time()) + 300
        fwd_sched = client.post(
            f"/accounts/{account_id}/forward",
            json={
                "from_chat_id": bot["chat_id"],
                "message_id": chosen["message_id"],
                "to_chat_id": target_chat["chat_id"],
                "topic_id": topic_id,
                "schedule_date_utc": sched_ts,
            },
        ).json()
        print("Scheduled forward response:", fwd_sched)

        sched_id = fwd_sched.get("scheduled_message_id")
        if not sched_id and fwd_sched.get("accepted"):
            # Wait briefly for TDLib to assign the server-confirmed scheduled_message_id
            for _ in range(5):
                time.sleep(1.5)
                sched_list = client.get(
                    f"/accounts/{account_id}/chats/{target_chat['chat_id']}/scheduled"
                ).json()["messages"]
                matched = [
                    m for m in sched_list if abs(m["date_utc"] - sched_ts) <= 5
                ]
                if matched:
                    sched_id = matched[-1]["message_id"]
                    break
            print("Resolved server scheduled_message_id:", sched_id)

        if sched_id:
            time.sleep(2)
            rec = client.post(
                f"/accounts/{account_id}/reconcile",
                json={
                    "chat_id": target_chat["chat_id"],
                    "topic_id": topic_id,
                    "scheduled_message_id": sched_id,
                    "expected_after_utc": sched_ts,
                    "source_caption_prefix": chosen["caption"][:40],
                    "sender_user_id": sender_user_id,
                    "history_limit": 50,
                },
            ).json()
            print("Reconcile while scheduled:", rec)

            if _prompt("Cancel the test scheduled message now? (y/n)", "y").lower() == "y":
                cancelled = client.post(
                    f"/accounts/{account_id}/scheduled/cancel",
                    json={
                        "chat_id": target_chat["chat_id"],
                        "scheduled_message_id": sched_id,
                    },
                ).json()
                print("Cancel response:", cancelled)

    print("\nStage-1 live verification script finished.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
