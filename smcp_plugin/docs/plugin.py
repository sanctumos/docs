#!/usr/bin/env python3
"""Docs SMCP plugin: MCP tools (``docs__<command>``) on top of :class:`docs_sdk.DocsClient`.

* :func:`get_tools` lists tool definitions (MCP ``name`` / ``description`` / ``inputSchema``) for a profile.
* :func:`call_tool` dispatches one tool and *always* returns a JSON-serialisable dict:
  ``{"status": "success", ...API payload}`` or ``{"status": "error", "error": "<human readable>", "error_type": ...}``.
* The active profile comes from ``profile=``, else the ``DOCS_TOOL_PROFILE`` env var, else ``docs_proposer``.

Configuration (env): ``DOCS_API_BASE_URL`` (or ``DOCS_BASE_URL``), ``DOCS_SMCP_API_KEY`` (or ``DOCS_API_KEY``),
``DOCS_TOOL_PROFILE``.

CLI::

    python -m smcp_plugin.docs.plugin --describe [--profile docs_reader]
    python -m smcp_plugin.docs.plugin call docs__search '{"q": "ledger"}'
"""

from __future__ import annotations

import argparse
import base64
import json
import os
import sys
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional, Tuple

_ROOT = Path(__file__).resolve().parents[2]
if str(_ROOT) not in sys.path:  # allow running the file directly
    sys.path.insert(0, str(_ROOT))

from docs_sdk import (  # noqa: E402
    DocsApiError,
    DocsAuthError,
    DocsClient,
    DocsNotFoundError,
    DocsPolicyDeniedError,
    DocsRateLimitError,
    DocsVersionConflictError,
)

from . import __version__ as PLUGIN_VERSION  # noqa: E402
from . import tool_profiles  # noqa: E402

DEFAULT_BASE_URL = "http://127.0.0.1:8080"
API_KEY_ENV_VARS = ("DOCS_SMCP_API_KEY", "DOCS_API_KEY")
BASE_URL_ENV_VARS = ("DOCS_API_BASE_URL", "DOCS_BASE_URL")
PREFIX = tool_profiles.PREFIX

Json = Dict[str, Any]


class ToolError(Exception):
    """Bad tool call (unknown tool, hidden by profile, bad arguments, missing configuration)."""

    def __init__(self, message: str, error_type: str = "invalid_arguments") -> None:
        super().__init__(message)
        self.error_type = error_type


# --------------------------------------------------------------------------- tool table


@dataclass(frozen=True)
class Param:
    name: str
    type: str = "string"  # string | integer | boolean | array | object
    required: bool = False
    description: str = ""
    enum: Optional[Tuple[str, ...]] = None


@dataclass(frozen=True)
class Tool:
    name: str  # without prefix
    description: str
    params: Tuple[Param, ...] = ()
    method: Optional[str] = None  # DocsClient method; default = name with '-' -> '_'
    handler: Optional[Callable[[DocsClient, Json], Json]] = field(default=None, compare=False)

    @property
    def full_name(self) -> str:
        return PREFIX + self.name

    def schema(self) -> Json:
        props: Json = {}
        for p in self.params:
            prop: Json = {"type": p.type}
            if p.type == "array":
                prop["items"] = {"type": "string"}
            if p.description:
                prop["description"] = p.description
            if p.enum:
                prop["enum"] = list(p.enum)
            props[p.name] = prop
        schema: Json = {"type": "object", "properties": props, "additionalProperties": False}
        required = [p.name for p in self.params if p.required]
        if required:
            schema["required"] = required
        return schema


def _p(name: str, type: str = "string", required: bool = False, description: str = "", enum=None) -> Param:
    return Param(name, type, required, description, tuple(enum) if enum else None)


DOC_ID = _p("document_id", "integer", True, "Document id")
LIMIT = _p("limit", "integer", description="Max rows")
OFFSET = _p("offset", "integer", description="Rows to skip")
EXPECTED = _p("expected_version", "integer", description="Version you last read (optimistic lock)")
PROPOSAL_TYPES = ("patch", "replace")
POLICY_LEVELS = ("read_only", "propose", "full_manage")


def _b64(data: bytes) -> str:
    return base64.b64encode(data).decode("ascii")


