#!/usr/bin/env python3
"""Sanctum Docs — release smoke (P6-2): full-app 4-skin Python Playwright E2E + visual smoke. One entrypoint.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify.py [--matrix-only | --helpers-only]

Phase 1 — focused helpers (each is self-contained: its own temp DB, its own `php -S` child killed in `finally`):
  verify_shell.py · verify_workspace.py · verify_proposals.py · verify_share.py · verify_companion.py
  They are run as child processes; their check counts are summed and any failure fails this script.

Phase 2 — the release matrix (this file): skins hey / ledger / brutalist / obsidian × 1280×800 and 390×844.
  * Starts `php -S 127.0.0.1:<free port> -t public` as a child and kills it in `finally` (no listener is left behind).
  * Seeds a temp SQLite DB: admin, an agent with a folder policy, nested folders, a ≥3-heading runbook with two
    revisions and an open comment, a pending proposal, a pre-shared doc and an unshared doc for the Share flow.
  * Companion is ON (DOCS_COMPANION_ENABLED=1, name "Zephyr").
  * Each skin is applied as the *site default* through Settings (so the sign-in page carries it too); each viewport
    then signs in from a fresh browser context and walks: Login · Home · Search (⌘K / bottom-bar Search → Enter opens
    the doc) · View (+ bubble "Ask Zephyr") · Drawer Comments | History | Zephyr · Edit Write|Split|Preview (Split only
    ≥1200px; ?mode=split → write on mobile) · History compare · Proposals inbox · Agents policies · Settings ·
    Share → Create link → public /share.php (skinless) → Turn off · /admin/companion.php.
  * Every surface: HTTP 200, html[data-skin-comp] + [data-bs-theme] for the skin, non-empty body text, 0px horizontal
    overflow, no console errors / page errors, same-origin requests only, and a non-blank screenshot.
  * Once: per-user skin switch from Settings → Your skin (applies + persists, then back to the site default),
    export .md download, Sign out.
  * Docs has no Import UI; the matrix asserts there is no "Import" control on Home or Settings.

Screenshots: build/design-smoke/{surface}-{skin}-{desktop|mobile}.png (plus the helpers' own shots).
Exit 0 only when every check in both phases passed. Visual review (E) is a human gate and is NOT asserted here.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
from pathlib import Path

from playwright.sync_api import BrowserContext, Page, sync_playwright

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
from verify_shell import ADMIN_PASS, ADMIN_USER, OUT, PUBLIC, ROOT, Smoke, free_port, php, wait_for  # noqa: E402
from verify_workspace import blankish  # noqa: E402

SKINS = ["hey", "ledger", "brutalist", "obsidian"]
VIEWPORTS = {"desktop": {"width": 1280, "height": 800}, "mobile": {"width": 390, "height": 844}}
HELPERS = ["verify_shell.py", "verify_workspace.py", "verify_proposals.py", "verify_share.py", "verify_companion.py"]
COMPANION = "Zephyr"
POLL_KEY = "smoke-poll-key"

SEED_PHP = r"""
require $argv[1] . '/public/includes/sharing.php';
require_once $argv[1] . '/public/includes/proposals.php';
require_once $argv[1] . '/public/includes/comments.php';
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = docsGetUserById(docsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db)['id'], $db);
$handbook = docsCreateFolder(['name' => 'Handbook'], $db);
$ops = docsCreateFolder(['name' => 'Operations', 'parent_id' => $handbook['id']], $db);
$v1 = "# Overview\n\nPage the primary on-call.\n\n## Paging\n\n| Who | When |\n| --- | --- |\n| Primary | Always |\n\n## Escalation\n\nPage the manager after 15 minutes.\n";
$runbook = docsCreateDocument(['title' => 'Incident response runbook', 'body_md' => $v1, 'folder_id' => $ops['id']], $admin['id'], $db);
docsUpdateDocument($runbook['id'], ['body_md' => str_replace('primary on-call.', 'primary on-call first.', $v1),
    'expected_version' => 1, 'change_summary' => 'Clarify paging'], $admin['id'], $db);
