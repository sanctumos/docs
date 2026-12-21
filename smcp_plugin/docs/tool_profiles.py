"""Docs SMCP tool exposure profiles.

Profiles decide which tools an agent is *shown*. They are aligned 1:1 with the three ``agent_policies`` levels
(``docs/agent-policies.md``) plus a companion lane, and are a convenience/safety layer only: the Docs server still
enforces API-key identity and the agent policy on every request.

    docs_reader    <- read_only    (read, search, export; no writes)
    docs_proposer  <- propose      (default: comments + proposals, never edits canonical documents)
    docs_admin     <- full_manage / human admin
    companion_docs    proposer lane + outbox polling (a companion that proposes edits, never overwrites)
"""

from __future__ import annotations

from typing import Dict, FrozenSet

PREFIX = "docs__"


def _t(*names: str) -> FrozenSet[str]:
    return frozenset(PREFIX + n for n in names)


READER_TOOLS: FrozenSet[str] = _t(
    "search", "list-folders", "list-documents", "get-document", "get-document-by-slug",
    "list-revisions", "get-revision", "diff-revisions", "list-comments", "list-attachments",
    "download-asset", "export-document", "render-markdown", "list-proposals", "get-proposal", "health",
)

PROPOSER_EXTRA: FrozenSet[str] = _t(
    "create-proposal", "withdraw-proposal", "create-comment", "resolve-comment", "reopen-comment",
    "delete-comment",
)

COMPANION_EXTRA: FrozenSet[str] = _t("list-outbox", "ack-outbox")

ADMIN_EXTRA: FrozenSet[str] = _t(
    # canonical document mutation & lifecycle
    "create-document", "update-document", "append-document", "delete-document", "restore-document",
    "restore-revision",
    # leases
    "acquire-lease", "renew-lease", "release-lease",
    # folders
    "create-folder", "update-folder", "delete-folder",
    # proposal decisions (the server additionally requires a human account)
    "accept-proposal", "reject-proposal",
    # attachments, sharing
    "upload-attachment", "delete-attachment", "share-document", "revoke-share", "list-shares",
    # policies, users, webhooks
    "list-agent-policies", "get-agent-policy", "set-agent-policy", "list-users", "list-audit-logs",
    "list-webhooks", "create-webhook", "update-webhook", "delete-webhook",
)

_READER = READER_TOOLS
_PROPOSER = _READER | PROPOSER_EXTRA
_ADMIN = _PROPOSER | COMPANION_EXTRA | ADMIN_EXTRA

PROFILES: Dict[str, FrozenSet[str]] = {
    "docs_reader": _READER,
    "docs_proposer": _PROPOSER,
    "docs_admin": _ADMIN,
    "companion_docs": _PROPOSER | COMPANION_EXTRA,
}

#: ``agent_policies.level`` -> the profile that matches it.
POLICY_LEVEL_PROFILE: Dict[str, str] = {
    "read_only": "docs_reader",
    "propose": "docs_proposer",
    "full_manage": "docs_admin",
}

#: Ordered least -> most privileged (the companion lane sits beside, not inside, this chain).
PRIVILEGE_CHAIN = ("docs_reader", "docs_proposer", "docs_admin")

DEFAULT_PROFILE = "docs_proposer"
PROFILE_ENV_VAR = "DOCS_TOOL_PROFILE"


def normalize_profile(name: str | None) -> str:
    key = (name or DEFAULT_PROFILE).strip().lower()
    if key not in PROFILES:
        raise ValueError(f"Unknown profile {name!r}; use one of: {', '.join(PROFILES)}")
    return key


def tool_allowed(tool_name: str, profile: str | None) -> bool:
    return tool_name in PROFILES[normalize_profile(profile)]