def _download(dl: Any) -> Json:
    out: Json = {"success": True, "content_type": dl.content_type, "filename": dl.filename, "size": len(dl.content)}
    if dl.content_type.startswith("text/"):
        try:
            out["content_text"] = dl.content.decode("utf-8")
            return out
        except UnicodeDecodeError:
            pass
    out["content_base64"] = _b64(dl.content)
    return out


def _update_document(c: DocsClient, a: Json) -> Json:
    a = dict(a)
    return c.update_document(a.pop("document_id"), a.pop("expected_version"), **a)


def _upload_attachment(c: DocsClient, a: Json) -> Json:
    if a.get("path"):
        return c.upload_attachment(a["document_id"], a["path"], filename=a.get("filename"))
    if a.get("content_base64"):
        if not a.get("filename"):
            raise ToolError("filename is required with content_base64")
        try:
            raw = base64.b64decode(a["content_base64"], validate=True)
        except ValueError:
            raise ToolError("content_base64 is not valid base64") from None
        return c.upload_attachment(a["document_id"], raw, filename=a["filename"])
    raise ToolError("provide path or content_base64 (+ filename)")


TOOLS: Tuple[Tool, ...] = (
    # ---- reader
    Tool("search", "Full-text (FTS5) search; returns titles, paths and short snippets, never full bodies. "
                   "Understands folder: and title: tokens in q.",
         (_p("q", required=True, description="Query"), _p("folder_id", "integer"), _p("folder"), _p("title"),
          _p("snippets_only", "boolean"), LIMIT, OFFSET)),
    Tool("list-folders", "List folders (tree level via parent_id, or by directory_path).",
         (_p("parent_id", "integer"), _p("directory_path"))),
    Tool("list-documents", "List documents (metadata; include_body=true for bodies).",
         (_p("folder_id", "integer"), _p("directory_path"), _p("include_trashed", "boolean"),
          _p("include_body", "boolean"), LIMIT, OFFSET)),
    Tool("get-document", "Read one document in full (body_md, version, lease).",
         (DOC_ID, _p("include_trashed", "boolean"))),
    Tool("get-document-by-slug", "Read one document by folder id + slug.",
         (_p("folder_id", "integer", True), _p("slug", required=True), _p("include_trashed", "boolean"))),
    Tool("list-revisions", "Revision history of a document.", (DOC_ID, _p("include_body", "boolean"), LIMIT, OFFSET)),
    Tool("get-revision", "One revision of a document, with body.", (DOC_ID, _p("version", "integer", True))),
    Tool("diff-revisions", "Unified diff between two revisions of a document.",
         (DOC_ID, _p("from_version", "integer"), _p("to_version", "integer"))),
    Tool("list-comments", "List a document's comments.",
         (DOC_ID, _p("include_resolved", "boolean"), _p("include_trashed", "boolean"), _p("html", "boolean"))),
    Tool("list-attachments", "List a document's attachments.", (DOC_ID,)),
    Tool("download-asset", "Download an attachment (text inline, binary as base64).",
         (_p("attachment_id", "integer", True),)),
    Tool("export-document", "Export a document as md (inline text) or docx (base64).",
         (DOC_ID, _p("format", enum=("md", "docx")))),
    Tool("render-markdown", "Render Markdown to sanitised HTML on the server.",
         (_p("body_md", required=True), _p("mode", enum=("admin", "public")), _p("collect_toc", "boolean"))),
    Tool("list-proposals", "List proposals.",
         (_p("document_id", "integer"), _p("status", enum=("pending", "accepted", "rejected", "withdrawn")),
          _p("include_body", "boolean"), LIMIT, OFFSET)),
    Tool("get-proposal", "One proposal.", (_p("proposal_id", "integer", True),)),
    Tool("health", "Server health (no auth)."),
    # ---- proposer
    Tool("create-proposal", "Propose an edit for a human to accept or reject (patch = unified diff, replace = full "
                            "Markdown). Never changes the canonical document.",
         (DOC_ID, _p("proposal_type", required=True, enum=PROPOSAL_TYPES),
          _p("base_version", "integer", True, "Document version the proposal is based on"),
          _p("proposed_body_md", required=True), _p("proposed_title"), _p("rationale"))),
    Tool("withdraw-proposal", "Withdraw your own pending proposal.", (_p("proposal_id", "integer", True),)),
    Tool("create-comment", "Comment on a document.", (DOC_ID, _p("body_md", required=True))),
    Tool("resolve-comment", "Resolve a comment.", (_p("comment_id", "integer", True),)),
    Tool("reopen-comment", "Reopen a resolved comment.", (_p("comment_id", "integer", True),)),
    Tool("delete-comment", "Delete a comment.", (_p("comment_id", "integer", True),)),
    # ---- companion lane / outbox
    Tool("list-outbox", "Poll the change-event outbox.",
         (_p("since_id", "integer"), _p("event_type"), _p("unacked", "boolean"), LIMIT)),
    Tool("ack-outbox", "Acknowledge an outbox event.", (_p("event_id", "integer", True),)),
    # ---- admin
    Tool("create-document", "Create a document (version 1; Unfiled when folder_id is omitted).",
         (_p("title"), _p("body_md"), _p("folder_id", "integer"), _p("slug"), _p("change_summary"))),
    Tool("update-document", "Edit a document in place (versioned; expected_version is required).",
         (DOC_ID, _p("expected_version", "integer", True, "Version you last read (optimistic lock)"),
          _p("title"), _p("body_md"), _p("slug"),
          _p("folder_id", "integer"), _p("change_summary")), handler=_update_document),
    Tool("append-document", "Append text to a document (new version; optimistic lock via expected_version).",
         (DOC_ID, _p("text", required=True), EXPECTED, _p("change_summary"))),
    Tool("delete-document", "Move a document to the trash (reversible).", (DOC_ID,)),
    Tool("restore-document", "Restore a trashed document.", (DOC_ID,)),
    Tool("restore-revision", "Restore an earlier revision (creates a new version).",
         (DOC_ID, _p("version", "integer", True), EXPECTED)),
    Tool("acquire-lease", "Take the soft edit lease on a document (force=true to take over).",
         (DOC_ID, _p("force", "boolean"))),
    Tool("renew-lease", "Extend your edit lease.", (DOC_ID,)),
    Tool("release-lease", "Release your edit lease.", (DOC_ID,)),
    Tool("create-folder", "Create a folder.", (_p("name", required=True), _p("parent_id", "integer"), _p("slug"))),
    Tool("update-folder", "Rename or move a folder.",
         (_p("folder_id", "integer", True), _p("name"), _p("slug"), _p("parent_id", "integer"))),
    Tool("delete-folder", "Delete an empty folder.", (_p("folder_id", "integer", True),)),
    Tool("accept-proposal", "Accept a proposal (human accounts only); body_md accepts with edits.",
         (_p("proposal_id", "integer", True), _p("change_summary"), _p("body_md"), _p("title"), EXPECTED)),
    Tool("reject-proposal", "Reject a proposal (human accounts only).",
         (_p("proposal_id", "integer", True), _p("review_note"))),
    Tool("upload-attachment", "Attach a file (local path, or content_base64 + filename) to a document.",
         (DOC_ID, _p("path"), _p("content_base64"), _p("filename")), handler=_upload_attachment),
    Tool("delete-attachment", "Delete an attachment.", (_p("attachment_id", "integer", True),)),
    Tool("share-document", "Create or rotate a public share link.",
         (DOC_ID, _p("expires_in_hours", "integer"), _p("expires_at"))),
    Tool("revoke-share", "Revoke a document's share link.", (DOC_ID,)),
    Tool("list-shares", "List active share links."),
    Tool("list-agent-policies", "List agent policies (admin only).", (_p("agent_user_id", "integer"),)),
    Tool("get-agent-policy", "One agent's policy row and effective level (admin only).",
         (_p("agent_user_id", "integer", True), _p("folder_id", "integer"))),
    Tool("set-agent-policy", "Set an agent's policy level (admin only; folder_id = per-folder override).",
         (_p("agent_user_id", "integer", True), _p("level", required=True, enum=POLICY_LEVELS),
          _p("folder_id", "integer"), _p("max_proposals_per_hour", "integer"), _p("allow_public_share", "boolean"))),
    Tool("list-users", "List users (admin only).", (_p("account_type", enum=("human", "agent")),
                                                     _p("include_disabled", "boolean"))),
    Tool("list-audit-logs", "Audit log (admin only).",
         (_p("actor_user_id", "integer"), _p("action"), _p("entity_type"), _p("entity_id", "integer"), LIMIT,
          OFFSET)),
    Tool("list-webhooks", "List webhooks (admin only)."),
    Tool("create-webhook", "Create a webhook (secret shown once).",
         (_p("url", required=True), _p("events", "array"), _p("name"), _p("is_active", "boolean"))),
    Tool("update-webhook", "Update a webhook.",
         (_p("webhook_id", "integer", True), _p("url"), _p("events", "array"), _p("name"),
          _p("is_active", "boolean"))),
    Tool("delete-webhook", "Delete a webhook.", (_p("webhook_id", "integer", True),)),
)