docsCreateComment((int)$runbook['id'], "Looks ready for review.\n", (int)$admin['id'], $db);
$guide = docsCreateDocument(['title' => 'Style guide', 'body_md' => "# Style\n\nUse sentence case.\n\n- Short\n- Plain\n", 'folder_id' => $handbook['id']], $admin['id'], $db);
$release = docsCreateDocument(['title' => 'Release checklist', 'folder_id' => $ops['id'],
    'body_md' => "# Release\n\n1. Tag\n2. Test\n3. Ship\n\nBudget: \$t_{ship} \\le 2h\$.\n\n```mermaid\ngraph LR\n  A[Tag] --> B[Test] --> C[Ship]\n```\n"], $admin['id'], $db);
docsSetAgentPolicy((int)$scout['id'], (int)$ops['id'], 'propose', $db);
$p = docsSubmitProposal($scout, ['document_id' => $runbook['id'], 'proposal_type' => 'replace', 'base_version' => 2,
    'proposed_body_md' => "# Overview\n\nPage the primary on-call first, then the backup.\n", 'rationale' => 'Add the backup step.'], $db);
$share = docsEnableShare($db, $admin, $guide['id']);
echo json_encode(['runbook' => $runbook['id'], 'guide' => $guide['id'], 'release' => $release['id'], 'proposal' => $p['id'],
    'scout' => $scout['id'], 'token' => $share['share_token']]);
