"""Unit tests for the Docs SMCP plugin (mocked transport)."""

from __future__ import annotations

import base64
import json
import subprocess
import sys
from pathlib import Path
from urllib.parse import parse_qs, urlparse

import pytest

from smcp_plugin.docs import plugin, tool_profiles
from smcp_plugin.docs.plugin import ToolError, call_tool, describe, get_tools

REPO_ROOT = Path(__file__).resolve().parents[2]


def err(code, message="boom", details=None, **extra):
    return {"success": False, "error": message,
            "error_object": {"code": code, "message": message, "details": details or {}}, **extra}


def path(fake):
    return urlparse(fake.last["url"]).path


def query(fake):
    return {k: v[0] for k, v in parse_qs(urlparse(fake.last["url"]).query).items()}


def names(profile):
    return {t["name"] for t in get_tools(profile)}


# ------------------------------------------------------------------ profiles


def test_profile_hierarchy():
    p = tool_profiles.PROFILES
    assert p["docs_reader"] < p["docs_proposer"] < p["docs_admin"]
    assert p["companion_docs"] > p["docs_proposer"] and p["companion_docs"] < p["docs_admin"]
    assert tool_profiles.DEFAULT_PROFILE == "docs_proposer"
    assert set(tool_profiles.POLICY_LEVEL_PROFILE.values()) == set(tool_profiles.PRIVILEGE_CHAIN)


def test_every_tool_is_in_a_profile_and_vice_versa():
    table = {t.full_name for t in plugin.TOOLS}
    in_profiles = set().union(*tool_profiles.PROFILES.values())
    assert table == in_profiles
    assert len(table) == len(plugin.TOOLS)


def test_reader_has_no_write_tools():
    reader = names("docs_reader")
    assert "docs__search" in reader and "docs__get-document" in reader
    for banned in ("create-document", "update-document", "create-proposal", "accept-proposal", "create-comment"):
        assert "docs__" + banned not in reader
    assert "docs__create-proposal" in names("docs_proposer")
    assert "docs__update-document" not in names("docs_proposer")
    assert "docs__accept-proposal" in names("docs_admin")


def test_every_tool_maps_to_a_client_method():
    from docs_sdk import DocsClient
    for t in plugin.TOOLS:
        if t.handler or t.name in ("export-document", "download-asset"):
            continue
        assert hasattr(DocsClient, t.method or t.name.replace("-", "_")), t.name


def test_normalize_and_allowed():
    assert tool_profiles.normalize_profile(None) == "docs_proposer"
    assert tool_profiles.normalize_profile(" DOCS_READER ") == "docs_reader"
    with pytest.raises(ValueError):
        tool_profiles.normalize_profile("root")
    assert tool_profiles.tool_allowed("docs__search", "docs_reader")
    assert not tool_profiles.tool_allowed("docs__update-document", "docs_reader")


def test_schemas_and_describe(monkeypatch):
    monkeypatch.delenv("DOCS_TOOL_PROFILE", raising=False)
    d = describe()
    assert d["profile"] == "docs_proposer" and d["tool_count"] == len(d["tools"])
    by = {t["name"]: t for t in get_tools("docs_admin")}
    sch = by["docs__create-proposal"]["inputSchema"]
    assert sch["required"] == ["document_id", "proposal_type", "base_version", "proposed_body_md"]
    assert sch["properties"]["proposal_type"]["enum"] == ["patch", "replace"]
    assert by["docs__create-webhook"]["inputSchema"]["properties"]["events"] == {"type": "array",
                                                                               "items": {"type": "string"}}
    assert "required" not in by["docs__health"]["inputSchema"]
    assert by["docs__search"]["inputSchema"]["properties"]["q"]["description"] == "Query"


def test_env_profile(monkeypatch):
    monkeypatch.setenv("DOCS_TOOL_PROFILE", "docs_reader")
    assert describe()["profile"] == "docs_reader"
    monkeypatch.setenv("DOCS_TOOL_PROFILE", "bogus")
    with pytest.raises(ToolError) as e:
        get_tools()
    assert e.value.error_type == "invalid_profile"


def test_manifest_matches_code():
    manifest = json.loads((REPO_ROOT / "smcp_plugin" / "docs" / "manifest.json").read_text())
    assert manifest["tool_prefix"] == "docs__" and manifest["default_profile"] == "docs_proposer"
    for prof, tools in tool_profiles.PROFILES.items():
        assert manifest["profiles"][prof] == sorted(tools)
    assert {t["name"] for t in manifest["tools"]} == names("docs_admin")
    assert manifest["requires"]["packages"] == []


