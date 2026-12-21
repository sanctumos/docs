"""Constants and small shapes for Sanctum Docs payloads (responses stay plain ``dict``s)."""

from __future__ import annotations

from dataclasses import dataclass
from typing import Any, Dict, Optional, Tuple

JSON = Dict[str, Any]

#: Agent policy levels, least -> most permissive. ``propose`` is the default for every agent.
POLICY_LEVELS: Tuple[str, ...] = ("read_only", "propose", "full_manage")
DEFAULT_POLICY_LEVEL = "propose"

PROPOSAL_TYPES: Tuple[str, ...] = ("patch", "replace")
PROPOSAL_STATUSES: Tuple[str, ...] = ("pending", "accepted", "rejected", "withdrawn")
EXPORT_FORMATS: Tuple[str, ...] = ("md", "docx")
OUTBOX_EVENTS: Tuple[str, ...] = (
    "document.created",
    "document.updated",
    "document.trashed",
    "document.restored",
    "proposal.submitted",
    "proposal.accepted",
    "proposal.rejected",
    "proposal.withdrawn",
)


def policy_rank(level: str) -> int:
    """1..3 for a valid level, 0 otherwise."""
    return POLICY_LEVELS.index(level) + 1 if level in POLICY_LEVELS else 0


@dataclass
class Download:
    """A binary response (attachment download or document export)."""

    content: bytes
    content_type: str = "application/octet-stream"
    filename: Optional[str] = None