TOOLS_BY_NAME: Dict[str, Tool] = {t.full_name: t for t in TOOLS}

# --------------------------------------------------------------------------- config


def resolve_profile(profile: Optional[str] = None) -> str:
    try:
        return tool_profiles.normalize_profile(profile or os.environ.get(tool_profiles.PROFILE_ENV_VAR))
    except ValueError as exc:
        raise ToolError(str(exc), "invalid_profile") from None


def _env(names: Tuple[str, ...]) -> Optional[str]:
    for n in names:
        v = os.environ.get(n, "").strip()
        if v:
            return v
    return None


def make_client(api_key: Optional[str] = None, base_url: Optional[str] = None, **kw: Any) -> DocsClient:
    key = api_key or _env(API_KEY_ENV_VARS)
    return DocsClient(base_url or _env(BASE_URL_ENV_VARS) or DEFAULT_BASE_URL, key, **kw)


# --------------------------------------------------------------------------- public API


def get_tools(profile: Optional[str] = None) -> List[Json]:
    """MCP tool definitions visible under ``profile`` (default: ``DOCS_TOOL_PROFILE`` or ``docs_proposer``)."""
    allowed = tool_profiles.PROFILES[resolve_profile(profile)]
    return [
        {"name": t.full_name, "description": t.description, "inputSchema": t.schema()}
        for t in TOOLS if t.full_name in allowed
    ]


