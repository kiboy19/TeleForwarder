from __future__ import annotations

import ctypes
from ctypes.util import find_library
import json
from typing import Any, Protocol


class TdJsonBackend(Protocol):
    def create_client_id(self) -> int: ...
    def send(self, client_id: int, query: dict[str, Any]) -> None: ...
    def receive(self, timeout: float) -> dict[str, Any] | None: ...
    def execute(self, query: dict[str, Any]) -> dict[str, Any] | None: ...


class CtypesTdJsonBackend:
    """Thin ctypes wrapper around TDLib's official libtdjson shared library."""

    def __init__(self, library_path: str | None = None) -> None:
        resolved = library_path or find_library("tdjson") or "/usr/local/lib/libtdjson.so"
        self._lib = ctypes.CDLL(resolved)

        self._td_create_client_id = self._lib.td_create_client_id
        self._td_create_client_id.restype = ctypes.c_int
        self._td_create_client_id.argtypes = []

        self._td_send = self._lib.td_send
        self._td_send.restype = None
        self._td_send.argtypes = [ctypes.c_int, ctypes.c_char_p]

        self._td_receive = self._lib.td_receive
        self._td_receive.restype = ctypes.c_char_p
        self._td_receive.argtypes = [ctypes.c_double]

        self._td_execute = self._lib.td_execute
        self._td_execute.restype = ctypes.c_char_p
        self._td_execute.argtypes = [ctypes.c_char_p]

        # Keep TDLib internal C++ logging at fatal/error level so secrets never leak to stdout.
        self.execute({"@type": "setLogVerbosityLevel", "new_verbosity_level": 1})

    def create_client_id(self) -> int:
        return int(self._td_create_client_id())

    def send(self, client_id: int, query: dict[str, Any]) -> None:
        payload = json.dumps(query, separators=(",", ":")).encode("utf-8")
        self._td_send(client_id, payload)

    def receive(self, timeout: float) -> dict[str, Any] | None:
        raw = self._td_receive(timeout)
        if not raw:
            return None
        return json.loads(raw.decode("utf-8"))

    def execute(self, query: dict[str, Any]) -> dict[str, Any] | None:
        payload = json.dumps(query, separators=(",", ":")).encode("utf-8")
        raw = self._td_execute(payload)
        if not raw:
            return None
        return json.loads(raw.decode("utf-8"))
