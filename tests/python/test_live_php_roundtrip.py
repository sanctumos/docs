"""End-to-end: the Python SDK against a real ephemeral ``php -S`` Sanctum Docs server (temp SQLite DB)."""

from __future__ import annotations

import base64
import contextlib
import json
import os
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.request
from pathlib import Path
from typing import Dict, Iterator

import pytest

from docs_sdk import (
    DocsApiError,
    DocsClient,
    DocsNotFoundError,
    DocsPolicyDeniedError,
    DocsAuthError,
    DocsVersionConflictError,
)
from smcp_plugin.docs import plugin

REPO_ROOT = Path(__file__).resolve().parents[2]
PUBLIC = REPO_ROOT / "public"
POLL_KEY = "pytest-poll-key"
PNG_1X1 = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==")

pytestmark = pytest.mark.skipif(
    shutil.which("php") is None or not (PUBLIC / "index.php").exists(),
    reason="php or the repository checkout is not available",
)

_MINT = r"""
require_once %(root)r . '/public/includes/database.php';
require_once %(root)r . '/public/includes/auth.php';
$u = docsGetDb()->query("SELECT id FROM users WHERE username = 'admin'")->fetchColumn();
$k = docsCreateApiKey((int)$u, 'pytest', []);
echo json_encode(['id' => (int)$u, 'key' => $k['api_key']]);
"""


def _free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


@contextlib.contextmanager
def php_server() -> Iterator[Dict[str, str]]:
    """Start ``php -S 127.0.0.1:<port> -t public``; ALWAYS terminate/kill it and remove the temp dir."""
    workdir = Path(tempfile.mkdtemp(prefix="sanctum-docs-pytest-"))
    env = dict(os.environ)
    env.update({
        "DOCS_DB_PATH": str(workdir / "db" / "docs.db"),
        "DOCS_COMPANION_DB_PATH": str(workdir / "db" / "companion.db"),
        "DOCS_ASSET_STORAGE_DIR": str(workdir / "assets"),
        "DOCS_COMPANION_ENABLED": "1",
        "DOCS_COMPANION_POLL_KEY": POLL_KEY,
    })
    proc = None
    log = None
    try:
        (workdir / "db").mkdir()
        subprocess.run(
            ["php", str(REPO_ROOT / "tools" / "bootstrap-admin.php"), "--username=admin",
             "--email=admin@example.test", "--password=correct-horse-battery"],
            env=env, check=True, capture_output=True, timeout=60,
        )
        minted = subprocess.run(["php", "-r", _MINT % {"root": str(REPO_ROOT)}], env=env, check=True,
                                capture_output=True, timeout=60, text=True)
        info = json.loads(minted.stdout.strip().splitlines()[-1])
        port = _free_port()
        log = open(workdir / "php-server.log", "wb")
        proc = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                stdout=log, stderr=subprocess.STDOUT)
        base = f"http://127.0.0.1:{port}"
        deadline = time.time() + 20
        while time.time() < deadline:
            if proc.poll() is not None:
                raise RuntimeError("php -S exited early: " + (workdir / "php-server.log").read_text())
            try:
                with urllib.request.urlopen(base + "/api/health.php", timeout=1):
                    break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError("php -S did not become ready")
        yield {"base_url": base, "admin_key": info["key"], "admin_id": str(info["id"])}
    finally:
        if proc is not None:
            proc.terminate()
            try:
                proc.wait(timeout=5)
            except subprocess.TimeoutExpired:
                proc.kill()
                proc.wait(timeout=5)
        if log is not None:
            log.close()
        shutil.rmtree(workdir, ignore_errors=True)


@pytest.fixture(scope="module")
def server() -> Iterator[Dict[str, str]]:
    with php_server() as s:
        yield s


@pytest.fixture(scope="module")
def admin(server) -> DocsClient:
    return DocsClient(server["base_url"], server["admin_key"])


@pytest.fixture(scope="module")
def agent(server, admin) -> DocsClient:
    user = admin.create_user("agent-one", "agent1@example.test", role="member", account_type="agent")["user"]
    key = admin.create_api_key("agent key", user_id=user["id"])["api_key"]["api_key"]
    client = DocsClient(server["base_url"], key)
    client.agent_user_id = user["id"]  # type: ignore[attr-defined]
    return client


def test_health_and_auth(server, admin):
    assert admin.health()["status"] == "ok"
    with pytest.raises(DocsAuthError):
        DocsClient(server["base_url"], "dk_bad").list_folders()


