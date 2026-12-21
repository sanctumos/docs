"""Exceptions raised by the Sanctum Docs SDK.

The Docs API answers errors with::

    {"success": false, "error": "<message>",
     "error_object": {"code": "document.not_found", "message": "...", "details": {...}}}

409 version conflicts additionally carry ``expected_version`` / ``current_version`` and the live ``document`` at the
top level of the body (other 409s, e.g. ``lease.held``, carry their context such as ``lease`` the same way).
"""

from __future__ import annotations

from typing import Any, Dict, Optional


class DocsApiError(Exception):
    """Base class for every SDK error (also raised for transport failures and statuses without a dedicated type)."""

    def __init__(
        self,
        message: str = "",
        status_code: Optional[int] = None,
        code: Optional[str] = None,
        details: Optional[Dict[str, Any]] = None,
        response: Optional[Dict[str, Any]] = None,
    ) -> None:
        super().__init__(message)
        self.message = message
        self.status_code = status_code
        self.code = code
        self.details: Dict[str, Any] = details if isinstance(details, dict) else {}
        #: Full decoded JSON error body (``{}`` when the body was not JSON).
        self.response: Dict[str, Any] = response if isinstance(response, dict) else {}

    def __str__(self) -> str:
        return self.message or super().__str__()


class DocsAuthError(DocsApiError):
    """401: missing, invalid or revoked API key / session."""


class DocsPolicyDeniedError(DocsAuthError):
    """403: forbidden (agent policy ``policy.*`` codes, or admin/human-only endpoints)."""


class DocsNotFoundError(DocsApiError):
    """404."""


class DocsVersionConflictError(DocsApiError):
    """409 ``document.version_conflict`` (or ``proposal.stale``): the optimistic lock failed.

    ``live_document`` is the current server copy when the server sent it.
    """

    def __init__(self, *args: Any, live_document: Optional[Dict[str, Any]] = None, **kwargs: Any) -> None:
        super().__init__(*args, **kwargs)
        self.live_document: Optional[Dict[str, Any]] = live_document

    @property
    def current_version(self) -> Optional[int]:
        version = self.response.get("current_version", self.details.get("current_version"))
        if version is None:
            version = (self.live_document or {}).get("version")
        return int(version) if version is not None else None

    @property
    def expected_version(self) -> Optional[int]:
        value = self.response.get("expected_version")
        return int(value) if value is not None else None


class DocsRateLimitError(DocsApiError):
    """429: ``retry_after`` is the number of seconds to wait (from ``Retry-After``), when known."""

    def __init__(self, *args: Any, retry_after: Optional[int] = None, **kwargs: Any) -> None:
        super().__init__(*args, **kwargs)
        self.retry_after: Optional[int] = retry_after
