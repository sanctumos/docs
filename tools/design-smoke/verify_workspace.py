#!/usr/bin/env python3
"""Design smoke for the Docs document workspace (P5-2) — VISUAL-SPEC §5, §7.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_workspace.py

* Starts `php -S 127.0.0.1:<ephemeral>` as a child (docroot public/) and kills it in `finally`.
* Seeds a temp SQLite DB: admin, a ≥3-heading runbook, a second user with an active lease, one comment,
  two revisions (for History compare), and one pending proposal.
* Viewports: 390×844, 1280×800 (Split), 1440×900 (Contents column).
* Checks: View chrome; Contents column visible only at ≥1400px; Edit modes Write|Split|Preview at ≥1200 and
  Write|Preview below with ?mode=split → write; exactly 7 helper inserts; drawer tabs Comments|History|Companion;
  lease banner + Edit anyway; History compare + Restore as v{n+1}; export.md 200; 0px horizontal overflow;
  same-origin only; no console errors.
* Screenshots under build/design-smoke/workspace-*.png.
"""
from __future__ import annotations

import json
import os
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

from playwright.sync_api import Page, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT = ROOT / "build" / "design-smoke"
DESKTOP = {"width": 1280, "height": 800}
WIDE = {"width": 1440, "height": 900}
MOBILE = {"width": 390, "height": 844}
ADMIN_USER = "mark"
ADMIN_PASS = "smoke-pass-123456"

SEED_PHP = r"""
require $argv[1] . '/public/includes/sharing.php';
require_once $argv[1] . '/public/includes/proposals.php';
require_once $argv[1] . '/public/includes/comments.php';
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$agent = docsGetUserById(docsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$priya = docsCreateUser(['username' => 'priya', 'display_name' => 'Priya', 'email' => 'priya@example.invalid', 'password' => 'password-123456'], $db);
$handbook = docsCreateFolder(['name' => 'Handbook'], $db);
$ops = docsCreateFolder(['name' => 'Operations', 'parent_id' => $handbook['id']], $db);
$long = docsCreateDocument([
    'title' => 'Incident response runbook',
    'body_md' => "# Overview\n\nPage the primary on-call.\n\n## Paging\n\n| Who | When |\n| --- | --- |\n| Primary | Always |\n\n## Escalation\n\nPage the manager after 15 minutes.\n",
    'folder_id' => $ops['id'],
], $admin['id'], $db);
docsUpdateDocument($long['id'], [
    'body_md' => "# Overview\n\nPage the primary on-call first.\n\n## Paging\n\n| Who | When |\n| --- | --- |\n| Primary | Always |\n\n## Escalation\n\nPage the manager after 15 minutes.\n",
    'expected_version' => 1,
    'change_summary' => 'Clarify paging',
], $admin['id'], $db);
docsCreateComment((int)$long['id'], "Looks ready for review.\n", (int)$admin['id'], $db);
docsAcquireLease((int)$long['id'], (int)$priya['id'], false, $db);
docsSubmitProposal($agent, [
    'document_id' => $long['id'],
    'proposal_type' => 'replace',
    'base_version' => 2,
    'proposed_body_md' => "# Overview\n\nPage the primary on-call first, then backup.\n",
    'rationale' => 'Add backup',
], $db);
echo json_encode(['folder' => $ops['id'], 'doc' => $long['id'], 'version' => 2]);
"""


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def php(args: list[str], env: dict, stdin: str | None = None) -> str:
    res = subprocess.run(["php", *args], input=stdin, text=True, capture_output=True, env=env, check=False)
    if res.returncode != 0:
        raise RuntimeError(f"php {' '.join(args[:1])} failed: {res.stderr}\n{res.stdout}")
    return res.stdout


def wait_for(base: str) -> None:
    deadline = time.time() + 10
    last = ""
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(base + "/api/health.php", timeout=2) as r:
                body = json.loads(r.read().decode())
                if body.get("app") == "sanctum-docs":
                    return
        except Exception as e:  # noqa: BLE001
            last = str(e)
        time.sleep(0.1)
    raise RuntimeError("server did not start: " + last)


class Smoke:
    def __init__(self) -> None:
        self.failures: list[str] = []
        self.checks = 0

    def check(self, ok: bool, label: str) -> None:
        self.checks += 1
        if not ok:
            self.failures.append(label)
            print("  FAIL", label)

    def overflow(self, page: Page, label: str) -> None:
        sw = page.evaluate("document.documentElement.scrollWidth")
        iw = page.evaluate("window.innerWidth")
        self.check(sw <= iw, f"{label}: horizontal overflow {sw - iw}px (scrollWidth {sw} > {iw})")