"""


# --------------------------------------------------------------------------------------------- phase 1: helpers
def run_helpers(smoke: Smoke) -> list[tuple[str, int, int, bool]]:
    rows: list[tuple[str, int, int, bool]] = []
    env = dict(os.environ)
    env.pop("DOCS_COMPANION_ENABLED", None)
    for name in HELPERS:
        print(f"[helper] {name}")
        t0 = time.time()
        res = subprocess.run([sys.executable, str(HERE / name)], cwd=str(ROOT), env=env, capture_output=True, text=True, check=False)
        out = res.stdout + res.stderr
        m = re.search(r"(\d+) checks, (\d+) failed", out)
        if m:
            checks, failed = int(m.group(1)), int(m.group(2))
        else:  # verify_share prints one "ok"/"FAIL" line per check
            checks = len(re.findall(r"^\s+(?:ok|FAIL)\s", out, re.M))
            failed = len(re.findall(r"^\s+FAIL\s", out, re.M))
        ok = res.returncode == 0 and failed == 0 and checks > 0
        rows.append((name, checks, failed, ok))
        smoke.check(ok, f"helper {name} passed (exit {res.returncode}, {checks} checks, {failed} failed)")
        print(f"  {'PASS' if ok else 'FAIL'} — {checks} checks, {failed} failed, {time.time() - t0:.1f}s")
        if not ok:
            print("  ---- helper output (tail) ----")
            print("\n".join("  | " + line for line in out.strip().splitlines()[-40:]))
    return rows


# --------------------------------------------------------------------------------------------- phase 2: matrix
class Matrix:
    def __init__(self, smoke: Smoke, base: str) -> None:
        self.smoke = smoke
        self.base = base
        self.console: list[str] = []
        self.foreign: list[str] = []
        self.shots: list[str] = []

    def attach(self, page: Page) -> None:
        base = self.base
        page.on("console", lambda m: self.console.append(f"{page.url} {m.type}: {m.text}") if m.type == "error" else None)
        page.on("pageerror", lambda e: self.console.append(f"{page.url} pageerror: {e}"))
        page.on("request", lambda r: self.foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:") or r.url.startswith("blob:")) else None)

    def new_context(self, browser, vp: dict) -> tuple[BrowserContext, Page]:
        ctx = browser.new_context(viewport=vp)
        ctx.on("page", self.attach)
        page = ctx.new_page()
        return ctx, page

    def clean(self, label: str) -> None:
        """Fail closed on any console error / page error / third-party request since the last call."""
        self.smoke.check(self.console == [], f"{label}: console errors {self.console[:3]}")
        self.smoke.check(self.foreign == [], f"{label}: third-party requests {self.foreign[:3]}")
        self.console.clear()
        self.foreign.clear()

    def surface(self, page: Page, label: str, skin: str | None, *, min_text: int = 20) -> None:
        if skin is not None:
            self.smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"{label}: data-skin-comp={page.get_attribute('html', 'data-skin-comp')}")
            want = "dark" if skin == "obsidian" else "light"
            self.smoke.check(page.get_attribute("html", "data-bs-theme") == want, f"{label}: data-bs-theme")
        text = page.evaluate("document.body ? document.body.innerText.trim().length : 0")
        self.smoke.check(text >= min_text, f"{label}: blank page ({text} chars)")
        self.smoke.overflow(page, label)

    def goto(self, page: Page, path: str, label: str, ready: str, skin: str | None) -> None:
        r = page.goto(self.base + path)
        self.smoke.check(r is not None and r.status == 200, f"{label}: HTTP {r.status if r else None}")
        page.wait_for_load_state("networkidle")
        page.wait_for_selector(ready, timeout=10000)
        self.surface(page, label, skin)

    def shot(self, page: Page, name: str, full: bool = True) -> None:
        page.screenshot(path=str(OUT / name), full_page=full)
        self.shots.append(name)


def sign_in(m: Matrix, page: Page, skin: str, tag: str) -> None:
    m.goto(page, "/admin/login.php", f"login {skin} {tag}", "#username", skin)
    m.shot(page, f"login-{skin}-{tag}.png")
    page.fill("#username", ADMIN_USER)
    page.fill("#password", ADMIN_PASS)
    page.click("button[type=submit]")
    page.wait_for_load_state("networkidle")
    m.smoke.check(page.url.endswith("/admin/index.php"), f"login {skin} {tag}: lands on home ({page.url})")


def set_site_default(m: Matrix, page: Page, skin: str) -> None:
    page.goto(m.base + "/admin/settings.php")
    page.select_option("#default_skin_slug", skin)
    page.click("#settings-site-default button[type=submit]")
    page.wait_for_load_state("networkidle")
    m.smoke.check(page.get_attribute("html", "data-skin-comp") == skin, f"site default skin → {skin}")


def walk(m: Matrix, page: Page, seed: dict, skin: str, tag: str) -> None:
    s = m.smoke
    desktop = tag == "desktop"
    L = f"{skin} {tag}"  # noqa: N806
    doc = seed["runbook"]

    # ---- Home
    m.goto(page, "/admin/index.php", f"home {L}", "section#doc-recent", skin)
    s.check(page.locator("button, a").filter(has_text=re.compile(r"^\s*Import\b")).count() == 0, f"home {L}: no Import control")
    s.check(page.locator(".doc-companion-bubble").count() == 1, f"home {L}: companion bubble present")
    if not desktop:
        bb = page.eval_on_selector_all("nav#doc-bottom-bar [data-bb]", "els => els.map(e => e.dataset.bb)")
        s.check(bb == ["back", "search", "new", "menu"], f"home {L}: bottom bar {bb}")
    m.shot(page, f"home-{skin}-{tag}.png")
    m.clean(f"home {L}")

    # ---- Search → Enter opens the doc
    if desktop:
        page.keyboard.press("Control+k")
    else:
        page.click("nav#doc-bottom-bar [data-bb=search]")
    page.wait_for_selector("#cmdk-modal.show")
    page.wait_for_function("document.activeElement && document.activeElement.id === 'cmdk-input'", timeout=5000)
    page.keyboard.type("runbook")
    page.wait_for_selector("#cmdk-results .cmdk-option[data-doc-id]", timeout=10000)
    s.check("Incident response runbook" in page.inner_text("#cmdk-results"), f"search {L}: runbook in results")
    s.overflow(page, f"search {L}")
    m.shot(page, f"search-{skin}-{tag}.png", full=False)
    page.keyboard.press("Enter")
    page.wait_for_url(re.compile(rf"/admin/doc\.php\?id={doc}\b"), timeout=10000)
    page.wait_for_load_state("networkidle")
    m.clean(f"search {L}")

    # ---- View
    page.wait_for_selector("#doc-view")
    m.surface(page, f"view {L}", skin)
    s.check(page.get_attribute("body", "data-doc-mode") == "view", f"view {L}: data-doc-mode=view")
    s.check(page.locator("#doc-title").text_content().strip() == "Incident response runbook", f"view {L}: title")
    s.check(page.locator("#doc-view-body h2").count() >= 2, f"view {L}: rendered headings")
    s.check(page.locator("#doc-proposals-banner").count() == 1, f"view {L}: proposals banner")
    bubble = page.locator(".doc-companion-bubble")
    s.check(bubble.count() == 1 and bubble.get_attribute("aria-label") == f"Ask {COMPANION}", f"view {L}: bubble 'Ask {COMPANION}'")
    m.shot(page, f"workspace-{skin}-{tag}.png")

    # ---- Drawer: Comments | History | Zephyr
    page.click("#doc-drawer-btn")
    page.wait_for_selector("#doc-drawer.show")
    page.wait_for_function("document.body.dataset.docOverlay === 'open'")
    tabs = page.eval_on_selector_all('#doc-drawer [role="tab"]', "els => els.map(e => e.innerText.trim())")
    s.check(tabs == ["Comments", "History", COMPANION], f"drawer {L}: tabs {tabs}")
    page.wait_for_selector("#doc-panel-comments:not([hidden])")
    s.check("Looks ready for review." in page.inner_text("#doc-panel-comments"), f"drawer {L}: comment body")
    s.overflow(page, f"drawer comments {L}")
    m.shot(page, f"drawer-comments-{skin}-{tag}.png", full=False)
    page.click('#doc-drawer [role="tab"][data-tab="history"]')
    page.wait_for_selector("#doc-panel-history:not([hidden]) .doc-history__item", timeout=10000)
    s.check(page.locator("#doc-panel-history .doc-history__item").count() >= 2, f"drawer {L}: ≥2 history items")
    m.shot(page, f"drawer-history-{skin}-{tag}.png", full=False)
    page.click('#doc-drawer [role="tab"][data-tab="companion"]')
    page.wait_for_selector("#doc-panel-companion:not([hidden]) .companion-shell", timeout=10000)
    s.check(page.locator("#doc-panel-companion textarea").count() == 1, f"drawer {L}: companion composer mounted")
    s.overflow(page, f"drawer companion {L}")
    m.shot(page, f"drawer-companion-{skin}-{tag}.png", full=False)
    page.keyboard.press("Escape")
    page.wait_for_function("document.body.dataset.docOverlay === 'closed'")
    m.clean(f"view+drawer {L}")

    # ---- Edit: Write | Split | Preview (Split only ≥1200px)
    m.goto(page, f"/admin/doc.php?id={doc}&mode=split", f"edit {L}", "#doc-editor", skin)
    s.check(page.get_attribute("body", "data-doc-mode") == "edit", f"edit {L}: data-doc-mode=edit")
    modes = page.eval_on_selector_all(".doc-mode", "els => els.filter(e => !e.hidden).map(e => e.dataset.mode)")
    if desktop:
        s.check(modes == ["write", "split", "preview"], f"edit {L}: modes {modes}")
        s.check(page.get_attribute("#doc-editor", "data-mode") == "split", f"edit {L}: split at 1280")
        s.check(page.locator("#doc-preview").is_visible() and page.locator("#doc-body").is_visible(), f"edit {L}: split shows source + preview")
        m.shot(page, f"edit-split-{skin}-{tag}.png", full=False)
    else:
        page.wait_for_function("document.querySelector('#doc-editor').dataset.mode === 'write'")
        s.check(modes == ["write", "preview"], f"edit {L}: modes {modes}")
        s.check("mode=write" in page.url, f"edit {L}: ?mode=split → write ({page.url})")
        m.shot(page, f"edit-write-{skin}-{tag}.png", full=False)
    page.click('.doc-mode[data-mode="preview"]')
    page.wait_for_function("document.querySelector('#doc-editor').dataset.mode === 'preview'")
    page.wait_for_function("document.querySelector('#doc-preview') && document.querySelector('#doc-preview').innerText.indexOf('Escalation') >= 0", timeout=10000)
    s.overflow(page, f"edit preview {L}")
    m.shot(page, f"edit-preview-{skin}-{tag}.png", full=False)
    page.click('.doc-mode[data-mode="write"]')
    page.wait_for_function("document.querySelector('#doc-editor').dataset.mode === 'write'")
    if desktop:
        m.shot(page, f"edit-write-{skin}-{tag}.png", full=False)
    page.click('[data-editor-action="done"]')
    page.wait_for_selector("#doc-view", timeout=10000)
    m.clean(f"edit {L}")

    # ---- History compare page
    m.goto(page, f"/admin/history.php?doc={doc}&a=1&b=2", f"history {L}", ".doc-diff", skin)
    s.check(page.locator("#history-restore").count() == 1, f"history {L}: Restore button")
    m.shot(page, f"history-{skin}-{tag}.png")
    m.clean(f"history {L}")

    # ---- Proposals inbox
    m.goto(page, "/admin/proposals.php", f"proposals {L}", "article.doc-proposal", skin)
    card = page.locator(f'article.doc-proposal[data-proposal-id="{seed["proposal"]}"]')
    acts = card.locator("[data-proposal-action]").evaluate_all("els => els.map(e => e.textContent.trim())")
    s.check(acts == ["Accept", "Edit & Accept", "Reject"], f"proposals {L}: actions {acts}")
    s.check(page.locator("[data-proposals-count]").inner_text().strip() == "1 waiting", f"proposals {L}: 1 waiting")
    m.shot(page, f"proposals-{skin}-{tag}.png")
    m.clean(f"proposals {L}")

    # ---- Agents policies
    m.goto(page, "/admin/agents.php", f"agents {L}", "article.doc-agent", skin)
    agent = page.locator(f'article.doc-agent[data-agent-id="{seed["scout"]}"]')
    labels = agent.locator(".doc-policy__label").evaluate_all("els => els.map(e => e.textContent.trim())")
    s.check(labels == ["Read-only", "Propose", "Full control"], f"agents {L}: segments {labels}")
    s.check("+1 folder override" in agent.inner_text(), f"agents {L}: folder override")
    if not desktop:
        d = page.evaluate("getComputedStyle(document.querySelector('.doc-policy__levels')).flexDirection")
        s.check(d == "column", f"agents {L}: vertical radios ({d})")
    m.shot(page, f"agents-{skin}-{tag}.png")
    m.clean(f"agents {L}")

    # ---- Settings
    m.goto(page, "/admin/settings.php", f"settings {L}", "#settings-appearance", skin)
    tabs = page.eval_on_selector_all(".doc-settings-tabs .nav-link", "els => els.map(e => e.textContent.trim())")
    s.check(tabs == ["Appearance", "Share Links", "Webhooks"], f"settings {L}: tabs {tabs}")
    s.check(page.locator("[data-skin-card]").count() == 4, f"settings {L}: 4 skin cards")
    s.check("Import" not in page.inner_text("main"), f"settings {L}: no Import")
    m.shot(page, f"settings-{skin}-{tag}.png")
    m.goto(page, "/admin/settings.php?tab=share", f"settings share-links {L}", "main", skin)
    s.check(page.locator("main").inner_text().find("Style guide") >= 0, f"settings {L}: Share Links lists the shared doc")
    m.clean(f"settings {L}")

    # ---- Share: create link → public page (skinless) → turn off
    m.goto(page, f"/admin/doc.php?id={seed['release']}", f"share-doc {L}", "#doc-view", skin)
    if page.locator("#doc-share-btn").is_visible():
        page.click("#doc-share-btn")
    else:  # narrow layouts may tuck Share behind the ⋯ menu; open the same modal
        page.evaluate("bootstrap.Modal.getOrCreateInstance(document.getElementById('doc-share-modal')).show()")
    page.wait_for_selector("#doc-share-modal.show")
    if page.get_attribute("#doc-share-modal", "data-shared") == "1":  # a previous aborted run left it on
        page.click('#doc-share-modal [data-share-action="off"]')
        page.click('#doc-share-modal [data-share-action="off-confirm"]')
        page.wait_for_function("document.getElementById('doc-share-modal').dataset.shared === '0'", timeout=10000)
    s.check(page.locator('#doc-share-modal [data-share-action="create"]').is_visible(), f"share {L}: Create link offered")
    page.click('#doc-share-modal [data-share-action="create"]')
    page.wait_for_function("document.getElementById('doc-share-modal').dataset.shared === '1'", timeout=10000)
    url = page.input_value("#doc-share-url")
    s.check("/share.php?token=" in url and url.startswith(m.base), f"share {L}: absolute share URL ({url})")
    s.overflow(page, f"share modal {L}")
    m.shot(page, f"share-modal-{skin}-{tag}.png", full=False)
    pub = page.context.new_page()
    r = pub.goto(url)
    s.check(r is not None and r.status == 200, f"share public {L}: HTTP {r.status if r else None}")
    pub.wait_for_selector("html[data-share-hydrated='1']", timeout=20000)
    s.check(pub.locator("h1.share-title").text_content().strip() == "Release checklist", f"share public {L}: title")
    s.check(pub.locator(".doc-mermaid[data-rendered='1'] svg").count() == 1, f"share public {L}: Mermaid rendered")
    s.check(pub.locator(".doc-math[data-rendered='1'] .katex").count() == 1, f"share public {L}: KaTeX rendered")
    s.check(pub.get_attribute("html", "data-skin-comp") is None, f"share public {L}: skinless")
    s.check(pub.locator(".doc-companion-bubble, #doc-bottom-bar, .doc-navbar").count() == 0, f"share public {L}: no admin chrome")
    s.check(pub.locator("a.share-download", has_text="Download .md").count() == 1, f"share public {L}: Download .md")
    m.surface(pub, f"share public {L}", None)
    m.shot(pub, f"share-public-{skin}-{tag}.png")
    pub.close()
    page.click('#doc-share-modal [data-share-action="off"]')
    page.click('#doc-share-modal [data-share-action="off-confirm"]')
    page.wait_for_function("document.getElementById('doc-share-modal').dataset.shared === '0'", timeout=10000)
    gone = page.request.get(url)
    s.check(gone.status == 404, f"share {L}: turned-off link 404 ({gone.status})")
    m.clean(f"share {L}")

    # ---- Pre-existing share token still serves
    r = page.request.get(f"{m.base}/share.php?token={seed['token']}")
    s.check(r.status == 200 and "Style guide" in r.text(), f"share seeded token {L}: 200")

    # ---- Companion dedicated page
    m.goto(page, "/admin/companion.php", f"companion {L}", "#doc-companion-app .companion-shell", skin)
    s.check(page.locator(".doc-companion-bubble, #doc-bottom-bar").count() == 0, f"companion {L}: no bubble / bottom bar")
    s.check(f"Ask {COMPANION}" in page.title(), f"companion {L}: title {page.title()!r}")
    w = page.eval_on_selector(".companion-shell--page", "e => e.getBoundingClientRect().width")
    s.check(w <= 760.5, f"companion {L}: column ≤760px ({w})")
    m.shot(page, f"companion-{skin}-{tag}.png")
    m.clean(f"companion {L}")


def once(m: Matrix, page: Page, seed: dict) -> None:
    """Per-user skin switch, export .md, sign out (site default is hey at this point)."""
    s = m.smoke
    page.goto(m.base + "/admin/settings.php")
    page.check("[data-skin-card=obsidian] input[type=radio]")
    page.click("#settings-appearance button[type=submit]")
    page.wait_for_load_state("networkidle")
    s.check(page.get_attribute("html", "data-skin-comp") == "obsidian", "Your skin → obsidian applies")
    page.goto(m.base + "/admin/index.php")
    s.check(page.get_attribute("html", "data-skin-comp") == "obsidian", "Your skin persists across pages")
    page.goto(m.base + "/admin/settings.php")
    page.check("#skin-default")
    page.click("#settings-appearance button[type=submit]")
    page.wait_for_load_state("networkidle")
    s.check(page.get_attribute("html", "data-skin-comp") == "hey", "back to the site default (hey)")

    md = page.request.get(f"{m.base}/admin/export.php?doc={seed['runbook']}&format=md")
    s.check(md.status == 200 and "text/markdown" in (md.headers.get("content-type") or ""), f"export .md {md.status}")
    s.check("# Overview" in md.text(), "export .md has the body")

    page.goto(m.base + "/admin/logout.php")
    page.click("form[data-doc-signout] button[type=submit]")
    page.wait_for_load_state("networkidle")
    s.check("/admin/login.php" in page.url, f"Sign out POST → login ({page.url})")
    page.goto(m.base + "/admin/index.php")
    s.check("/admin/login.php" in page.url, f"signed out → login ({page.url})")
    m.clean("once")


def run_matrix(smoke: Smoke) -> list[str]:
    tmp = Path(tempfile.mkdtemp(prefix="docs-release-smoke-"))
    env = dict(os.environ, DOCS_DB_PATH=str(tmp / "docs.db"), DOCS_ASSET_STORAGE_DIR=str(tmp / "assets"),
               DOCS_COMPANION_ENABLED="1", DOCS_COMPANION_NAME=COMPANION, DOCS_COMPANION_POLL_KEY=POLL_KEY,
               DOCS_COMPANION_DB_PATH=str(tmp / "companion.db"),
               DOCS_RATE_LIMIT_SHARE_HTML="1000", DOCS_RATE_LIMIT_SHARE_ASSET="1000")
    server = None
    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        (tmp / "seed.php").write_text("<?php\n" + SEED_PHP)
        seed = json.loads(php([str(tmp / "seed.php"), str(ROOT)], env))

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                                  stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        wait_for(base)
        m = Matrix(smoke, base)

        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            try:
                admin_ctx, admin = m.new_context(browser, VIEWPORTS["desktop"])
                admin.goto(base + "/admin/login.php")
                admin.fill("#username", ADMIN_USER)
                admin.fill("#password", ADMIN_PASS)
                admin.click("button[type=submit]")
                admin.wait_for_load_state("networkidle")
                smoke.check(admin.url.endswith("/admin/index.php"), "admin sign-in")
                for skin in SKINS:
                    print(f"[matrix] {skin}")
                    set_site_default(m, admin, skin)
                    m.clean(f"set default {skin}")
                    for tag, vp in VIEWPORTS.items():
                        before = smoke.checks, len(smoke.failures)
                        ctx, page = m.new_context(browser, vp)
                        try:
                            sign_in(m, page, skin, tag)
                            walk(m, page, seed, skin, tag)
                        except Exception as e:  # noqa: BLE001 — record and keep going so one break shows all
                            smoke.check(False, f"{skin} {tag}: aborted — {type(e).__name__}: {str(e).splitlines()[0]}")
                            try:
                                page.screenshot(path=str(OUT / f"error-{skin}-{tag}.png"), full_page=True)
                            except Exception:  # noqa: BLE001
                                pass
                        finally:
                            ctx.close()
                        print(f"  {tag}: {smoke.checks - before[0]} checks, {len(smoke.failures) - before[1]} failed")
                set_site_default(m, admin, "hey")
                once(m, admin, seed)
                admin_ctx.close()
            finally:
                browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    for name in m.shots:
        path = OUT / name
        smoke.check(path.is_file() and not blankish(path), f"screenshot non-blank: {name}")
    expected = [f"{surf}-{skin}-{tag}.png" for skin in SKINS for tag in VIEWPORTS
                for surf in ("login", "home", "search", "workspace", "drawer-comments", "drawer-history", "drawer-companion",
                             "edit-write", "edit-preview", "history", "proposals", "agents", "settings",
                             "share-modal", "share-public", "companion")]
    expected += [f"edit-split-{skin}-desktop.png" for skin in SKINS]
    missing = [e for e in expected if e not in m.shots]
    smoke.check(missing == [], f"missing matrix screenshots: {missing[:6]}")
    return m.shots


def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    ap.add_argument("--matrix-only", action="store_true", help="skip the five focused helper smokes")
    ap.add_argument("--helpers-only", action="store_true", help="run only the five focused helper smokes")
    args = ap.parse_args()
    OUT.mkdir(parents=True, exist_ok=True)
    t0 = time.time()

    helper_smoke = Smoke()
    rows: list[tuple[str, int, int, bool]] = []
    if not args.matrix_only:
        rows = run_helpers(helper_smoke)

    matrix = Smoke()
    shots: list[str] = []
    if not args.helpers_only:
        shots = run_matrix(matrix)

    print("\n================ Sanctum Docs release smoke ================")
    for name, checks, failed, ok in rows:
        print(f"  helper  {name:<22} {checks:>4} checks  {failed:>3} failed  {'PASS' if ok else 'FAIL'}")
    helper_checks = sum(r[1] for r in rows)
    if not args.helpers_only:
        print(f"  matrix  4 skins × 2 viewports   {matrix.checks:>4} checks  {len(matrix.failures):>3} failed  {'PASS' if not matrix.failures else 'FAIL'}")
        print(f"  screenshots: {len(shots)} matrix shots in {OUT}")
    failures = helper_smoke.failures + matrix.failures
    print(f"  total: {helper_checks + matrix.checks} checks ({helper_checks} helper + {matrix.checks} matrix), "
          f"{len(failures)} failed, {time.time() - t0:.0f}s")
    for f in failures[:40]:
        print("  FAIL", f)
    print("PASS" if not failures else "FAIL")
    print("(Visual review E is a human gate — not asserted by this script.)")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
