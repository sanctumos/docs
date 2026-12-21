"""Standard-library HTTP client for the Sanctum Docs API (``public/api/*.php``).

Every JSON method returns the decoded envelope (``{"success": true, <payload keys>, "data": {...}}``).
Binary endpoints (:meth:`DocsClient.download_asset`, :meth:`DocsClient.export_document`) return a
:class:`~docs_sdk.models.Download`. No third-party packages are required.
"""

from __future__ import annotations

import json
import mimetypes
import os
import urllib.error
import urllib.parse
import urllib.request
import uuid
from typing import Any, Callable, Dict, List, Mapping, Optional, Sequence, Tuple, Union

from .exceptions import (
    DocsApiError,
    DocsAuthError,
    DocsNotFoundError,
    DocsPolicyDeniedError,
    DocsRateLimitError,
    DocsVersionConflictError,
)
from .models import JSON, Download

#: transport(method, url, headers, body, timeout) -> (status, response_headers, response_body)
Transport = Callable[[str, str, Dict[str, str], Optional[bytes], float], Tuple[int, Dict[str, str], bytes]]

_VERSION_CONFLICT_CODES = ("document.version_conflict", "proposal.stale")


def _default_transport(method: str, url: str, headers: Dict[str, str], body: Optional[bytes], timeout: float):
    req = urllib.request.Request(url, data=body, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:  # noqa: S310 - caller-provided http(s) base_url
            return resp.status, dict(resp.headers.items()), resp.read()
    except urllib.error.HTTPError as exc:
        return exc.code, dict(exc.headers.items()), exc.read()
    except (urllib.error.URLError, OSError, ValueError) as exc:
        raise DocsApiError(f"Request failed: {exc}", code="http.transport") from exc


def _compact(**fields: Any) -> JSON:
    """Drop ``None`` values so the server applies its own defaults."""
    return {k: v for k, v in fields.items() if v is not None}


def _query_value(value: Any) -> str:
    if isinstance(value, bool):
        return "true" if value else "false"
    if isinstance(value, (list, tuple, set)):
        return ",".join(str(v) for v in value)
    return str(value)


def _header(headers: Mapping[str, str], name: str) -> Optional[str]:
    lname = name.lower()
    for key, value in headers.items():
        if key.lower() == lname:
            return value
    return None


def raise_for_error(status: int, headers: Mapping[str, str], raw: bytes) -> None:
    """Map an error response onto the SDK exception hierarchy."""
    try:
        body = json.loads(raw.decode("utf-8")) if raw else None
    except (ValueError, UnicodeDecodeError):
        body = None
    if not isinstance(body, dict):
        text = raw.decode("utf-8", "replace").strip()[:200] if raw else ""
        raise DocsApiError(text or f"HTTP {status}", status_code=status, code="http.error")
    obj = body.get("error_object") if isinstance(body.get("error_object"), dict) else {}
    message = str(body.get("error") or obj.get("message") or f"HTTP {status}")
    code = obj.get("code")
    details = obj.get("details") if isinstance(obj.get("details"), dict) else {}
    common: Dict[str, Any] = dict(status_code=status, code=code, details=details, response=body)
    if status == 401:
        raise DocsAuthError(message, **common)
    if status == 403:
        raise DocsPolicyDeniedError(message, **common)
    if status == 404:
        raise DocsNotFoundError(message, **common)
    if status == 409 and code in _VERSION_CONFLICT_CODES:
        live = body.get("document") if isinstance(body.get("document"), dict) else details.get("document")
        raise DocsVersionConflictError(message, live_document=live if isinstance(live, dict) else None, **common)
    if status == 429:
        retry = _header(headers, "Retry-After")
        if retry is None:
            retry = details.get("retry_after")
        try:
            retry_after: Optional[int] = int(retry) if retry is not None else None
        except (TypeError, ValueError):
            retry_after = None
        raise DocsRateLimitError(message, retry_after=retry_after, **common)
    raise DocsApiError(message, **common)


def encode_multipart(
    fields: Mapping[str, Any], files: Mapping[str, Tuple[str, bytes, str]]
) -> Tuple[bytes, str]:
    """Build a ``multipart/form-data`` body. ``files`` maps field -> (filename, bytes, content_type)."""
    boundary = "docs-sdk-" + uuid.uuid4().hex
    out: List[bytes] = []
    for name, value in fields.items():
        out.append(
            f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode("utf-8")
        )
    for name, (filename, content, ctype) in files.items():
        safe = filename.replace('"', "_").replace("\r", "").replace("\n", "")
        out.append(
            (
                f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{safe}"\r\n'
                f"Content-Type: {ctype}\r\n\r\n"
            ).encode("utf-8")
            + content
            + b"\r\n"
        )
    out.append(f"--{boundary}--\r\n".encode("utf-8"))
    return b"".join(out), f"multipart/form-data; boundary={boundary}"


class _Base:
    """Shared transport plumbing."""

    def __init__(
        self,
        base_url: str,
        api_key: Optional[str] = None,
        timeout: float = 30.0,
        transport: Optional[Transport] = None,
    ) -> None:
        self.base_url = base_url.rstrip("/")
        self.api_key = api_key
        self.timeout = timeout
        self._transport: Transport = transport or _default_transport

    def _auth_headers(self) -> Dict[str, str]:
        return {"X-API-Key": self.api_key} if self.api_key else {}

    def _url(self, path: str, params: Optional[Mapping[str, Any]] = None) -> str:
        url = f"{self.base_url}/{path.lstrip('/')}"
        query = [(k, _query_value(v)) for k, v in (params or {}).items() if v is not None]
        return url + ("?" + urllib.parse.urlencode(query) if query else "")

    def _send(
        self,
        method: str,
        path: str,
        params: Optional[Mapping[str, Any]] = None,
        data: Optional[Mapping[str, Any]] = None,
        raw_body: Optional[bytes] = None,
        content_type: Optional[str] = None,
    ) -> Tuple[int, Dict[str, str], bytes]:
        headers = {"Accept": "application/json", **self._auth_headers()}
        body = raw_body
        if data is not None:
            body = json.dumps(data).encode("utf-8")
            content_type = "application/json"
        if content_type:
            headers["Content-Type"] = content_type
        status, resp_headers, payload = self._transport(method, self._url(path, params), headers, body, self.timeout)
        if status >= 400:
            raise_for_error(status, resp_headers, payload)
        return status, resp_headers, payload

    def _request(self, method: str, path: str, params=None, data=None, **kw: Any) -> JSON:
        status, _headers, payload = self._send(method, path, params, data, **kw)
        try:
            body = json.loads(payload.decode("utf-8"))
        except (ValueError, UnicodeDecodeError):
            raise DocsApiError("Response was not valid JSON", status_code=status, code="http.invalid_json") from None
        if not isinstance(body, dict):
            raise DocsApiError("Unexpected JSON response shape", status_code=status, code="http.invalid_json")
        return body

    def _get(self, path: str, **params: Any) -> JSON:
        return self._request("GET", path, params=params)

    def _post(self, path: str, **fields: Any) -> JSON:
        return self._request("POST", path, data=_compact(**fields))


class DocsClient(_Base):
    """Client for a Sanctum Docs server.

    Args:
        base_url: Server root, e.g. ``https://docs.example.com`` (the SDK appends ``/api/<endpoint>.php``).
        api_key: Sent as ``X-API-Key``.
        timeout: Per-request timeout in seconds.
        transport: Optional callable replacing the urllib transport (used by tests).
    """

    def _aget(self, endpoint: str, **params: Any) -> JSON:
        return self._get(f"api/{endpoint}", **params)

    def _apost(self, endpoint: str, **fields: Any) -> JSON:
        return self._post(f"api/{endpoint}", **fields)

    # ------------------------------------------------------------------ health

    def health(self) -> JSON:
        """GET health.php (no auth). Not enveloped: ``{"status": "ok", "db_ok": true, "fts5_ok": true, ...}``."""
        return self._aget("health.php")

    # ------------------------------------------------------------------ users, keys, audit

    def list_users(self, account_type: Optional[str] = None, include_disabled: Optional[bool] = None) -> JSON:
        return self._aget("list-users.php", account_type=account_type, include_disabled=include_disabled)

    def create_user(self, username: str, email: str, password: Optional[str] = None, role: Optional[str] = None,
                    account_type: Optional[str] = None, **extra: Any) -> JSON:
        """Admin only. Extra fields (``display_name`` ...) are passed through."""
        return self._apost("create-user.php", username=username, email=email, password=password, role=role,
                           account_type=account_type, **extra)

    def update_user(self, user_id: Optional[int] = None, **fields: Any) -> JSON:
        """Update yourself (``display_name``, ``timezone``, ``skin_slug``) or, as admin, any user."""
        return self._apost("update-user.php", user_id=user_id, **fields)

    def create_api_key(self, name: str, user_id: Optional[int] = None, scopes: Optional[List[str]] = None) -> JSON:
        """The plaintext key is returned once in ``api_key.api_key``."""
        return self._apost("create-api-key.php", name=name, user_id=user_id, scopes=scopes)

    def list_api_keys(self, user_id: Optional[int] = None, all_keys: bool = False) -> JSON:
        return self._aget("list-api-keys.php", user_id=user_id, all=1 if all_keys else None)

    def revoke_api_key(self, key_id: int) -> JSON:
        return self._apost("revoke-api-key.php", key_id=key_id)

    def list_audit_logs(self, actor_user_id: Optional[int] = None, action: Optional[str] = None,
                        entity_type: Optional[str] = None, entity_id: Optional[int] = None,
                        limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        """Admin only."""
        return self._aget("list-audit-logs.php", actor_user_id=actor_user_id, action=action,
                          entity_type=entity_type, entity_id=entity_id, limit=limit, offset=offset)

    # ------------------------------------------------------------------ folders

    def list_folders(self, parent_id: Optional[int] = None, directory_path: Optional[str] = None) -> JSON:
        return self._aget("list-folders.php", parent_id=parent_id, directory_path=directory_path)

    def create_folder(self, name: str, parent_id: Optional[int] = None, slug: Optional[str] = None) -> JSON:
        return self._apost("create-folder.php", name=name, parent_id=parent_id, slug=slug)

    def update_folder(self, folder_id: int, **fields: Any) -> JSON:
        """Fields: ``name``, ``slug``, ``parent_id`` (move)."""
        return self._apost("update-folder.php", id=folder_id, **fields)

    def delete_folder(self, folder_id: int) -> JSON:
        """Only empty folders (no children, no documents including trash) can be deleted (409 ``folder.not_empty``)."""
        return self._apost("delete-folder.php", id=folder_id)

    # ------------------------------------------------------------------ documents

    def list_documents(self, folder_id: Optional[int] = None, directory_path: Optional[str] = None,
                       include_trashed: Optional[bool] = None, include_body: Optional[bool] = None,
                       limit: Optional[int] = None, offset: Optional[int] = None) -> JSON:
        return self._aget("list-documents.php", folder_id=folder_id, directory_path=directory_path,
                          include_trashed=include_trashed, include_body=include_body, limit=limit, offset=offset)

    def get_document(self, document_id: int, include_trashed: Optional[bool] = None) -> JSON:
        return self._aget("get-document.php", id=document_id, include_trashed=include_trashed)

    def get_document_by_slug(self, folder_id: int, slug: str, include_trashed: Optional[bool] = None) -> JSON:
        return self._aget("get-document.php", folder_id=folder_id, slug=slug, include_trashed=include_trashed)

    def create_document(self, title: str = "", body_md: str = "", folder_id: Optional[int] = None,
                        slug: Optional[str] = None, change_summary: Optional[str] = None) -> JSON:
        """Creates version 1. Without ``folder_id`` the document lands in *Unfiled*."""
        return self._apost("create-document.php", title=title, body_md=body_md, folder_id=folder_id, slug=slug,
                           change_summary=change_summary)

    def update_document(self, document_id: int, expected_version: int, **fields: Any) -> JSON:
        """Save with optimistic locking (``expected_version`` is required).

        A mismatch raises :class:`DocsVersionConflictError` carrying the live document. Fields: ``title``,
        ``body_md``, ``slug``, ``folder_id`` (move), ``change_summary``.
        """
        return self._apost("update-document.php", id=document_id, expected_version=expected_version, **fields)

    def append_document(self, document_id: int, text: str, expected_version: Optional[int] = None,
                        change_summary: Optional[str] = "Appended text") -> JSON:
        """Append ``text`` (blank-line separated) as a new version.

        There is no dedicated endpoint, so this reads the document and writes back with ``expected_version``
        (defaulting to the version just read); a concurrent edit raises :class:`DocsVersionConflictError`.
        """
        if not text or not text.strip():
            raise ValueError("text is required")
        doc = self.get_document(document_id)["document"]
        body = doc.get("body_md") or ""
        new_body = text if body == "" else body.rstrip("\n") + "\n\n" + text
        version = expected_version if expected_version is not None else doc.get("version")
        return self.update_document(document_id, version, body_md=new_body, change_summary=change_summary)

    def delete_document(self, document_id: int) -> JSON:
        """Moves the document to the trash (reversible with :meth:`restore_document`)."""
        return self._apost("delete-document.php", id=document_id)

    def restore_document(self, document_id: int) -> JSON:
        return self._apost("restore-document.php", id=document_id)

    # ------------------------------------------------------------------ soft edit lease

    def acquire_lease(self, document_id: int, force: bool = False) -> JSON:
        """Take the edit lease; 409 ``lease.held`` when someone else holds it, unless ``force``."""
        return self._apost("acquire-document-lease.php", id=document_id, force=True if force else None)

    def renew_lease(self, document_id: int) -> JSON:
        return self._apost("renew-document-lease.php", id=document_id)

    def release_lease(self, document_id: int) -> JSON:
        return self._apost("release-document-lease.php", id=document_id)

    # ------------------------------------------------------------------ revisions

    def list_revisions(self, document_id: int, include_body: Optional[bool] = None, limit: Optional[int] = None,
                       offset: Optional[int] = None) -> JSON:
        return self._aget("list-document-revisions.php", id=document_id, include_body=include_body,
                          limit=limit, offset=offset)

    def get_revision(self, document_id: int, version: int) -> JSON:
        """One revision (with body), resolved from the revision list (there is no single-revision endpoint)."""
        offset = 0
        while True:
            page = self.list_revisions(document_id, include_body=True, limit=200, offset=offset).get("revisions", [])
            for rev in page:
                if int(rev.get("version", -1)) == int(version):
                    return {"success": True, "revision": rev, "data": {"revision": rev}}
            if len(page) < 200:
                break
            offset += len(page)
        raise DocsNotFoundError(f"Revision {version} not found.", status_code=404, code="revision.not_found")

    def diff_revisions(self, document_id: int, from_version: Optional[int] = None,
                       to_version: Optional[int] = None) -> JSON:
        return self._aget("diff-document-revisions.php", id=document_id, **{"from": from_version, "to": to_version})

    def restore_revision(self, document_id: int, version: int, expected_version: Optional[int] = None) -> JSON:
        """Restoring writes a *new* version with the old content."""
        return self._apost("restore-document-revision.php", id=document_id, version=version,
                           expected_version=expected_version)

    # ------------------------------------------------------------------ comments

    def list_comments(self, document_id: int, include_resolved: Optional[bool] = None,
                      include_trashed: Optional[bool] = None, html: Optional[bool] = None) -> JSON:
        return self._aget("list-document-comments.php", document_id=document_id,
                          include_resolved=include_resolved, include_trashed=include_trashed, html=html)

    def create_comment(self, document_id: int, body_md: str) -> JSON:
        return self._apost("create-document-comment.php", document_id=document_id, body_md=body_md)

    def resolve_comment(self, comment_id: int) -> JSON:
        return self._apost("resolve-document-comment.php", id=comment_id)

    def reopen_comment(self, comment_id: int) -> JSON:
        return self._apost("reopen-document-comment.php", id=comment_id)

    def delete_comment(self, comment_id: int) -> JSON:
        return self._apost("delete-document-comment.php", id=comment_id)

    # ------------------------------------------------------------------ search & rendering

    def search(self, q: str, folder_id: Optional[int] = None, folder: Optional[str] = None,
               title: Optional[str] = None, limit: Optional[int] = None, offset: Optional[int] = None,
               snippets_only: Optional[bool] = None) -> JSON:
        """FTS5 search. ``q`` also understands ``folder:`` and ``title:`` tokens. Items never contain the body."""
        return self._aget("search.php", q=q, folder_id=folder_id, folder=folder, title=title, limit=limit,
                          offset=offset, snippets_only=snippets_only)

    def render_markdown(self, body_md: str, mode: Optional[str] = None, collect_toc: Optional[bool] = None) -> JSON:
        """Server-side sanitised Markdown -> HTML (``mode``: ``admin`` | ``public``)."""
        return self._apost("render-markdown.php", body_md=body_md, mode=mode, collect_toc=collect_toc)

    # ------------------------------------------------------------------ agent policies

    def list_agent_policies(self, agent_user_id: Optional[int] = None) -> JSON:
        """Admin only."""
        return self._aget("list-agent-policies.php", agent_user_id=agent_user_id)

    def get_agent_policy(self, agent_user_id: int, folder_id: Optional[int] = None) -> JSON:
        """Admin only. Returns the stored row (may be ``None``) and the ``effective_level``."""
        return self._aget("get-agent-policy.php", agent_user_id=agent_user_id, folder_id=folder_id)

    def set_agent_policy(self, agent_user_id: int, level: str, folder_id: Optional[int] = None,
                         max_proposals_per_hour: Optional[int] = None,
                         allow_public_share: Optional[bool] = None) -> JSON:
        """Admin only. ``folder_id`` creates a per-folder override; omit it for the global row."""
        return self._apost("set-agent-policy.php", agent_user_id=agent_user_id, level=level, folder_id=folder_id,
                           max_proposals_per_hour=max_proposals_per_hour, allow_public_share=allow_public_share)

    # ------------------------------------------------------------------ proposals

    def create_proposal(self, document_id: int, proposal_type: str, base_version: int, proposed_body_md: str,
                        proposed_title: Optional[str] = None, rationale: Optional[str] = None) -> JSON:
        """``proposal_type``: ``patch`` (``proposed_body_md`` is a unified diff) or ``replace`` (full Markdown)."""
        return self._apost("create-proposal.php", document_id=document_id, proposal_type=proposal_type,
                           base_version=base_version, proposed_body_md=proposed_body_md,
                           proposed_title=proposed_title, rationale=rationale)

    def list_proposals(self, document_id: Optional[int] = None, status: Optional[str] = None,
                       include_body: Optional[bool] = None, limit: Optional[int] = None,
                       offset: Optional[int] = None) -> JSON:
        return self._aget("list-proposals.php", document_id=document_id, status=status, include_body=include_body,
                          limit=limit, offset=offset)

    def get_proposal(self, proposal_id: int) -> JSON:
        return self._aget("get-proposal.php", id=proposal_id)

    def accept_proposal(self, proposal_id: int, change_summary: Optional[str] = None,
                        body_md: Optional[str] = None, title: Optional[str] = None,
                        expected_version: Optional[int] = None) -> JSON:
        """Human only. Passing ``body_md`` accepts *with edits* (saved on top of the live version)."""
        return self._apost("accept-proposal.php", id=proposal_id, change_summary=change_summary,
                           body_md=body_md, title=title, expected_version=expected_version)

    def reject_proposal(self, proposal_id: int, review_note: Optional[str] = None) -> JSON:
        """Human only."""
        return self._apost("reject-proposal.php", id=proposal_id, review_note=review_note)

    def withdraw_proposal(self, proposal_id: int) -> JSON:
        """Only the author of a still-pending proposal."""
        return self._apost("withdraw-proposal.php", id=proposal_id)

    # ------------------------------------------------------------------ outbox & webhooks

    def list_outbox(self, since_id: Optional[int] = None, event_type: Optional[str] = None,
                    unacked: Optional[bool] = None, limit: Optional[int] = None) -> JSON:
        return self._aget("list-outbox.php", since_id=since_id, event_type=event_type, unacked=unacked, limit=limit)

    def ack_outbox(self, event_id: int) -> JSON:
        """Idempotent."""
        return self._apost("ack-outbox.php", event_id=event_id)

    def list_webhooks(self) -> JSON:
        return self._aget("list-webhooks.php")

    def create_webhook(self, url: str, events: Optional[List[str]] = None, name: Optional[str] = None,
                       is_active: Optional[bool] = None) -> JSON:
        """Admin only. The signing secret is returned once."""
        return self._apost("create-webhook.php", url=url, events=events, name=name, is_active=is_active)

    def update_webhook(self, webhook_id: int, **fields: Any) -> JSON:
        return self._apost("update-webhook.php", id=webhook_id, **fields)

    def delete_webhook(self, webhook_id: int) -> JSON:
        return self._apost("delete-webhook.php", id=webhook_id)

    # ------------------------------------------------------------------ attachments, export, sharing

    def upload_attachment(self, document_id: int, file: Union[str, "os.PathLike[str]", bytes],
                          filename: Optional[str] = None, content_type: Optional[str] = None) -> JSON:
        """Multipart upload. ``file`` is a path or raw bytes (then ``filename`` is required)."""
        if isinstance(file, (bytes, bytearray)):
            if not filename:
                raise ValueError("filename is required when uploading raw bytes")
            content = bytes(file)
        else:
            path = os.fspath(file)
            with open(path, "rb") as fh:
                content = fh.read()
            filename = filename or os.path.basename(path)
        ctype = content_type or mimetypes.guess_type(filename)[0] or "application/octet-stream"
        body, header = encode_multipart({"document_id": document_id}, {"file": (filename, content, ctype)})
        return self._request("POST", "api/upload-attachment.php", raw_body=body, content_type=header)

    def list_attachments(self, document_id: int) -> JSON:
        return self._aget("list-attachments.php", document_id=document_id)

    def _binary(self, endpoint: str, **params: Any) -> Download:
        _status, headers, payload = self._send("GET", f"api/{endpoint}", params=params)
        disp = _header(headers, "Content-Disposition") or ""
        name = None
        if "filename*=UTF-8''" in disp:
            name = urllib.parse.unquote(disp.split("filename*=UTF-8''", 1)[1].split(";")[0])
        elif 'filename="' in disp:
            name = disp.split('filename="', 1)[1].split('"', 1)[0]
        return Download(
            content=payload,
            content_type=_header(headers, "Content-Type") or "application/octet-stream",
            filename=name,
        )

    def download_asset(self, attachment_id: int) -> Download:
        return self._binary("get-asset.php", id=attachment_id)

    def delete_attachment(self, attachment_id: int) -> JSON:
        return self._apost("delete-attachment.php", id=attachment_id)

    def export_document(self, document_id: int, format: str = "md") -> Download:
        """One-way export: ``md`` (saved Markdown) or ``docx``."""
        return self._binary("export-document.php", document_id=document_id, format=format)

    def share_document(self, document_id: int, expires_in_hours: Optional[int] = None,
                       expires_at: Optional[str] = None) -> JSON:
        return self._apost("share-document.php", document_id=document_id, expires_in_hours=expires_in_hours,
                           expires_at=expires_at)

    def revoke_share(self, document_id: int) -> JSON:
        return self._apost("revoke-share.php", document_id=document_id)

    def list_shares(self) -> JSON:
        return self._aget("list-shares.php")

    # ------------------------------------------------------------------ companion bridge

    def companion(self, token: Optional[str] = None) -> "CompanionBridgeClient":
        """A :class:`CompanionBridgeClient` on the same server, using ``token`` (default: this client's key)."""
        return CompanionBridgeClient(self.base_url, token or self.api_key, self.timeout, self._transport)


class CompanionBridgeClient(_Base):
    """Client for ``/companion-bridge/api/v1`` (the configurable pull bridge).

    Authenticates with ``Authorization: Bearer <token>``. The *poller* side (``poll`` / ``ack`` / ``reply``) uses
    ``DOCS_COMPANION_POLL_KEY`` or the companion agent's hidden bridge key; the *user* side (``threads`` /
    ``messages``) uses a human's companion-bridge token. The bridge never calls out: the companion polls.
    """

    PREFIX = "companion-bridge/api/v1"

    def _auth_headers(self) -> Dict[str, str]:
        return {"Authorization": f"Bearer {self.api_key}"} if self.api_key else {}

    def _v1(self, name: str) -> str:
        return f"{self.PREFIX}/{name}.php"

    def health(self) -> JSON:
        return self._get(self._v1("health"))

    def poll(self, since_id: int = 0, limit: Optional[int] = None) -> JSON:
        """Pending inbound messages (poller side)."""
        return self._get(self._v1("poll"), since_id=since_id, limit=limit)

    def ack(self, ids: Sequence[int]) -> JSON:
        return self._request("POST", self._v1("ack"), data={"ids": list(ids)})

    def reply(self, thread_id: str, body: str, in_reply_to_id: Optional[int] = None,
              metadata: Optional[Dict[str, Any]] = None) -> JSON:
        return self._post(self._v1("reply"), thread_id=thread_id, body=body, in_reply_to_id=in_reply_to_id,
                          metadata=metadata)

    def list_threads(self) -> JSON:
        """User side."""
        return self._get(self._v1("threads"))

    def create_thread(self, title: str = "") -> JSON:
        return self._post(self._v1("threads"), title=title)

    def list_messages(self, thread_id: str, after_id: int = 0, limit: Optional[int] = None) -> JSON:
        return self._get(self._v1("messages"), thread_id=thread_id, after_id=after_id, limit=limit)

    def send_message(self, body: str, thread_id: Optional[str] = None,
                     context: Optional[Dict[str, Any]] = None) -> JSON:
        return self._post(self._v1("messages"), body=body, thread_id=thread_id, context=context)