# ------------------------------------------------------------------ dispatch


def test_call_success_and_prefix(fake, client):
    fake.push(200, {"success": True, "items": [], "status": "ok"})
    out = call_tool("search", {"q": "x", "limit": "5"}, profile="docs_reader", client=client)
    assert out["status"] == "success" and out["response_status"] == "ok" and out["items"] == []
    assert path(fake) == "/api/search.php" and query(fake) == {"q": "x", "limit": "5"}


def test_call_validation_errors(client):
    r = call_tool("docs__search", {}, "docs_reader", client)
    assert r["error_type"] == "invalid_arguments" and "q" in r["error"]
    r = call_tool("docs__search", {"q": "x", "bogus": 1}, "docs_reader", client)
    assert "Unknown argument" in r["error"]
    r = call_tool("docs__search", {"q": 5}, "docs_reader", client)
    assert "must be of type string" in r["error"]
    r = call_tool("docs__create-proposal", {"document_id": 1, "proposal_type": "merge", "base_version": 1,
                                            "proposed_body_md": "x"}, "docs_proposer", client)
    assert "must be one of" in r["error"]
    r = call_tool("docs__nope", {}, "docs_reader", client)
    assert r["error_type"] == "unknown_tool"
    r = call_tool("docs__search", {"q": "x"}, "nope", client)
    assert r["error_type"] == "invalid_profile"


def test_profile_gate_blocks_before_http(fake, client):
    r = call_tool("docs__update-document", {"document_id": 1, "expected_version": 1}, "docs_proposer", client)
    assert r["error_type"] == "tool_not_in_profile" and fake.calls == []


def test_coercion(fake, client):
    call_tool("docs__list-documents", {"folder_id": "3", "include_body": "yes", "limit": 2}, "docs_reader", client)
    assert query(fake) == {"folder_id": "3", "include_body": "true", "limit": "2"}
    call_tool("docs__list-documents", {"include_body": "no", "folder-id": None}, "docs_reader", client)
    assert query(fake) == {"include_body": "false"}
    r = call_tool("docs__list-documents", {"include_body": "maybe"}, "docs_reader", client)
    assert "must be of type boolean" in r["error"]
    r = call_tool("docs__list-documents", {"folder_id": True}, "docs_reader", client)
    assert "must be of type integer" in r["error"]
    call_tool("docs__create-webhook", {"url": "https://h.test", "events": "document.created, document.updated"},
              "docs_admin", client)
    assert fake.json_body()["events"] == ["document.created", "document.updated"]


def test_update_document_handler(fake, client):
    call_tool("docs__update-document", {"document_id": 3, "expected_version": 2, "body_md": "x"},
              "docs_admin", client)
    assert path(fake) == "/api/update-document.php"
    assert fake.json_body() == {"id": 3, "expected_version": 2, "body_md": "x"}
    r = call_tool("docs__update-document", {"document_id": 3, "body_md": "x"}, "docs_admin", client)
    assert "expected_version" in r["error"]


def test_version_conflict_surface(fake, client):
    live = {"id": 3, "version": 8}
    fake.push(409, err("document.version_conflict", "changed", document=live, current_version=8))
    r = call_tool("docs__update-document", {"document_id": 3, "expected_version": 2}, "docs_admin", client)
    assert r["error_type"] == "version_conflict" and r["live_document"] == live
    assert r["current_version"] == 8 and r["http_status"] == 409 and "hint" in r


@pytest.mark.parametrize("status,etype", [(401, "authentication_error"), (403, "policy_denied"),
                                          (404, "not_found"), (500, "api_error"), (409, "api_error")])
def test_error_types(fake, client, status, etype):
    fake.push(status, err("x.y"))
    r = call_tool("docs__get-document", {"document_id": 1}, "docs_reader", client)
    assert r["status"] == "error" and r["error_type"] == etype and r["code"] == "x.y"


def test_rate_limited(fake, client):
    fake.push(429, err("proposal.rate_limited"), headers={"Retry-After": "30"})
    r = call_tool("docs__create-proposal", {"document_id": 1, "proposal_type": "replace", "base_version": 1,
                                            "proposed_body_md": "x"}, "docs_proposer", client)
    assert r["error_type"] == "rate_limited" and r["retry_after"] == 30


def test_os_error_is_reported(client, tmp_path):
    r = call_tool("docs__upload-attachment", {"document_id": 1, "path": str(tmp_path / "missing")},
                  "docs_admin", client)
    assert r["status"] == "error" and r["error_type"] == "invalid_arguments"


