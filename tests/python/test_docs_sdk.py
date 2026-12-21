"""Unit tests for docs_sdk with a mocked transport."""

from __future__ import annotations

import io
import json
import urllib.error
from urllib.parse import parse_qs, urlparse

import pytest

import docs_sdk
from docs_sdk import (
    CompanionBridgeClient,
    DocsApiError,
    DocsAuthError,
    DocsClient,
    DocsNotFoundError,
    DocsPolicyDeniedError,
    DocsRateLimitError,
    DocsVersionConflictError,
    Download,
    policy_rank,
)
from docs_sdk import client as client_mod


def err(code, message="boom", details=None, **extra):
    return {"success": False, "error": message,
            "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


def query(fake):
    return {k: v[0] for k, v in parse_qs(urlparse(fake.last["url"]).query).items()}


def path(fake):
    return urlparse(fake.last["url"]).path


# ------------------------------------------------------------------ plumbing


def test_models_and_exports():
    assert policy_rank("read_only") == 1 and policy_rank("full_manage") == 3 and policy_rank("nope") == 0
    assert docs_sdk.DEFAULT_POLICY_LEVEL in docs_sdk.POLICY_LEVELS
    assert "document.updated" in docs_sdk.OUTBOX_EVENTS
    assert docs_sdk.__version__


def test_auth_header_and_url(fake, client):
    client.health()
    assert fake.last["headers"]["X-API-Key"] == "dk_key"
    assert fake.last["url"] == "https://docs.test/api/health.php"
    assert fake.last["method"] == "GET"
    anon = DocsClient("https://docs.test", transport=fake)
    anon.health()
    assert "X-API-Key" not in fake.last["headers"]


def test_query_encoding_drops_none_and_formats(fake, client):
    client.list_documents(folder_id=3, include_trashed=True, include_body=False, limit=5)
    assert query(fake) == {"folder_id": "3", "include_trashed": "true", "include_body": "false", "limit": "5"}
    from docs_sdk.client import _query_value
    assert _query_value([1, 2]) == "1,2"


def test_post_sends_json_and_compacts(fake, client):
    client.create_document(title="T", body_md="b")
    assert fake.last["method"] == "POST"
    assert fake.last["headers"]["Content-Type"] == "application/json"
    assert fake.json_body() == {"title": "T", "body_md": "b"}


def test_non_json_and_non_object_success(fake, client):
    fake.push(200, b"<html>")
    with pytest.raises(DocsApiError) as e:
        client.health()
    assert e.value.code == "http.invalid_json"
    fake.push(200, b"[1]")
    with pytest.raises(DocsApiError):
        client.health()


# ------------------------------------------------------------------ errors


@pytest.mark.parametrize("status,cls", [(401, DocsAuthError), (403, DocsPolicyDeniedError),
                                        (404, DocsNotFoundError), (500, DocsApiError)])
def test_error_mapping(fake, client, status, cls):
    fake.push(status, err("x.code", "nope"))
    with pytest.raises(cls) as e:
        client.get_document(1)
    assert e.value.status_code == status and e.value.code == "x.code" and str(e.value) == "nope"
    assert e.value.response["success"] is False


def test_policy_denied_is_auth_subclass():
    assert issubclass(DocsPolicyDeniedError, DocsAuthError)


def test_version_conflict(fake, client):
    live = {"id": 1, "version": 5}
    fake.push(409, err("document.version_conflict", "changed", {"expected_version": 3, "current_version": 5},
                       document=live, expected_version=3, current_version=5))
    with pytest.raises(DocsVersionConflictError) as e:
        client.update_document(1, 3, body_md="x")
    assert e.value.live_document == live
    assert e.value.current_version == 5 and e.value.expected_version == 3


def test_version_conflict_fallbacks(fake, client):
    fake.push(409, err("proposal.stale", "stale", {"current_version": 9}))
    with pytest.raises(DocsVersionConflictError) as e:
        client.accept_proposal(1)
    assert e.value.current_version == 9 and e.value.expected_version is None and e.value.live_document is None
    fake.push(409, err("document.version_conflict", "c", {"document": {"version": 6}}))
    with pytest.raises(DocsVersionConflictError) as e:
        client.update_document(1, 1)
    assert e.value.live_document == {"version": 6} and e.value.current_version == 6
    exc = DocsVersionConflictError("x", live_document={"version": "4"})
    assert exc.current_version == 4
    assert DocsVersionConflictError("x").current_version is None


def test_other_409_is_generic(fake, client):
    fake.push(409, err("lease.held", "held", lease={"locked_by": 2}))
    with pytest.raises(DocsApiError) as e:
        client.acquire_lease(1)
    assert not isinstance(e.value, DocsVersionConflictError)
    assert e.value.code == "lease.held" and e.value.response["lease"]["locked_by"] == 2


def test_rate_limit_header_details_and_bad_value(fake, client):
    fake.push(429, err("rate.limited"), headers={"retry-after": "12"})
    with pytest.raises(DocsRateLimitError) as e:
        client.share_document(1)
    assert e.value.retry_after == 12
    fake.push(429, err("rate.limited", details={"retry_after": 7}))
    with pytest.raises(DocsRateLimitError) as e:
        client.share_document(1)
    assert e.value.retry_after == 7
    fake.push(429, err("rate.limited"), headers={"Retry-After": "soon"})
    with pytest.raises(DocsRateLimitError) as e:
        client.share_document(1)
    assert e.value.retry_after is None
    fake.push(429, err("rate.limited"))
    with pytest.raises(DocsRateLimitError) as e:
        client.share_document(1)
    assert e.value.retry_after is None


def test_non_json_error_bodies(fake, client):
    fake.push(502, b"Bad gateway")
    with pytest.raises(DocsApiError) as e:
        client.health()
    assert e.value.status_code == 502 and "Bad gateway" in str(e.value)
    fake.push(500, b"")
    with pytest.raises(DocsApiError) as e:
        client.health()
    assert str(e.value) == "HTTP 500"
    fake.push(500, b"\xff\xfe")
    with pytest.raises(DocsApiError):
        client.health()
    fake.push(500, {"success": False})
    with pytest.raises(DocsApiError) as e:
        client.health()
    assert str(e.value) == "HTTP 500"


def test_api_error_str_falls_back():
    assert str(DocsApiError()) == ""
    assert DocsApiError("m", details="bad", response="bad").details == {}


# ------------------------------------------------------------------ default transport


class _Resp:
    def __init__(self, status=200, body=b'{"success": true}', headers=None):
        self.status, self._body = status, body
        self.headers = headers or {"Content-Type": "application/json"}

    def read(self):
        return self._body

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


def test_default_transport_ok(monkeypatch):
    seen = {}

    def fake_open(req, timeout):
        seen["req"], seen["timeout"] = req, timeout
        return _Resp()

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", fake_open)
    out = DocsClient("http://x", "k", timeout=3).health()
    assert out == {"success": True}
    assert seen["req"].get_header("X-api-key") == "k" and seen["timeout"] == 3


def test_default_transport_http_error(monkeypatch):
    def fake_open(req, timeout):
        raise urllib.error.HTTPError(req.full_url, 404, "nf", {"Content-Type": "application/json"},
                                     io.BytesIO(json.dumps(err("document.not_found")).encode()))

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", fake_open)
    with pytest.raises(DocsNotFoundError):
        DocsClient("http://x", "k").get_document(1)


def test_default_transport_connection_error(monkeypatch):
    def fake_open(req, timeout):
        raise urllib.error.URLError("refused")

    monkeypatch.setattr(client_mod.urllib.request, "urlopen", fake_open)
    with pytest.raises(DocsApiError) as e:
        DocsClient("http://x").health()
    assert e.value.code == "http.transport"


# ------------------------------------------------------------------ endpoint coverage


def test_users_keys_audit(fake, client):
    client.list_users(account_type="agent", include_disabled=True)
    assert path(fake) == "/api/list-users.php" and query(fake) == {"account_type": "agent", "include_disabled": "true"}
    client.create_user("bot", "b@x.test", role="member", account_type="agent", display_name="Bot")
    assert fake.json_body() == {"username": "bot", "email": "b@x.test", "role": "member",
                                "account_type": "agent", "display_name": "Bot"}
    client.update_user(4, timezone="UTC")
    assert path(fake) == "/api/update-user.php" and fake.json_body() == {"user_id": 4, "timezone": "UTC"}
    client.create_api_key("k", user_id=2, scopes=["a"])
    assert fake.json_body() == {"name": "k", "user_id": 2, "scopes": ["a"]}
    client.list_api_keys(user_id=2)
    assert query(fake) == {"user_id": "2"}
    client.list_api_keys(all_keys=True)
    assert query(fake) == {"all": "1"}
    client.revoke_api_key(9)
    assert path(fake) == "/api/revoke-api-key.php" and fake.json_body() == {"key_id": 9}
    client.list_audit_logs(actor_user_id=1, action="document.update", entity_type="document", entity_id=2,
                           limit=10, offset=5)
    assert query(fake)["action"] == "document.update" and query(fake)["offset"] == "5"


def test_folders(fake, client):
    client.list_folders(parent_id=1, directory_path="/a")
    assert query(fake) == {"parent_id": "1", "directory_path": "/a"}
    client.create_folder("Specs", parent_id=1, slug="specs")
    assert path(fake) == "/api/create-folder.php"
    assert fake.json_body() == {"name": "Specs", "parent_id": 1, "slug": "specs"}
    client.update_folder(5, name="New")
    assert fake.json_body() == {"id": 5, "name": "New"}
    client.delete_folder(5)
    assert path(fake) == "/api/delete-folder.php" and fake.json_body() == {"id": 5}


def test_documents(fake, client):
    client.get_document(3, include_trashed=True)
    assert query(fake) == {"id": "3", "include_trashed": "true"}
    client.get_document_by_slug(2, "intro")
    assert query(fake) == {"folder_id": "2", "slug": "intro"}
    client.create_document("T", "B", folder_id=2, slug="t", change_summary="c")
    assert fake.json_body() == {"title": "T", "body_md": "B", "folder_id": 2, "slug": "t", "change_summary": "c"}
    client.update_document(3, 4, title="N")
    assert path(fake) == "/api/update-document.php"
    assert fake.json_body() == {"id": 3, "expected_version": 4, "title": "N"}
    client.delete_document(3)
    assert path(fake) == "/api/delete-document.php"
    client.restore_document(3)
    assert path(fake) == "/api/restore-document.php"


def test_append_document(fake, client):
    fake.push(200, {"document": {"id": 3, "version": 2, "body_md": "one\n"}})
    client.append_document(3, "two")
    body = fake.json_body()
    assert body["body_md"] == "one\n\ntwo" and body["expected_version"] == 2
    assert body["change_summary"] == "Appended text"
    fake.push(200, {"document": {"id": 3, "version": 2, "body_md": ""}})
    client.append_document(3, "first", expected_version=1)
    assert fake.json_body()["body_md"] == "first" and fake.json_body()["expected_version"] == 1
    with pytest.raises(ValueError):
        client.append_document(3, "   ")


def test_leases(fake, client):
    client.acquire_lease(3, force=True)
    assert path(fake) == "/api/acquire-document-lease.php" and fake.json_body() == {"id": 3, "force": True}
    client.acquire_lease(3)
    assert fake.json_body() == {"id": 3}
    client.renew_lease(3)
    assert path(fake) == "/api/renew-document-lease.php"
    client.release_lease(3)
    assert path(fake) == "/api/release-document-lease.php"


def test_revisions(fake, client):
    client.list_revisions(3, include_body=True, limit=5, offset=1)
    assert path(fake) == "/api/list-document-revisions.php" and query(fake)["id"] == "3"
    client.diff_revisions(3, from_version=1, to_version=2)
    assert path(fake) == "/api/diff-document-revisions.php"
    assert query(fake) == {"id": "3", "from": "1", "to": "2"}
    client.restore_revision(3, 1, expected_version=4)
    assert fake.json_body() == {"id": 3, "version": 1, "expected_version": 4}


def test_get_revision_found_and_paged(fake, client):
    fake.push(200, {"revisions": [{"version": 1}, {"version": 2, "body_md": "x"}]})
    assert client.get_revision(3, 2)["revision"]["body_md"] == "x"
    page1 = [{"version": v} for v in range(1, 201)]
    fake.push(200, {"revisions": page1})
    fake.push(200, {"revisions": [{"version": 201, "body_md": "late"}]})
    assert client.get_revision(3, 201)["revision"]["body_md"] == "late"
    assert query(fake)["offset"] == "200"


def test_get_revision_missing(fake, client):
    fake.push(200, {"revisions": []})
    with pytest.raises(DocsNotFoundError) as e:
        client.get_revision(3, 9)
    assert e.value.code == "revision.not_found"


def test_comments(fake, client):
    client.list_comments(3, include_resolved=True, html=True)
    assert query(fake) == {"document_id": "3", "include_resolved": "true", "html": "true"}
    client.create_comment(3, "hi")
    assert fake.json_body() == {"document_id": 3, "body_md": "hi"}
    client.resolve_comment(8)
    assert path(fake) == "/api/resolve-document-comment.php"
    client.reopen_comment(8)
    assert path(fake) == "/api/reopen-document-comment.php"
    client.delete_comment(8)
    assert path(fake) == "/api/delete-document-comment.php" and fake.json_body() == {"id": 8}


def test_search_and_render(fake, client):
    client.search("folder:specs ledger", folder_id=2, limit=5, snippets_only=True)
    assert path(fake) == "/api/search.php"
    assert query(fake) == {"q": "folder:specs ledger", "folder_id": "2", "limit": "5", "snippets_only": "true"}
    client.render_markdown("# x", mode="public", collect_toc=True)
    assert fake.json_body() == {"body_md": "# x", "mode": "public", "collect_toc": True}


def test_policies(fake, client):
    client.list_agent_policies(agent_user_id=4)
    assert query(fake) == {"agent_user_id": "4"}
    client.get_agent_policy(4, folder_id=2)
    assert path(fake) == "/api/get-agent-policy.php" and query(fake) == {"agent_user_id": "4", "folder_id": "2"}
    client.set_agent_policy(4, "propose", folder_id=2, max_proposals_per_hour=10, allow_public_share=False)
    assert fake.json_body() == {"agent_user_id": 4, "level": "propose", "folder_id": 2,
                                "max_proposals_per_hour": 10, "allow_public_share": False}


def test_proposals(fake, client):
    client.create_proposal(3, "replace", 2, "new", proposed_title="T", rationale="why")
    assert fake.json_body() == {"document_id": 3, "proposal_type": "replace", "base_version": 2,
                                "proposed_body_md": "new", "proposed_title": "T", "rationale": "why"}
    client.list_proposals(document_id=3, status="pending", include_body=True, limit=2, offset=1)
    assert query(fake)["status"] == "pending"
    client.get_proposal(7)
    assert query(fake) == {"id": "7"}
    client.accept_proposal(7, change_summary="ok", body_md="edited", title="T", expected_version=3)
    assert fake.json_body() == {"id": 7, "change_summary": "ok", "body_md": "edited", "title": "T",
                                "expected_version": 3}
    client.reject_proposal(7, review_note="no")
    assert fake.json_body() == {"id": 7, "review_note": "no"}
    client.withdraw_proposal(7)
    assert path(fake) == "/api/withdraw-proposal.php"


def test_outbox_and_webhooks(fake, client):
    client.list_outbox(since_id=4, event_type="document.created", unacked=True, limit=10)
    assert query(fake) == {"since_id": "4", "event_type": "document.created", "unacked": "true", "limit": "10"}
    client.ack_outbox(4)
    assert fake.json_body() == {"event_id": 4}
    client.list_webhooks()
    assert path(fake) == "/api/list-webhooks.php"
    client.create_webhook("https://hook.test/x", events=["document.created"], name="n", is_active=False)
    assert fake.json_body() == {"url": "https://hook.test/x", "events": ["document.created"], "name": "n",
                                "is_active": False}
    client.update_webhook(2, is_active=True)
    assert fake.json_body() == {"id": 2, "is_active": True}
    client.delete_webhook(2)
    assert path(fake) == "/api/delete-webhook.php"


def test_upload_attachment_bytes_and_path(fake, client, tmp_path):
    client.upload_attachment(3, b"\x89PNG", filename="a.png")
    assert fake.last["headers"]["Content-Type"].startswith("multipart/form-data; boundary=docs-sdk-")
    assert b'name="document_id"\r\n\r\n3' in fake.last["body"]
    assert b'filename="a.png"' in fake.last["body"] and b"Content-Type: image/png" in fake.last["body"]
    f = tmp_path / "note.txt"
    f.write_text("hello")
    client.upload_attachment(3, f)
    assert b'filename="note.txt"' in fake.last["body"] and b"hello" in fake.last["body"]
    client.upload_attachment(3, str(f), filename='we"ird\n.bin', content_type="application/x-custom")
    assert b'filename="we_ird.bin"' in fake.last["body"]
    with pytest.raises(ValueError):
        client.upload_attachment(3, b"x")


def test_attachments_listing_and_delete(fake, client):
    client.list_attachments(3)
    assert query(fake) == {"document_id": "3"}
    client.delete_attachment(5)
    assert fake.json_body() == {"id": 5}


def test_binary_downloads(fake, client):
    fake.push(200, b"PNGDATA", headers={
        "content-type": "image/png",
        "Content-Disposition": "inline; filename=\"fallback.png\"; filename*=UTF-8''r%C3%A9sum%C3%A9.png"})
    dl = client.download_asset(5)
    assert isinstance(dl, Download) and dl.content == b"PNGDATA" and dl.content_type == "image/png"
    assert dl.filename == "résumé.png" and query(fake) == {"id": "5"}
    fake.push(200, b"# md", headers={"Content-Type": "text/markdown",
                                     "Content-Disposition": 'attachment; filename="doc.md"'})
    dl = client.export_document(3, "md")
    assert dl.filename == "doc.md" and dl.content == b"# md"
    assert query(fake) == {"document_id": "3", "format": "md"}
    fake.push(200, b"x")
    dl = client.export_document(3, "docx")
    assert dl.filename is None and dl.content_type == "application/octet-stream"


def test_binary_error_raises(fake, client):
    fake.push(409, err("document.trashed"))
    with pytest.raises(DocsApiError) as e:
        client.export_document(3)
    assert e.value.code == "document.trashed"


def test_shares(fake, client):
    client.share_document(3, expires_in_hours=24)
    assert fake.json_body() == {"document_id": 3, "expires_in_hours": 24}
    client.revoke_share(3)
    assert path(fake) == "/api/revoke-share.php"
    client.list_shares()
    assert path(fake) == "/api/list-shares.php"


# ------------------------------------------------------------------ companion bridge


def test_companion_bridge(fake, client):
    bridge = client.companion()
    assert isinstance(bridge, CompanionBridgeClient)
    bridge.health()
    assert path(fake) == "/companion-bridge/api/v1/health.php"
    assert fake.last["headers"]["Authorization"] == "Bearer dk_key"
    assert "X-API-Key" not in fake.last["headers"]
    bridge = client.companion("poll-key")
    bridge.poll(since_id=3, limit=5)
    assert path(fake) == "/companion-bridge/api/v1/poll.php" and query(fake) == {"since_id": "3", "limit": "5"}
    assert fake.last["headers"]["Authorization"] == "Bearer poll-key"
    bridge.ack([1, 2])
    assert fake.json_body() == {"ids": [1, 2]}
    bridge.reply("t1", "answer", in_reply_to_id=4, metadata={"k": 1})
    assert fake.json_body() == {"thread_id": "t1", "body": "answer", "in_reply_to_id": 4, "metadata": {"k": 1}}
    bridge.list_threads()
    assert path(fake) == "/companion-bridge/api/v1/threads.php"
    bridge.create_thread("Title")
    assert fake.json_body() == {"title": "Title"}
    bridge.list_messages("t1", after_id=2, limit=9)
    assert query(fake) == {"thread_id": "t1", "after_id": "2", "limit": "9"}
    bridge.send_message("hello", thread_id="t1", context={"document_id": 3})
    assert fake.json_body() == {"body": "hello", "thread_id": "t1", "context": {"document_id": 3}}


def test_companion_without_key_sends_no_auth(fake):
    CompanionBridgeClient("https://docs.test", transport=fake).health()
    assert "Authorization" not in fake.last["headers"]