def blankish(path: Path) -> bool:
    """True when the PNG is missing, tiny, or near-solid (fail-closed for review shots)."""
    try:
        from PIL import Image  # type: ignore
    except ImportError:
        return path.stat().st_size < 8_000
    im = Image.open(path).convert("RGB")
    if im.width < 200 or im.height < 200:
        return True
    colors = im.getcolors(maxcolors=64)
    return colors is not None and len(colors) <= 2


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="docs-workspace-smoke-"))
    env = dict(os.environ, DOCS_DB_PATH=str(tmp / "docs.db"), DOCS_ASSET_STORAGE_DIR=str(tmp / "assets"))
    env.pop("DOCS_COMPANION_ENABLED", None)
    server = None
    smoke = Smoke()
    try:
        php(
            [
                str(ROOT / "tools/bootstrap-admin.php"),
                f"--username={ADMIN_USER}",
                "--email=mark@example.invalid",
                f"--password={ADMIN_PASS}",
            ],
            env,
        )
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT)], env))
        doc_id = seed["doc"]

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(
            ["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)],
            env=env,
            stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL,
        )
        wait_for(base)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            page = ctx.new_page()
            console: list[str] = []
            foreign: list[str] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on(
                "request",
                lambda r: foreign.append(r.url)
                if not r.url.startswith(base) and not r.url.startswith("data:")
                else None,
            )

            # ---- sign in
            page.goto(base + "/admin/login.php")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.url.endswith("/admin/index.php"), f"sign-in lands on home ({page.url})")

            # ---- View at 1280: lease, comments, drawer, Contents as popover (not column)
            page.set_viewport_size(DESKTOP)
            r = page.goto(f"{base}/admin/doc.php?id={doc_id}")
            smoke.check(r is not None and r.status == 200, f"view 200 (got {r.status if r else None})")
            smoke.check(page.get_attribute("body", "data-doc-mode") == "view", "body data-doc-mode=view")
            smoke.check(page.locator("#doc-view").count() == 1, "#doc-view present")
            smoke.check(page.locator("#doc-lease-banner").inner_text().strip() == "Priya is editing", "lease banner")
            smoke.check(page.locator("#doc-edit-btn").inner_text().strip() == "Edit anyway", "Edit anyway")
            smoke.check(page.locator("#doc-comments-btn").is_visible(), "💬 n visible with open comments")
            smoke.check(page.locator("[data-comment-count]").inner_text().strip() == "1", "comment count 1")
            smoke.check(page.locator("#doc-contents").count() == 1, "Contents markup exists (≥3 headings)")
            smoke.check(not page.locator("#doc-contents").is_visible(), "Contents column hidden at 1280")
            smoke.check(page.locator("#doc-contents-btn").is_visible(), "Contents ▾ popover trigger at 1280")
            smoke.check(page.locator("#doc-drawer").count() == 1, "exactly one #doc-drawer")
            tabs = page.eval_on_selector_all("#doc-drawer [data-tab]", "els => els.map(e => e.dataset.tab)")
            smoke.check(tabs == ["comments", "history", "companion"], f"drawer tabs {tabs}")
            smoke.check(page.locator("#doc-share-modal").count() == 1, "Share modal markup")
            smoke.check(page.locator('a[data-menu="md"]').inner_text().strip() == "Download .md", "⋯ Download .md")
            smoke.check(
                page.locator('a[data-menu="docx"]').inner_text().strip() == "Export DOCX (one-way)",
                "⋯ Export DOCX",
            )
            smoke.check(page.locator("#cmdk-scope-all").count() == 1, "Cmd+K This folder | All docs on doc page")
            smoke.overflow(page, "view desktop 1280")
            page.screenshot(path=str(OUT / "workspace-view-hey-1280.png"), full_page=True)

            # ---- View at 1440: Contents column visible
            page.set_viewport_size(WIDE)
            page.goto(f"{base}/admin/doc.php?id={doc_id}")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("#doc-contents").is_visible(), "Contents column visible at 1440")
            smoke.check(not page.locator("#doc-contents-btn").is_visible(), "Contents ▾ hidden when column shows")
            smoke.overflow(page, "view desktop 1440")
            page.screenshot(path=str(OUT / "workspace-view-hey-1440.png"), full_page=True)

            # ---- View mobile
            page.set_viewport_size(MOBILE)
            page.goto(f"{base}/admin/doc.php?id={doc_id}")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("#doc-view").count() == 1, "view mobile has #doc-view")
            smoke.overflow(page, "view mobile")
            page.screenshot(path=str(OUT / "workspace-view-hey-mobile.png"), full_page=False)

            # ---- Edit at 1280: Write | Split | Preview, 7 helpers
            page.set_viewport_size(DESKTOP)
            page.goto(f"{base}/admin/doc.php?id={doc_id}&mode=split&force=1")
            page.wait_for_load_state("networkidle")
            page.wait_for_function("document.querySelector('#doc-editor')")
            smoke.check(page.get_attribute("body", "data-doc-mode") == "edit", "body data-doc-mode=edit")
            modes = page.eval_on_selector_all(
                ".doc-mode",
                "els => els.filter(e => !e.hidden).map(e => e.dataset.mode)",
            )
            smoke.check(modes == ["write", "split", "preview"], f"modes at 1280 {modes}")
            smoke.check(page.get_attribute("#doc-editor", "data-mode") == "split", "default mode split at 1280")
            inserts = page.eval_on_selector_all("#doc-helper-row [data-insert]", "els => els.map(e => e.dataset.insert)")
            smoke.check(
                inserts == ["heading", "bold", "italic", "link", "image", "code", "table"],
                f"helper inserts {inserts}",
            )
            helper_h = page.evaluate("document.querySelector('#doc-helper-row').getBoundingClientRect().height")
            smoke.check(helper_h <= 56, f"helper row single line height {helper_h}")
            smoke.check(page.locator("#doc-body").count() == 1, "#doc-body")
            smoke.check(page.locator("#doc-preview").count() == 1, "#doc-preview")
            smoke.check(page.locator("#doc-change-note").count() == 1, "#doc-change-note")
            smoke.overflow(page, "edit split 1280")
            page.screenshot(path=str(OUT / "workspace-edit-split-hey-1280.png"), full_page=True)

            # ---- Edit at 390: Write | Preview only; ?mode=split → write
            page.set_viewport_size(MOBILE)
            page.goto(f"{base}/admin/doc.php?id={doc_id}&mode=split&force=1")
            page.wait_for_load_state("networkidle")
            page.wait_for_function(
                "() => { const f = document.querySelector('#doc-editor'); return f && f.dataset.mode === 'write'; }"
            )
            modes_m = page.eval_on_selector_all(
                ".doc-mode",
                "els => els.filter(e => !e.hidden).map(e => e.dataset.mode)",
            )
            smoke.check(modes_m == ["write", "preview"], f"modes at 390 {modes_m}")
            smoke.check("mode=write" in page.url, f"URL rewrote split→write ({page.url})")
            smoke.check(page.locator("#doc-helper-row").is_visible(), "helper row visible in write")
            smoke.overflow(page, "edit write mobile")
            page.screenshot(path=str(OUT / "workspace-edit-write-hey-mobile.png"), full_page=False)

            # ---- Drawer open (Comments) at 1280
            page.set_viewport_size(DESKTOP)
            page.goto(f"{base}/admin/doc.php?id={doc_id}")
            page.wait_for_load_state("networkidle")
            page.click("#doc-drawer-btn")
            page.wait_for_selector("#doc-drawer.show")
            page.wait_for_function("document.body.dataset.docOverlay === 'open'")
            smoke.check(page.locator("#doc-panel-comments").is_visible(), "Comments panel open")
            smoke.check("Looks ready for review." in page.inner_text("#doc-panel-comments"), "comment body in drawer")
            smoke.check(page.locator("[data-companion-off]").count() == 1, "Companion tab says off")
            page.keyboard.press("Escape")
            page.wait_for_function("document.body.dataset.docOverlay === 'closed'")

            # ---- History compare
            page.goto(f"{base}/admin/history.php?doc={doc_id}&a=1&b=2")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator(".doc-diff").count() == 1, ".doc-diff present")
            smoke.check(page.locator("#history-restore").inner_text().strip() == "Restore as v3", "Restore as v3")
            smoke.overflow(page, "history compare")
            page.screenshot(path=str(OUT / "workspace-history-hey-1280.png"), full_page=True)

            # ---- export.md (same session cookies via page.request)
            md = page.request.get(f"{base}/admin/export.php?doc={doc_id}&format=md")
            smoke.check(md.status == 200, f"export.md request {md.status}")
            smoke.check("text/markdown" in (md.headers.get("content-type") or ""), "export.md content-type")
            smoke.check("# Overview" in md.text(), "export.md has body")

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            smoke.check(console == [], f"console errors: {console[:5]}")
            browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    shots = [
        "workspace-view-hey-1280.png",
        "workspace-view-hey-1440.png",
        "workspace-view-hey-mobile.png",
        "workspace-edit-split-hey-1280.png",
        "workspace-edit-write-hey-mobile.png",
        "workspace-history-hey-1280.png",
    ]
    missing = [s for s in shots if not (OUT / s).is_file()]
    smoke.check(missing == [], f"missing screenshots {missing}")
    for s in shots:
        p = OUT / s
        if p.is_file():
            smoke.check(not blankish(p), f"screenshot not blank: {s}")
            print("  screenshot:", p)

    print(f"\n{smoke.checks} checks, {len(smoke.failures)} failed")
    if smoke.failures:
        print("FAIL")
        return 1
    print("PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
