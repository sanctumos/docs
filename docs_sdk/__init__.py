"""Python SDK for the Sanctum Docs API (standard library only)."""

from .client import CompanionBridgeClient, DocsClient
from .exceptions import (
    DocsApiError,
    DocsAuthError,
    DocsNotFoundError,
    DocsPolicyDeniedError,
    DocsRateLimitError,
    DocsVersionConflictError,
)
from .models import (
    DEFAULT_POLICY_LEVEL,
    EXPORT_FORMATS,
    OUTBOX_EVENTS,
    POLICY_LEVELS,
    PROPOSAL_STATUSES,
    PROPOSAL_TYPES,
    Download,
    policy_rank,
)

__version__ = "0.1.0"

__all__ = [
    "DocsClient", "CompanionBridgeClient", "Download",
    "DocsApiError", "DocsAuthError", "DocsPolicyDeniedError", "DocsNotFoundError",
    "DocsVersionConflictError", "DocsRateLimitError",
    "POLICY_LEVELS", "DEFAULT_POLICY_LEVEL", "PROPOSAL_TYPES", "PROPOSAL_STATUSES", "EXPORT_FORMATS",
    "OUTBOX_EVENTS", "policy_rank", "__version__",
]
