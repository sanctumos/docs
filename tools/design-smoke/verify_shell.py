#!/usr/bin/env python3
"""Design smoke for the Docs admin shell, Settings and the 4 Sanctum skins (P5-1) — VISUAL-SPEC §2–4, §9, §13.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_shell.py

* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* Seeds a temp SQLite DB: bootstrap admin (tools/bootstrap-admin.php), nested folders, documents, one trashed
  document, one share link and one pending agent proposal.
* Viewports 390x844 and 1280x800 (1440x900 belongs to P5-2's Contents column).
* Checks: login is not 5xx; sign-in works; nav labels are exactly Docs · Proposals · Agents · Settings plus the
  Search ⌘K button; html[data-skin-comp]/[data-bs-theme] per skin (via ?preview_skin= and via a saved skin);
  body[data-doc-overlay] open-count on #cmdk-modal and the mobile Menu sheet; no companion bubble by default;
  0px horizontal overflow on login, home, folder page and Settings in every skin at both widths; only same-origin
  requests (self-hosted fonts); no console errors; /share.php still has no data-skin-comp and loads no skin CSS/fonts.
* Screenshots: build/design-smoke/login.png, home-{skin}-desktop.png, home-hey-mobile.png, settings-hey-desktop.png.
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
import urllib.parse
import urllib.request
from pathlib import Path

from playwright.sync_api import Page, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT = ROOT / "build" / "design-smoke"
SKINS = ["hey", "ledger", "brutalist", "obsidian"]
DESKTOP = {"width": 1280, "height": 800}
MOBILE = {"width": 390, "height": 844}
ADMIN_USER = "mark"
ADMIN_PASS = "smoke-pass-123456"

SEED_PHP = r"""
require $argv[1] . '/public/includes/sharing.php';
require_once $argv[1] . '/public/includes/proposals.php';
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$agent = docsGetUserById(docsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$unfiled = docsEnsureUnfiledFolder($db);
$handbook = docsCreateFolder(['name' => 'Handbook'], $db);
$ops = docsCreateFolder(['name' => 'Operations and on-call procedures for the whole platform team', 'parent_id' => $handbook['id']], $db);
docsCreateFolder(['name' => 'Archive'], $db);
$long = docsCreateDocument(['title' => 'Incident response runbook with an intentionally very long title that must wrap or ellipsize cleanly', 'body_md' => "# Overview\n\nPage the primary on-call.\n\n## Paging\n\n| Who | When |\n| --- | --- |\n| Primary | Always |\n", 'folder_id' => $ops['id']], $admin['id'], $db);
$guide = docsCreateDocument(['title' => 'Style guide', 'body_md' => "Short body with `code` and a [link](https://example.com).", 'folder_id' => $handbook['id']], $admin['id'], $db);
docsCreateDocument(['title' => 'Scratch note', 'body_md' => 'Unfiled thoughts.', 'folder_id' => $unfiled['id']], $admin['id'], $db);
docsUpdateDocument($guide['id'], ['body_md' => "Edited by the agent.", 'expected_version' => 1], $agent['id'], $db);
$old = docsCreateDocument(['title' => 'Old draft', 'body_md' => 'To be trashed.', 'folder_id' => $handbook['id']], $admin['id'], $db);
docsTrashDocument($old['id'], $db, $admin['id']);
$share = docsEnableShare($db, $admin, $long['id']);
docsSubmitProposal($agent, ['document_id' => $long['id'], 'proposal_type' => 'replace', 'base_version' => 1, 'proposed_body_md' => "# Overview\n\nPage the primary on-call first.\n", 'rationale' => 'Clarify paging order'], $db);
echo json_encode(['token' => $share['share_token'], 'folder' => $ops['id'], 'doc' => $long['id']]);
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


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="docs-shell-smoke-"))
    env = dict(os.environ, DOCS_DB_PATH=str(tmp / "docs.db"), DOCS_ASSET_STORAGE_DIR=str(tmp / "assets"))
    env.pop("DOCS_COMPANION_ENABLED", None)
    server = None
    smoke = Smoke()
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        seed_file = tmp / "seed.php"
        seed_file.write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(seed_file), str(ROOT)], env))

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            ctx = browser.new_context(viewport=DESKTOP)
            page = ctx.new_page()
            console: list[str] = []
            foreign: list[str] = []
            page.on("console", lambda m: console.append(f"{m.type}: {m.text}") if m.type == "error" else None)
            page.on("pageerror", lambda e: console.append(f"pageerror: {e}"))
            page.on("request", lambda r: foreign.append(r.url) if not r.url.startswith(base) and not r.url.startswith("data:") else None)

            # ---- login (signed out): not 5xx, site default skin, no overflow
            for vp, name in ((MOBILE, "mobile"), (DESKTOP, "desktop")):
                page.set_viewport_size(vp)
                r = page.goto(base + "/admin/login.php")
                smoke.check(r is not None and r.status < 500, f"login {name} status {r.status if r else None}")
                smoke.check(page.get_attribute("html", "data-skin-comp") == "hey", "login carries data-skin-comp=hey")
                smoke.overflow(page, f"login {name}")
            page.screenshot(path=str(OUT / "login.png"), full_page=True)

            r = page.goto(base + "/admin/index.php")
            smoke.check("/admin/login.php" in page.url, "unauthenticated /admin/index.php redirects to login")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.url.endswith("/admin/index.php"), f"sign-in lands on home ({page.url})")

            # ---- chrome on the home page (desktop)
            smoke.check(page.inner_text("h1.page-header__title").strip() == "Docs", "home h1 is Docs")
            keys = page.eval_on_selector_all(".doc-navbar__nav [data-nav]", "els => els.map(e => e.dataset.nav)")
            smoke.check(keys == ["docs", "proposals", "agents", "settings"], f"nav keys {keys}")
            texts = page.eval_on_selector_all(".doc-navbar__nav [data-nav]", "els => els.map(e => e.innerText.replace(/\\s+/g, ' ').trim())")
            smoke.check(texts[:3] == ["Docs", "Proposals 1", "Agents"] and texts[3].endswith("Settings"), f"nav labels {texts}")
            smoke.check(page.locator("#doc-search-btn").inner_text().replace("\n", " ").strip() == "Search ⌘K", "Search ⌘K button")
            smoke.check(page.locator("#cmdk-modal").count() == 1, "#cmdk-modal exists")
            smoke.check(page.locator(".doc-companion-bubble").count() == 0, "no companion bubble by default")
            smoke.check(page.get_attribute("body", "data-doc-mode") == "none", "home data-doc-mode=none")
            ctx_json = json.loads(page.get_attribute("main#doc-main", "data-companion-context") or "{}")
            smoke.check(sorted(ctx_json) == sorted(["page", "doc_id", "doc_version", "folder_path", "mode", "focused_proposal_id"]), f"context keys {sorted(ctx_json)}")
            smoke.check(page.locator("section#doc-recent").count() == 1 and page.locator("section#doc-trash").count() == 1, "recent + trash sections")
            smoke.check(page.locator("nav#doc-rail a[data-nav=home]").count() == 1, "rail home link")
            smoke.check(page.locator("nav#doc-rail").inner_text().find("Trash") < 0, "no Trash in the rail")

            # overlay open-count with a real Bootstrap modal
            smoke.check(page.get_attribute("body", "data-doc-overlay") == "closed", "overlay closed at rest")
            page.click("#doc-search-btn")
            page.wait_for_selector("#cmdk-modal.show")
            page.wait_for_function("document.body.dataset.docOverlay === 'open'")
            page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)
            page.keyboard.press("Escape")
            page.wait_for_function("document.body.dataset.docOverlay === 'closed'")
            page.wait_for_function("!document.querySelector('.modal-backdrop')")
            page.keyboard.press("Control+k")
            page.wait_for_function("document.body.dataset.docOverlay === 'open'")
            page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)
            page.keyboard.press("Escape")
            page.wait_for_function("document.body.dataset.docOverlay === 'closed'")

            # ---- every skin via ?preview_skin= at both widths: home, folder page, settings
            for skin in SKINS:
                for vp, name in ((DESKTOP, "desktop"), (MOBILE, "mobile")):
                    page.set_viewport_size(vp)
                    for path in ("/admin/index.php", f"/admin/index.php?folder={seed['folder']}", "/admin/settings.php", "/admin/settings.php?tab=share", "/admin/settings.php?tab=webhooks"):
                        sep = "&" if "?" in path else "?"
                        r = page.goto(f"{base}{path}{sep}preview_skin={skin}")
                        smoke.check(r is not None and r.status == 200, f"{skin} {name} {path} status")
                        smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"{skin} {path} data-skin-comp")
                        smoke.check(page.get_attribute("html", "data-bs-theme") == ("dark" if skin == "obsidian" else "light"), f"{skin} data-bs-theme")
                        smoke.overflow(page, f"{skin} {name} {path}")
                    if name == "desktop":
                        page.goto(f"{base}/admin/index.php?preview_skin={skin}")
                        page.screenshot(path=str(OUT / f"home-{skin}-desktop.png"), full_page=True)
                    elif skin == "hey":
                        # Extra review shots (not gated): folder page + Settings tabs on mobile.
                        page.goto(f"{base}/admin/index.php?folder={seed['folder']}")
                        page.screenshot(path=str(OUT / "folder-hey-mobile.png"), full_page=True)
                        for tab in ("appearance", "share", "webhooks"):
                            page.goto(f"{base}/admin/settings.php?tab={tab}")
                            page.screenshot(path=str(OUT / f"settings-{tab}-hey-mobile.png"), full_page=True)

            # ---- mobile chrome (hey): 48px header, bottom bar, Menu sheet with skin + Sign out
            page.set_viewport_size(MOBILE)
            page.goto(base + "/admin/index.php")
            nav_h = page.evaluate("document.querySelector('.doc-navbar').getBoundingClientRect().height")
            smoke.check(abs(nav_h - 48) <= 1, f"mobile header 48px (got {nav_h})")
            smoke.check(page.locator(".doc-navbar__nav").is_hidden(), "mobile hides top nav items")
            bb = page.eval_on_selector_all("nav#doc-bottom-bar [data-bb]", "els => els.map(e => e.dataset.bb)")
            smoke.check(bb == ["back", "search", "new", "menu"], f"bottom bar items {bb}")
            smoke.check(page.get_attribute("nav#doc-bottom-bar [data-bb=back]", "aria-disabled") == "true", "Back disabled on home")
            page.screenshot(path=str(OUT / "home-hey-mobile.png"), full_page=False)
            page.click("nav#doc-bottom-bar [data-bb=menu]")
            page.wait_for_selector("#doc-menu-sheet.show")
            page.wait_for_function("document.body.dataset.docOverlay === 'open'")
            sheet = page.inner_text("#doc-menu-sheet")
            smoke.check("HEY Bold" in sheet and "Sign out" in sheet, "Menu sheet has skin name + Sign out")
            smoke.overflow(page, "mobile menu open")
            page.click("#doc-menu-sheet [data-open-rail]")
            page.wait_for_selector("#doc-rail-sheet.show")
            page.wait_for_function("document.body.dataset.docOverlay === 'open'")
            smoke.overflow(page, "mobile rail sheet open")
            page.keyboard.press("Escape")
            page.wait_for_function("document.body.dataset.docOverlay === 'closed'")

            # ---- Settings Appearance: save a skin, it sticks without preview; then restore the default
            page.set_viewport_size(DESKTOP)
            page.goto(base + "/admin/settings.php")
            tabs = page.eval_on_selector_all(".doc-settings-tabs .nav-link", "els => els.map(e => e.textContent.trim())")
            smoke.check(tabs == ["Appearance", "Share Links", "Webhooks"], f"settings tabs {tabs}")
            smoke.check(page.locator("[data-skin-card]").count() == 4, "4 skin cards")
            page.screenshot(path=str(OUT / "settings-hey-desktop.png"), full_page=True)
            page.check("[data-skin-card=ledger] input[type=radio]")
            page.click("#settings-appearance button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.get_attribute("html", "data-skin-comp") == "ledger", "saved skin applies (ledger)")
            page.goto(base + "/admin/index.php")
            smoke.check(page.get_attribute("html", "data-skin-comp") == "ledger", "saved skin persists on home")
            page.goto(base + "/admin/settings.php")
            page.check("#skin-default")
            page.click("#settings-appearance button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.get_attribute("html", "data-skin-comp") == "hey", "back to site default")

            # ---- share page stays skinless
            share_reqs: list[str] = []
            page.on("request", lambda r: share_reqs.append(r.url))
            r = page.goto(f"{base}/share.php?token={seed['token']}")
            smoke.check(r is not None and r.status == 200, "share page 200")
            smoke.check(page.get_attribute("html", "data-skin-comp") is None, "/share.php has no data-skin-comp")
            smoke.check(not any("/assets/skins/" in u or "/assets/fonts/" in u or "/assets/css/docs.css" in u for u in share_reqs), f"share loads no skin css/fonts: {share_reqs}")
            smoke.check(page.locator(".doc-companion-bubble, #doc-bottom-bar, .doc-navbar").count() == 0, "share has no admin chrome")

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            smoke.check(console == [], f"console errors: {console[:5]}")
            browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    shots = ["login.png", *[f"home-{s}-desktop.png" for s in SKINS], "home-hey-mobile.png", "settings-hey-desktop.png"]
    missing = [s for s in shots if not (OUT / s).is_file()]
    smoke.check(missing == [], f"missing screenshots {missing}")
    print(f"\n{smoke.checks} checks, {len(smoke.failures)} failed")
    for s in shots:
        print("  screenshot:", OUT / s)
    if smoke.failures:
        print("FAIL")
        return 1
    print("PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