def test_upload_attachment_variants(fake, client, tmp_path):
    f = tmp_path / "a.txt"
    f.write_text("hi")
    call_tool("docs__upload-attachment", {"document_id": 1, "path": str(f)}, "docs_admin", client)
    assert b'filename="a.txt"' in fake.last["body"]
    raw = base64.b64encode(b"bytes").decode()
    call_tool("docs__upload-attachment", {"document_id": 1, "content_base64": raw, "filename": "b.bin"},
              "docs_admin", client)
    assert b"bytes" in fake.last["body"]
    r = call_tool("docs__upload-attachment", {"document_id": 1, "content_base64": raw}, "docs_admin", client)
    assert "filename is required" in r["error"]
    r = call_tool("docs__upload-attachment", {"document_id": 1, "content_base64": "!!", "filename": "x"},
                  "docs_admin", client)
    assert "not valid base64" in r["error"]
    r = call_tool("docs__upload-attachment", {"document_id": 1}, "docs_admin", client)
    assert "provide path" in r["error"]


def test_download_tools(fake, client):
    fake.push(200, "# Title\n".encode(), headers={"Content-Type": "text/markdown",
                                                 "Content-Disposition": 'attachment; filename="t.md"'})
    r = call_tool("docs__export-document", {"document_id": 1}, "docs_reader", client)
    assert r["content_text"] == "# Title\n" and r["filename"] == "t.md" and query(fake)["format"] == "md"
    fake.push(200, b"\xff\xfe", headers={"Content-Type": "text/plain"})
    r = call_tool("docs__export-document", {"document_id": 1, "format": "docx"}, "docs_reader", client)
    assert base64.b64decode(r["content_base64"]) == b"\xff\xfe" and query(fake)["format"] == "docx"
    fake.push(200, b"\x89PNG", headers={"Content-Type": "image/png"})
    r = call_tool("docs__download-asset", {"attachment_id": 4}, "docs_reader", client)
    assert r["size"] == 4 and "content_text" not in r and query(fake) == {"id": "4"}


# ------------------------------------------------------------------ configuration & CLI


def test_missing_key_is_configuration_error(monkeypatch):
    for v in plugin.API_KEY_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    r = call_tool("docs__search", {"q": "x"}, "docs_reader")
    assert r["error_type"] == "configuration_error"


def test_make_client_from_env(monkeypatch, fake):
    monkeypatch.setenv("DOCS_BASE_URL", "https://env.test/")
    monkeypatch.setenv("DOCS_API_KEY", "envkey")
    c = plugin.make_client(transport=fake)
    c.health()
    assert fake.last["url"] == "https://env.test/api/health.php" and fake.last["headers"]["X-API-Key"] == "envkey"
    for v in plugin.BASE_URL_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    assert plugin.make_client("k").base_url == plugin.DEFAULT_BASE_URL
    assert plugin.make_client(api_key="a", base_url="http://z").api_key == "a"


def test_health_needs_no_key(monkeypatch):
    for v in plugin.API_KEY_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    monkeypatch.setattr(plugin.DocsClient, "health", lambda self: {"status": "ok"})
    r = call_tool("docs__health", {}, "docs_reader")
    assert r["status"] == "success" and r["response_status"] == "ok"


def test_main_describe_and_call(capsys, monkeypatch):
    assert plugin.main(["--describe", "--profile", "docs_reader"]) == 0
    assert json.loads(capsys.readouterr().out)["profile"] == "docs_reader"
    assert plugin.main([]) == 0
    capsys.readouterr()
    assert plugin.main(["--profile", "bad", "--describe"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "invalid_profile"
    assert plugin.main(["call", "docs__search", "{not json"]) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "invalid_arguments"
    for v in plugin.API_KEY_ENV_VARS:
        monkeypatch.delenv(v, raising=False)
    assert plugin.main(["--profile", "docs_reader", "call", "docs__search", '{"q": "x"}']) == 1
    assert json.loads(capsys.readouterr().out)["error_type"] == "configuration_error"
    monkeypatch.setattr(plugin.DocsClient, "health", lambda self: {"status": "ok"})
    assert plugin.main(["call", "docs__health"]) == 0
    capsys.readouterr()
    with pytest.raises(SystemExit):
        plugin.main(["call"])


def test_module_cli_runs():
    out = subprocess.run([sys.executable, "-m", "smcp_plugin.docs.plugin", "--describe", "--profile", "docs_reader"],
                         cwd=REPO_ROOT, capture_output=True, text=True, timeout=60, check=True).stdout
    assert json.loads(out)["plugin"] == "docs"
