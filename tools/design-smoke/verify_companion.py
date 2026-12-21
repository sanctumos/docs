#!/usr/bin/env python3
"""Companion pull-bridge smoke (P5-4) — VISUAL-SPEC §7.4, §12. DOCS_COMPANION_ENABLED=1, name from DOCS_COMPANION_NAME.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_companion.py

php -S child; the "companion" side is this script polling /companion-bridge/api/v1/* with the poll key.
Checks: bubble labelled "Ask Zephyr" (no hard-coded name); bubble opens the drawer on the companion tab with the chat
mounted; Send enqueues a message whose context has exactly the six §2.3 keys and no document content; a reply with
`metadata.proposal_id` renders "± Patch sent to Proposals → Review"; /admin/companion.php is a 760px column with no
bubble; no key plaintext in the DOM; same-origin only; no console errors.
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

from playwright.sync_api import sync_playwright

sys.path.insert(0, str(Path(__file__).resolve().parent))
from verify_shell import ADMIN_PASS, ADMIN_USER, DESKTOP, OUT, PUBLIC, ROOT, Smoke, free_port, php, wait_for  # noqa: E402

POLL = "smoke-poll-key"
SEED = r"""
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$unfiled = docsEnsureUnfiledFolder($db);
$d = docsCreateDocument(['title' => 'Runbook', 'body_md' => "TOP SECRET BODY\n", 'folder_id' => $unfiled['id']], $admin['id'], $db);
echo json_encode(['doc' => $d['id']]);
"""


def bridge(base: str, method: str, ep: str, body: dict | None = None) -> dict:
    req = urllib.request.Request(f"{base}/companion-bridge/api/v1/{ep}.php", method=method,
                                 data=json.dumps(body).encode() if body is not None else None,
                                 headers={"Authorization": f"Bearer {POLL}", "Content-Type": "application/json"})
    with urllib.request.urlopen(req, timeout=5) as r:
        return json.loads(r.read().decode())


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="docs-companion-smoke-"))
    env = dict(os.environ, DOCS_DB_PATH=str(tmp / "docs.db"), DOCS_ASSET_STORAGE_DIR=str(tmp / "assets"),
               DOCS_COMPANION_ENABLED="1", DOCS_COMPANION_NAME="Zephyr", DOCS_COMPANION_POLL_KEY=POLL,
               DOCS_COMPANION_DB_PATH=str(tmp / "companion.db"))
    server = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\nrequire '" + str(ROOT) + "/public/includes/documents.php';\nrequire '" + str(ROOT) + "/public/includes/skin.php';\n" + SEED)
        seed = json.loads(php([str(seed_file)], env))
        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            page = browser.new_context(viewport=DESKTOP).new_page()
            console: list[str] = []
            foreign: list[str] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on("request", lambda r: foreign.append(r.url) if not r.url.startswith(base) and not r.url.startswith("data:") else None)

            page.goto(base + "/admin/login.php")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")

            page.goto(f"{base}/admin/doc.php?id={seed['doc']}")
            page.wait_for_load_state("networkidle")
            bubble = page.locator(".doc-companion-bubble")
            smoke.check(bubble.count() == 1 and bubble.get_attribute("aria-label") == "Ask Zephyr", "bubble labelled from config")
            bubble.click()
            page.wait_for_selector("#doc-drawer.show")
            smoke.check(page.get_attribute("#doc-drawer", "data-drawer-tab") == "companion", "bubble opens the companion tab")
            smoke.check(page.locator('#doc-drawer [data-tab="companion"]').inner_text().strip() == "Zephyr", "tab label is the configured name")
            page.wait_for_selector("#doc-panel-companion .companion-shell")
            tabs = page.eval_on_selector_all('#doc-drawer [role="tab"]', "els => els.map(e => e.dataset.tab)")
            smoke.check(tabs == ["comments", "history", "companion"], f"still exactly three tabs {tabs}")

            page.fill("#doc-panel-companion textarea", "Tighten the intro")
            page.click("#doc-panel-companion button[type=submit]")
            page.wait_for_selector("#doc-panel-companion .companion-msg--user")
            poll = bridge(base, "GET", "poll")["data"]["messages"]
            smoke.check(len(poll) == 1, f"one pending message polled ({len(poll)})")
            item = poll[0]
            smoke.check(list(item["context"]) == ["page", "doc_id", "doc_version", "folder_path", "mode", "focused_proposal_id"], f"context keys {list(item['context'])}")
            smoke.check(item["context"]["doc_id"] == seed["doc"], "context carries doc_id")
            smoke.check("TOP SECRET BODY" not in json.dumps(item), "no document content in the handoff")
            bridge(base, "POST", "ack", {"ids": [item["message_id"]]})
            bridge(base, "POST", "reply", {"thread_id": item["thread_id"], "in_reply_to_id": item["message_id"],
                                           "body": "I proposed a tighter intro.", "metadata": {"proposal_id": 1}})
            page.wait_for_selector("#doc-panel-companion a.companion-msg-chip", timeout=15000)
            smoke.check("Patch sent to Proposals" in page.inner_text("#doc-panel-companion a.companion-msg-chip"), "reply shows ± Patch sent to Proposals → Review")
            smoke.check(item["api_key"] not in page.content(), "no key plaintext in the DOM")
            page.screenshot(path=str(OUT / "companion-drawer.png"))

            page.goto(f"{base}/admin/companion.php")
            page.wait_for_selector("#doc-companion-app .companion-shell")
            smoke.check(page.locator(".doc-companion-bubble, #doc-bottom-bar").count() == 0, "page has no bubble or bottom bar")
            smoke.check("Ask Zephyr" in page.title(), f"title {page.title()}")
            w = page.eval_on_selector(".companion-shell--page", "e => e.getBoundingClientRect().width")
            smoke.check(w <= 760.5, f"page column <= 760px ({w})")
            page.wait_for_selector("#doc-companion-app .companion-msg--assistant")
            page.screenshot(path=str(OUT / "companion-page.png"))

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            smoke.check(console == [], f"console errors: {console[:5]}")
            browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)
    print(f"\n{smoke.checks} checks, {len(smoke.failures)} failed")
    print("FAIL" if smoke.failures else "PASS")
    return 1 if smoke.failures else 0


if __name__ == "__main__":
    sys.exit(main())
