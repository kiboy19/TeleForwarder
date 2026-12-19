import pytest

from app.errors import map_tdlib_error


def test_map_flood_wait_extracts_retry_seconds():
    err = map_tdlib_error(420, "Too Many Requests: retry after 47")
    assert err.error_code == "FLOOD_WAIT"
    assert err.retry_after_seconds == 47

    err2 = map_tdlib_error(420, "FLOOD_WAIT_120")
    assert err2.error_code == "FLOOD_WAIT"
    assert err2.retry_after_seconds == 120


@pytest.mark.parametrize(
    ("code", "message", "expected"),
    [
        (400, "PEER_FLOOD", "PEER_FLOOD"),
        (400, "USER_RESTRICTED", "USER_RESTRICTED"),
        (401, "SESSION_REVOKED", "SESSION_REVOKED"),
        (401, "AUTH_KEY_UNREGISTERED", "AUTH_KEY_UNREGISTERED"),
        (403, "CHAT_WRITE_FORBIDDEN", "CHAT_WRITE_FORBIDDEN"),
        (400, "USER_BANNED_IN_CHANNEL", "USER_BANNED_IN_CHANNEL"),
        (400, "CHANNEL_PRIVATE", "CHANNEL_PRIVATE"),
        (400, "TOPIC_CLOSED", "TOPIC_CLOSED"),
        (400, "CHAT_FORWARDS_RESTRICTED", "PROTECTED_CONTENT"),
        (400, "MESSAGE_ID_INVALID", "MESSAGE_NOT_FOUND"),
        (400, "SCHEDULE_TOO_MUCH", "SCHEDULE_TOO_MUCH"),
        (400, "SCHEDULE_DATE_INVALID", "SCHEDULE_DATE_INVALID"),
        (400, "Chat not found", "CHAT_NOT_FOUND"),
        (500, "Something unexpected", "TDLIB_ERROR"),
    ],
)
def test_map_known_and_unknown_tdlib_errors(code: int, message: str, expected: str):
    mapped = map_tdlib_error(code, message)
    assert mapped.error_code == expected
    assert mapped.retry_after_seconds is None