def describe(profile: Optional[str] = None) -> Json:
    prof = resolve_profile(profile)
    tools = get_tools(prof)
    return {"plugin": "docs", "version": PLUGIN_VERSION, "profile": prof, "tool_count": len(tools), "tools": tools}


def _coerce(param: Param, value: Any) -> Any:
    t = param.type
    if t == "integer" and isinstance(value, str) and value.strip().lstrip("-").isdigit():
        return int(value)
    if t == "boolean" and isinstance(value, str):
        s = value.strip().lower()
        if s in ("true", "1", "yes"):
            return True
        if s in ("false", "0", "no"):
            return False
    if t == "array" and isinstance(value, str):
        return [v.strip() for v in value.split(",") if v.strip()]
    ok = {
        "string": isinstance(value, str),
        "integer": isinstance(value, int) and not isinstance(value, bool),
        "boolean": isinstance(value, bool),
        "array": isinstance(value, list),
        "object": isinstance(value, dict),
    }[t]
    if not ok:
        raise ToolError(f"{param.name} must be of type {t}")
    if param.enum and value not in param.enum:
        raise ToolError(f"{param.name} must be one of: {', '.join(param.enum)}")
    return value


def _validate(tool: Tool, arguments: Json) -> Json:
    known = {p.name: p for p in tool.params}
    clean: Json = {}
    for key, value in arguments.items():
        key = key.replace("-", "_")
        if key not in known:
            raise ToolError(f"Unknown argument {key!r} for {tool.full_name}. Allowed: {', '.join(known) or 'none'}")
        if value is None:
            continue
        clean[key] = _coerce(known[key], value)
    missing = [p.name for p in tool.params if p.required and p.name not in clean]
    if missing:
        raise ToolError(f"Missing required argument(s) for {tool.full_name}: {', '.join(missing)}")
    return clean


