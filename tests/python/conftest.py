"""Shared fixtures: a recording fake transport for unit tests."""

from __future__ import annotations

import json
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

import pytest

REPO_ROOT = Path(__file__).resolve().parents[2]
if str(REPO_ROOT) not in sys.path:
    sys.path.insert(0, str(REPO_ROOT))

from docs_sdk import DocsClient  # noqa: E402


class FakeTransport:
    """Records requests; replies with queued ``(status, headers, body)`` tuples (default: ``{"success": true}``)."""

    def __init__(self) -> None:
        self.calls: List[Dict[str, Any]] = []
        self.queue: List[Tuple[int, Dict[str, str], bytes]] = []

    def push(self, status: int = 200, body: Any = None, headers: Optional[Dict[str, str]] = None) -> None:
        raw = body if isinstance(body, (bytes, bytearray)) else json.dumps(
            body if body is not None else {"success": True}).encode()
        self.queue.append((status, headers or {}, bytes(raw)))

    def __call__(self, method, url, headers, body, timeout):
        self.calls.append({"method": method, "url": url, "headers": headers, "body": body, "timeout": timeout})
        if self.queue:
            return self.queue.pop(0)
        return 200, {}, b'{"success": true}'

    @property
    def last(self) -> Dict[str, Any]:
        return self.calls[-1]

    def json_body(self) -> Any:
        return json.loads(self.last["body"].decode())


@pytest.fixture
def fake() -> FakeTransport:
    return FakeTransport()


@pytest.fixture
def client(fake: FakeTransport) -> DocsClient:
    return DocsClient("https://docs.test/", "dk_key", transport=fake)