def test_document_lifecycle_and_conflict(admin):
    folder = admin.create_folder("Specs")["folder"]
    doc = admin.create_document("Ledger", "# Ledger\n", folder_id=folder["id"])["document"]
    assert doc["version"] == 1
    got = admin.get_document_by_slug(folder["id"], doc["slug"])["document"]
    assert got["id"] == doc["id"]
    v2 = admin.update_document(doc["id"], 1, body_md="# Ledger\nline two\n")["document"]
    assert v2["version"] == 2
    with pytest.raises(DocsVersionConflictError) as exc:
        admin.update_document(doc["id"], 1, body_md="stale")
    assert exc.value.current_version == 2 and exc.value.live_document["id"] == doc["id"]
    assert admin.append_document(doc["id"], "appended")["document"]["version"] == 3
    assert admin.diff_revisions(doc["id"], 1, 2)["success"]
    assert admin.get_revision(doc["id"], 1)["revision"]["version"] == 1
    assert admin.restore_revision(doc["id"], 1)["document"]["version"] == 4
    assert [r["version"] for r in admin.list_revisions(doc["id"])["revisions"]][0] in (4, 1)
    hit = admin.search("ledger")
    assert any(i["id"] == doc["id"] for i in hit["items"])
    assert admin.export_document(doc["id"], "md").content.startswith(b"#")
    assert admin.render_markdown("# Hi")["html"]
    lease = admin.acquire_lease(doc["id"])["lease"]
    assert lease["active"]
    admin.renew_lease(doc["id"])
    assert not admin.release_lease(doc["id"])["lease"]["active"]
    c = admin.create_comment(doc["id"], "looks good")["comment"]
    admin.resolve_comment(c["id"])
    assert admin.list_comments(doc["id"], include_resolved=True)["success"]
    admin.delete_comment(c["id"])
    up = admin.upload_attachment(doc["id"], PNG_1X1, filename="x.png")
    assert admin.list_attachments(doc["id"])["success"] and up["success"]
    assert admin.share_document(doc["id"])["success"]
    assert admin.list_shares()["success"]
    assert admin.revoke_share(doc["id"])["success"]
    admin.delete_document(doc["id"])
    with pytest.raises(DocsNotFoundError):
        admin.get_document(doc["id"])
    assert admin.restore_document(doc["id"])["document"]["id"] == doc["id"]
    assert admin.list_outbox(limit=5)["events"]
    assert admin.list_audit_logs(limit=3)["success"]


def test_agent_policy_and_proposal_flow(admin, agent):
    doc = admin.create_document("Policy doc", "base\n")["document"]
    aid = agent.agent_user_id  # type: ignore[attr-defined]
    # default level is propose: can propose and comment, cannot write canonically
    with pytest.raises(DocsPolicyDeniedError):
        agent.update_document(doc["id"], 1, body_md="nope")
    prop = agent.create_proposal(doc["id"], "replace", 1, "proposed\n", rationale="better")["proposal"]
    assert prop["status"] == "pending"
    with pytest.raises(DocsPolicyDeniedError):
        agent.accept_proposal(prop["id"])
    assert any(p["id"] == prop["id"] for p in admin.list_proposals(status="pending")["proposals"])
    accepted = admin.accept_proposal(prop["id"])
    assert accepted["document"]["version"] == 2
    p2 = agent.create_proposal(doc["id"], "replace", 2, "second\n")["proposal"]
    assert agent.withdraw_proposal(p2["id"])["proposal"]["status"] == "withdrawn"
    p3 = agent.create_proposal(doc["id"], "replace", 2, "third\n")["proposal"]
    assert admin.reject_proposal(p3["id"], review_note="no")["proposal"]["status"] == "rejected"
    # read_only blocks proposals
    admin.set_agent_policy(aid, "read_only")
    assert admin.get_agent_policy(aid)["effective_level"] == "read_only"
    with pytest.raises(DocsPolicyDeniedError):
        agent.create_proposal(doc["id"], "replace", 2, "x\n")
    assert admin.list_agent_policies(agent_user_id=aid)["policies"]
    admin.set_agent_policy(aid, "propose")


def test_webhooks_and_outbox_ack(admin):
    wh = admin.create_webhook("https://hooks.example.test/x", events=["document.created"])["webhook"]
    assert admin.list_webhooks()["webhooks"]
    admin.update_webhook(wh["id"], is_active=False)
    assert admin.delete_webhook(wh["id"])["deleted"] is True
    ev = admin.list_outbox(limit=1)["events"][0]
    assert admin.ack_outbox(ev["id"])["event"]["id"] == ev["id"]


def test_plugin_against_live_server(server, agent):
    out = plugin.call_tool("docs__list-documents", {"limit": 5}, "docs_reader", client=agent)
    assert out["status"] == "success"
    denied = plugin.call_tool("docs__create-document", {"title": "x"}, "docs_admin", client=agent)
    assert denied["error_type"] == "policy_denied"


def test_companion_bridge_roundtrip(server, admin):
    bridge = admin.companion(POLL_KEY)
    assert bridge.health()["db_ok"] is True
    polled = bridge.poll(since_id=0)
    assert "messages" in polled
    with pytest.raises(DocsApiError):
        admin.companion("wrong").poll()