def _default_call(client: DocsClient, tool: Tool, args: Json) -> Json:
    if tool.name == "export-document":
        return _download(client.export_document(args["document_id"], args.get("format", "md")))
    if tool.name == "download-asset":
        return _download(client.download_asset(args["attachment_id"]))
    method = getattr(client, tool.method or tool.name.replace("-", "_"))
    return method(**args)


def _api_error(exc: DocsApiError) -> Json:
    out: Json = {"status": "error", "error": str(exc), "error_type": "api_error",
                 "http_status": exc.status_code, "code": exc.code}
    if isinstance(exc, DocsVersionConflictError):
        out.update(error_type="version_conflict", live_document=exc.live_document,
                   current_version=exc.current_version,
                   hint="Re-read the document (live_document), merge, and retry with the new expected_version "
                        "(or submit a proposal).")
    elif isinstance(exc, DocsRateLimitError):
        out.update(error_type="rate_limited", retry_after=exc.retry_after)
    elif isinstance(exc, DocsPolicyDeniedError):
        out.update(error_type="policy_denied",
                   hint="Your agent policy does not allow this. Use create-proposal / create-comment instead.")
    elif isinstance(exc, DocsAuthError):
        out.update(error_type="authentication_error")
    elif isinstance(exc, DocsNotFoundError):
        out.update(error_type="not_found")
    return out


def call_tool(name: str, arguments: Optional[Json] = None, profile: Optional[str] = None,
              client: Optional[DocsClient] = None) -> Json:
    """Dispatch one tool call. Never raises: failures come back as ``{"status": "error", ...}``."""
    try:
        prof = resolve_profile(profile)
        if not name.startswith(PREFIX):
            name = PREFIX + name
        tool = TOOLS_BY_NAME.get(name)
        if tool is None:
            raise ToolError(f"Unknown tool {name!r}.", "unknown_tool")
        if name not in tool_profiles.PROFILES[prof]:
            raise ToolError(f"Tool {name} is not available in profile {prof}.", "tool_not_in_profile")
        args = _validate(tool, arguments or {})
        if client is None:
            if tool.name != "health" and not _env(API_KEY_ENV_VARS):
                raise ToolError("No API key configured: set DOCS_SMCP_API_KEY (or DOCS_API_KEY).", "configuration_error")
            client = make_client()
        body = tool.handler(client, args) if tool.handler else _default_call(client, tool, args)
        out: Json = {"status": "success"}
        for k, v in body.items():
            out["response_status" if k == "status" else k] = v
        return out
    except ToolError as exc:
        return {"status": "error", "error": str(exc), "error_type": exc.error_type}
    except DocsApiError as exc:
        return _api_error(exc)
    except (OSError, ValueError) as exc:
        return {"status": "error", "error": f"{type(exc).__name__}: {exc}", "error_type": "invalid_arguments"}


# --------------------------------------------------------------------------- CLI


def main(argv: Optional[List[str]] = None) -> int:
    ap = argparse.ArgumentParser(description="Sanctum Docs SMCP plugin")
    ap.add_argument("--profile", help=f"Tool profile (default: ${tool_profiles.PROFILE_ENV_VAR} or docs_proposer)")
    ap.add_argument("--describe", action="store_true", help="Print the tool schema for the profile")
    ap.add_argument("command", nargs="?", choices=["call"], help="call <tool> [json-args]")
    ap.add_argument("rest", nargs="*")
    ns = ap.parse_args(argv)
    if ns.describe or not ns.command:
        try:
            print(json.dumps(describe(ns.profile), indent=2))
        except ToolError as exc:
            print(json.dumps({"status": "error", "error": str(exc), "error_type": exc.error_type}))
            return 1
        return 0
    if not ns.rest:
        ap.error("call requires a tool name")
    try:
        arguments = json.loads(ns.rest[1]) if len(ns.rest) > 1 else {}
    except ValueError:
        print(json.dumps({"status": "error", "error": "arguments must be a JSON object", "error_type": "invalid_arguments"}))
        return 1
    result = call_tool(ns.rest[0], arguments, ns.profile)
    print(json.dumps(result))
    return 0 if result.get("status") == "success" else 1


if __name__ == "__main__":  # pragma: no cover
    sys.exit(main())
