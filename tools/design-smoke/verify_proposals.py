#!/usr/bin/env python3
"""Design smoke for the Docs Proposals inbox and Agent policies (P5-3) — VISUAL-SPEC §6, §8, §10.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_proposals.py

* Starts `php -S 127.0.0.1:<ephemeral>` as a child (docroot public/) and kills it in `finally`.
* Seeds a temp SQLite DB in two phases: (1) admin, two agents, a human with a lease, four documents — then the
  empty inbox is checked; (2) proposals: a fresh patch, a second (replace) on the same doc, a stale replace,
  a long replace (clamped) on a leased doc, and one for Edit & Accept.
* Viewports: 390×844 and 1280×800.
* Checks: empty state copy + Agents link; card hooks (§2.5), `± Patch` / `⇄ Replace` only, Accept / Edit & Accept /
  Reject and no bulk UI; stale → Accept disabled, Edit & Accept enabled; lease line; Show full diff; Accept collapses
  the card, Undo toast, sibling card goes stale in place; Reject → Undo toast with "Tell {agent} why" → Undo brings it
  back; J/K focus; Edit & Accept → banner + `Save & Accept`; Agents: 3 segments + verbatim sentences, Full control
  first-time confirm (Cancel reverts, Confirm + Save policy saves), vertical radios below 768px; 0px horizontal
  overflow; same-origin only; no console errors.
* Screenshots under build/design-smoke/proposals-*.png and agents-*.png.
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
MOBILE = {"width": 390, "height": 844}
ADMIN_USER = "mark"
ADMIN_PASS = "smoke-pass-123456"

SENTENCES = [
    "Can read everything, change nothing.",
    "Can comment and propose changes; nothing ships without a human yes.",
    "Can create, edit and save directly.",
]
FULL_CONFIRM = "This agent will change your documents without asking. Every change stays in History."

SEED_USERS_PHP = r"""
require $argv[1] . '/public/includes/proposals.php';
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = docsCreateUser(['username' => 'scout', 'display_name' => 'Scout', 'email' => 'scout@example.invalid', 'account_type' => 'agent'], $db);
$atlas = docsCreateUser(['username' => 'atlas', 'display_name' => 'Atlas', 'email' => 'atlas@example.invalid', 'account_type' => 'agent'], $db);
$priya = docsCreateUser(['username' => 'priya', 'display_name' => 'Priya', 'email' => 'priya@example.invalid', 'password' => 'password-123456'], $db);
$ops = docsCreateFolder(['name' => 'Operations'], $db);
$a = docsCreateDocument(['title' => 'Incident response runbook', 'folder_id' => $ops['id'],
    'body_md' => "# Overview\n\nPage the primary on-call.\nRotation lives in the wiki.\n\n## Escalation\n\nPage the manager after 15 minutes.\n"], $admin['id'], $db);
$b = docsCreateDocument(['title' => 'Release checklist', 'folder_id' => $ops['id'], 'body_md' => "# Release\n\n1. Tag\n2. Ship\n"], $admin['id'], $db);
$long = '';
for ($i = 1; $i <= 30; $i++) { $long .= "Step $i: do the thing number $i carefully.\n"; }
$c = docsCreateDocument(['title' => 'Onboarding guide with a deliberately long title that has to wrap on a phone screen', 'folder_id' => $ops['id'], 'body_md' => $long], $admin['id'], $db);
$d = docsCreateDocument(['title' => 'Style guide', 'folder_id' => $ops['id'], 'body_md' => "# Style\n\nUse sentence case.\n"], $admin['id'], $db);
docsSetAgentPolicy((int)$scout['id'], (int)$ops['id'], 'read_only', $db);
echo json_encode(['a' => $a['id'], 'b' => $b['id'], 'c' => $c['id'], 'd' => $d['id'], 'scout' => $scout['id'], 'atlas' => $atlas['id'], 'priya' => $priya['id'], 'ops' => $ops['id']]);
"""

SEED_PROPOSALS_PHP = r"""
require $argv[1] . '/public/includes/proposals.php';
$ids = json_decode($argv[2], true);
$db = docsGetDb();
$admin = docsGetUserById((int)$db->query("SELECT id FROM users WHERE username = 'mark'")->fetchColumn(), $db);
$scout = docsGetUserById((int)$ids['scout'], $db);
$atlas = docsGetUserById((int)$ids['atlas'], $db);
// Agents need propose on Operations for submission; scout's folder override is read_only, so lift it for seeding.
docsSetAgentPolicy((int)$scout['id'], (int)$ids['ops'], 'propose', $db);
$p1 = docsSubmitProposal($scout, ['document_id' => $ids['a'], 'proposal_type' => 'patch', 'base_version' => 1,
    'proposed_body_md' => "@@ -4,1 +4,1 @@\n-Rotation lives in the wiki.\n+Rotation lives in Calendar → On-call.\n",
    'rationale' => 'Adds the new on-call rotation link.'], $db);
$p2 = docsSubmitProposal($atlas, ['document_id' => $ids['a'], 'proposal_type' => 'replace', 'base_version' => 1,
    'proposed_body_md' => "# Overview\n\nPage the primary on-call, then the backup.\nRotation lives in the wiki.\n\n## Escalation\n\nPage the manager after 10 minutes.\n",
    'rationale' => 'Shorter escalation window, per the last retro.'], $db);
$p3 = docsSubmitProposal($atlas, ['document_id' => $ids['b'], 'proposal_type' => 'replace', 'base_version' => 1,
    'proposed_body_md' => "# Release\n\n1. Tag\n2. Announce\n3. Ship\n", 'rationale' => 'Announce before shipping.'], $db);
docsUpdateDocument((int)$ids['b'], ['body_md' => "# Release\n\n1. Tag\n2. Test\n3. Ship\n", 'expected_version' => 1], $admin['id'], $db);
$long = '';
for ($i = 1; $i <= 30; $i++) { $long .= "Step $i: do the improved thing number $i with care.\n"; }
$p4 = docsSubmitProposal($scout, ['document_id' => $ids['c'], 'proposal_type' => 'replace', 'base_version' => 1,
    'proposed_body_md' => $long, 'proposed_title' => 'Onboarding guide',
    'rationale' => str_repeat('Rewrites every step so new hires can follow it without asking anyone for help. ', 3)], $db);
docsAcquireLease((int)$ids['c'], (int)$ids['priya'], false, $db);
$p5 = docsSubmitProposal($atlas, ['document_id' => $ids['d'], 'proposal_type' => 'replace', 'base_version' => 1,
    'proposed_body_md' => "# Style\n\nUse sentence case for headings.\n", 'rationale' => 'Be specific.'], $db);
docsSetAgentPolicy((int)$scout['id'], (int)$ids['ops'], 'read_only', $db);
echo json_encode(['p1' => $p1['id'], 'p2' => $p2['id'], 'p3' => $p3['id'], 'p4' => $p4['id'], 'p5' => $p5['id']]);
"""


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return int(s.getsockname()[1])


def php(args: list[str], env: dict) -> str:
    res = subprocess.run(["php", *args], text=True, capture_output=True, env=env, check=False)
    if res.returncode != 0:
        raise RuntimeError(f"php {' '.join(args[:1])} failed: {res.stderr}\n{res.stdout}")
    return res.stdout


def wait_for(base: str) -> None:
    deadline = time.time() + 10
    last = ""
    while time.time() < deadline:
        try:
            with urllib.request.urlopen(base + "/api/health.php", timeout=2) as r:
                if json.loads(r.read().decode()).get("app") == "sanctum-docs":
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
    try:
        from PIL import Image  # type: ignore
    except ImportError:
        return path.stat().st_size < 8_000
    im = Image.open(path).convert("RGB")
    if im.width < 200 or im.height < 200:
        return True
    colors = im.getcolors(maxcolors=64)
    return colors is not None and len(colors) <= 2


def card(pid: int) -> str:
    return f'article.doc-proposal[data-proposal-id="{pid}"]'


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="docs-proposals-smoke-"))
    env = dict(os.environ, DOCS_DB_PATH=str(tmp / "docs.db"), DOCS_ASSET_STORAGE_DIR=str(tmp / "assets"))
    env.pop("DOCS_COMPANION_ENABLED", None)
    server = None
    smoke = Smoke()
    shots: list[str] = []

    def shot(page: Page, name: str, full: bool = True) -> None:
        page.screenshot(path=str(OUT / name), full_page=full)
        shots.append(name)

    try:
        php([str(ROOT / "tools/bootstrap-admin.php"), f"--username={ADMIN_USER}", "--email=mark@example.invalid", f"--password={ADMIN_PASS}"], env)
        (tmp / "seed-users.php").write_text("<?php\n" + SEED_USERS_PHP)
        (tmp / "seed-proposals.php").write_text("<?php\n" + SEED_PROPOSALS_PHP)
        ids = json.loads(php([str(tmp / "seed-users.php"), str(ROOT)], env))

        port = free_port()
        base = f"http://127.0.0.1:{port}"
        server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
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
            page.on("dialog", lambda d: d.accept())

            page.goto(base + "/admin/login.php")
            page.fill("#username", ADMIN_USER)
            page.fill("#password", ADMIN_PASS)
            page.click("button[type=submit]")
            page.wait_for_load_state("networkidle")
            smoke.check(page.url.endswith("/admin/index.php"), f"sign-in lands on home ({page.url})")

            # ---------------------------------------------------------------- empty inbox (both viewports)
            for vp, tag in ((DESKTOP, "1280"), (MOBILE, "mobile")):
                page.set_viewport_size(vp)
                r = page.goto(base + "/admin/proposals.php")
                smoke.check(r is not None and r.status == 200, f"proposals {tag} 200")
                empty = page.locator('[data-empty="proposals"]')
                smoke.check(empty.is_visible(), f"empty state visible ({tag})")
                smoke.check(
                    empty.inner_text().strip() == "No proposals waiting. Agents' suggested edits show up here. Agents",
                    f"empty copy ({tag}): {empty.inner_text()!r}",
                )
                smoke.check(page.locator('[data-empty="proposals"] a[href="/admin/agents.php"]').count() == 1, f"empty → Agents link ({tag})")
                smoke.check(page.locator("article.doc-proposal").count() == 0, f"no cards ({tag})")
                smoke.check(page.locator("[data-proposals-count]").inner_text().strip() == "0 waiting", f"muted count 0 ({tag})")
                smoke.overflow(page, f"proposals empty {tag}")
                shot(page, f"proposals-empty-hey-{tag}.png", full=tag == "1280")

            pids = json.loads(php([str(tmp / "seed-proposals.php"), str(ROOT), json.dumps(ids)], env))

            # ---------------------------------------------------------------- inbox at 1280
            page.set_viewport_size(DESKTOP)
            page.goto(base + "/admin/proposals.php")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("[data-proposals-count]").inner_text().strip() == "5 waiting", "5 waiting")
            order = page.locator("article.doc-proposal").evaluate_all("els => els.map(e => Number(e.dataset.proposalId))")
            smoke.check(order == [pids["p1"], pids["p2"], pids["p3"], pids["p4"], pids["p5"]], f"oldest first {order}")
            types = page.locator(".doc-proposal__type").evaluate_all("els => els.map(e => e.textContent.trim())")
            smoke.check(set(types) <= {"± Patch", "⇄ Replace"} and "± Patch" in types, f"type labels {types}")
            maxw = page.evaluate("document.querySelector('.doc-proposals-page').getBoundingClientRect().width")
            smoke.check(maxw <= 860.5, f"inbox max-width 860 ({maxw})")

            c1 = page.locator(card(pids["p1"]))
            for attr, want in (("data-proposal-type", "patch"), ("data-doc-id", str(ids["a"])), ("data-base-version", "1"), ("data-stale", "0")):
                smoke.check(c1.get_attribute(attr) == want, f"p1 {attr}={c1.get_attribute(attr)}")
            rail = page.evaluate(f"getComputedStyle(document.querySelector('{card(pids['p1'])}')).borderLeftWidth")
            smoke.check(rail == "3px", f"proposal rail 3px ({rail})")
            smoke.check("Scout" in c1.locator(".doc-proposal__meta").inner_text() and c1.locator(".doc-agent-chip").count() == 1, "agent name + Agent chip")
            smoke.check(c1.locator(".doc-proposal__base").inner_text().strip() == "based on v1", "based on v1")
            smoke.check(c1.locator(".doc-proposal__target a").inner_text().strip() == "→ Incident response runbook", "target link")
            smoke.check(c1.locator('.doc-diff__line[data-op="add"]').count() >= 1 and c1.locator('.doc-diff__line[data-op="del"]').count() >= 1, "patch diff ± lines")
            acts = c1.locator("[data-proposal-action]").evaluate_all("els => els.map(e => e.textContent.trim())")
            smoke.check(acts == ["Accept", "Edit & Accept", "Reject"], f"card actions {acts}")
            smoke.check(c1.locator('[data-proposal-action="accept"]').is_enabled(), "fresh Accept enabled")
            smoke.check("btn-primary" in (c1.locator('[data-proposal-action="accept"]').get_attribute("class") or ""), "Accept is primary")
            smoke.check(page.locator('#doc-proposal-queue input[type="checkbox"]').count() == 0, "no checkboxes")
            body_text = page.inner_text("body")
            smoke.check("Accept all" not in body_text and "Reject all" not in body_text, "no bulk actions")

            c3 = page.locator(card(pids["p3"]))
            smoke.check(c3.get_attribute("data-stale") == "1", "p3 data-stale=1")
            smoke.check(not c3.locator('[data-proposal-action="accept"]').is_enabled(), "stale Accept disabled")
            smoke.check(c3.locator('[data-proposal-action="edit"]').is_visible(), "stale Edit & Accept enabled")
            smoke.check("Document changed since this proposal (v1 → v2)" in c3.locator("[data-stale-line]").inner_text(), "stale copy")
            warn = page.evaluate(f"getComputedStyle(document.querySelector('{card(pids['p3'])} [data-stale-line]')).color")
            ref = page.evaluate("(() => { const s = document.createElement('span'); s.style.color = 'var(--doc-warn)'; document.body.appendChild(s); const c = getComputedStyle(s).color; s.remove(); return c; })()")
            smoke.check(warn == ref, f"stale line uses --doc-warn ({warn} vs {ref})")

            c4 = page.locator(card(pids["p4"]))
            smoke.check("Priya is editing; their next save will conflict." in c4.inner_text(), "lease line")
            smoke.check(c4.locator('[data-proposal-action="accept"]').is_enabled(), "lease keeps Accept enabled")
            smoke.check(c4.locator('.doc-diff__line[data-op="del"]').first.inner_text().strip().endswith("deliberately long title that has to wrap on a phone screen"), "title change diff first")
            hidden_before = c4.locator('.doc-diff__line:visible').count()
            smoke.check(hidden_before <= 24, f"replace diff clamped to 24 lines ({hidden_before})")
            c4.locator("[data-show-full-diff]").click()
            smoke.check(c4.locator('.doc-diff__line:visible').count() > 24, "Show full diff expands")
            rat = c4.locator(".doc-proposal__rationale")
            smoke.check(len(rat.get_attribute("title") or "") > 140 and len(rat.inner_text().strip()) <= 142, "rationale ≤140 with full title")
            smoke.overflow(page, "proposals 1280")
            shot(page, "proposals-queue-hey-1280.png")

            # J / K
            page.locator("h1").click()
            page.keyboard.press("j")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["p1"]), "J focuses first card")
            page.keyboard.press("j")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["p2"]), "J moves to next card")
            page.keyboard.press("k")
            smoke.check(page.evaluate("document.activeElement.dataset.proposalId") == str(pids["p1"]), "K moves back")

            # A on focused card = Accept → collapse, Undo toast, sibling (p2, same doc) stale in place
            page.keyboard.press("a")
            page.wait_for_selector(card(pids["p1"]), state="detached")
            toast = page.locator("#doc-toasts .doc-toast")
            smoke.check(toast.count() == 1 and "Accepted Scout's patch as v2." in toast.inner_text(), f"accept toast: {toast.inner_text() if toast.count() else None}")
            smoke.check(toast.locator(".doc-toast__undo").count() == 1, "accept toast has Undo")
            c2 = page.locator(card(pids["p2"]))
            smoke.check(c2.get_attribute("data-stale") == "1", "sibling card goes stale in place")
            smoke.check(not c2.locator('[data-proposal-action="accept"]').is_enabled(), "sibling Accept disabled")
            smoke.check(page.locator("[data-proposals-count]").inner_text().strip() == "4 waiting", "count 4 after accept")
            smoke.overflow(page, "proposals 1280 with toast")
            shot(page, "proposals-accepted-toast-hey-1280.png", full=False)
            api = page.request.get(f"{base}/api/get-document.php?id={ids['a']}")
            doc_a = api.json()["data"]["document"]
            smoke.check(doc_a["version"] == 2 and "Calendar → On-call" in doc_a["body_md"], "accept wrote v2")

            # Server 409 updates the card in place: accept the now-stale p2 via a forced click.
            page.evaluate(f"document.querySelector('{card(pids['p2'])} [data-proposal-action=\"accept\"]').disabled = false")
            c2.locator('[data-proposal-action="accept"]').click()
            page.wait_for_function(f"(() => {{ const c = document.querySelector('{card(pids['p2'])}'); return c && c.querySelector('[data-proposal-action=\"accept\"]').disabled; }})()")
            smoke.check(page.locator(card(pids["p2"])).get_attribute("data-stale") == "1", "409 keeps card, stale, Accept disabled")

            # Reject → toast with "Tell Atlas why" → Undo restores the card.
            page.locator(card(pids["p5"])).locator('[data-proposal-action="reject"]').click()
            page.wait_for_selector(card(pids["p5"]), state="detached")
            smoke.check("Rejected Atlas’s replace." in toast.inner_text(), f"reject toast: {toast.inner_text()}")
            smoke.check(page.locator("[data-toast-note]").get_attribute("placeholder") == "Tell Atlas why", "Tell Atlas why field")
            smoke.overflow(page, "reject toast 1280")
            toast.locator(".doc-toast__undo").click()
            page.wait_for_selector(card(pids["p5"]))
            smoke.check(page.locator("[data-proposals-count]").inner_text().strip() == "4 waiting", "undo reject restores count")
            # Reject again, then send a note.
            page.locator(card(pids["p5"])).locator('[data-proposal-action="reject"]').click()
            page.wait_for_selector(card(pids["p5"]), state="detached")
            page.fill("[data-toast-note]", "Too vague.")
            page.locator(".doc-toast__note button").click()
            page.wait_for_function("document.querySelector('#doc-toasts') && document.querySelector('#doc-toasts').innerText.indexOf('Sent to Atlas.') >= 0")
            note = page.request.get(f"{base}/api/get-proposal.php?id={pids['p5']}").json()["data"]["proposal"]
            smoke.check(note["status"] == "rejected" and note["review_note"] == "Too vague.", f"review_note saved {note['status']} {note['review_note']!r}")

            # ---------------------------------------------------------------- inbox at 390
            page.set_viewport_size(MOBILE)
            page.goto(base + "/admin/proposals.php")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("article.doc-proposal").count() == 3, "3 cards at 390")
            smoke.overflow(page, "proposals mobile")
            shot(page, "proposals-queue-hey-mobile.png")
            page.locator("#doc-proposals-decided summary").click()
            smoke.check(page.locator(".doc-proposal-decided").count() == 2, "decided section lists 2")
            smoke.check(page.locator("#doc-proposals-decided [data-proposal-action]").count() == 0, "decided rows have no actions")
            smoke.overflow(page, "proposals mobile decided")

            # ?doc filter
            page.set_viewport_size(DESKTOP)
            page.goto(f"{base}/admin/proposals.php?doc={ids['c']}")
            smoke.check("Show all" in page.locator("[data-proposals-filter]").inner_text(), "doc filter line")
            smoke.check(page.locator("article.doc-proposal").count() == 1, "filter shows 1 card")

            # ---------------------------------------------------------------- Edit & Accept
            page.goto(base + "/admin/proposals.php")
            page.locator(card(pids["p2"])).locator('[data-proposal-action="edit"]').click()
            page.wait_for_selector("#doc-editor")
            page.wait_for_load_state("networkidle")
            smoke.check(page.locator("#doc-review-banner").is_visible(), "review banner")
            smoke.check(
                "Reviewing Atlas’s replace — Save & Accept keeps your edits; Discard returns it to Proposals." in page.locator("#doc-review-banner").inner_text(),
                f"review banner copy: {page.locator('#doc-review-banner').inner_text()!r}",
            )
            smoke.check(page.locator('[data-editor-action="save"]').inner_text().strip() == "Save & Accept", "Save & Accept label")
            smoke.check(page.locator("#doc-save-state").inner_text().strip() == "Unsaved changes", "unsaved draft")
            smoke.check("then the backup" in page.input_value("#doc-body"), "proposal loaded into editor")
            smoke.overflow(page, "edit & accept 1280")
            shot(page, "proposals-edit-accept-hey-1280.png", full=False)
            page.fill("#doc-body", page.input_value("#doc-body") + "\nReviewed by a human.\n")
            page.click('[data-editor-action="save"]')
            page.wait_for_function("document.querySelector('[data-editor-action=\"save\"]').textContent.trim() === 'Save'")
            smoke.check(page.locator("#doc-review-banner").is_hidden(), "banner hidden after Save & Accept")
            smoke.check(page.locator("#doc-save-state").inner_text().strip() == "Saved", "saved after Save & Accept")
            p2 = page.request.get(f"{base}/api/get-proposal.php?id={pids['p2']}").json()["data"]["proposal"]
            smoke.check(p2["status"] == "accepted", f"p2 accepted ({p2['status']})")
            page.click('[data-editor-action="done"]')
            page.wait_for_selector("#doc-view")

            # ---------------------------------------------------------------- Agents at 1280
            page.goto(base + "/admin/agents.php")
            page.wait_for_load_state("networkidle")
            rows = page.locator("article.doc-agent")
            smoke.check(rows.count() == 2, f"2 agent rows ({rows.count()})")
            scout = page.locator(f'article.doc-agent[data-agent-id="{ids["scout"]}"]')
            labels = scout.locator(".doc-policy__label").evaluate_all("els => els.map(e => e.textContent.trim())")
            smoke.check(labels == ["Read-only", "Propose", "Full control"], f"segment labels {labels}")
            values = scout.locator('input[name="level"]').evaluate_all("els => els.map(e => e.value)")
            smoke.check(values == ["read_only", "propose", "full_manage"], f"enum values {values}")
            smoke.check(scout.locator('input[name="level"]:checked').get_attribute("value") == "propose", "default propose")
            smoke.check(scout.locator("[data-policy-sentence]").inner_text().strip() == SENTENCES[1], "propose sentence verbatim")
            smoke.check("+1 folder override" in scout.inner_text(), "+1 folder override")
            smoke.check(scout.locator("[data-save-policy]").inner_text().strip() == "Save policy", "Save policy button")
            scout.locator(f'label[for="agent-{ids["scout"]}-read_only"]').click()
            smoke.check(scout.locator("[data-policy-sentence]").inner_text().strip() == SENTENCES[0], "read-only sentence verbatim")
            # Full control → confirm; Cancel reverts.
            scout.locator(f'label[for="agent-{ids["scout"]}-full_manage"]').click()
            page.wait_for_selector("#doc-confirm-modal.show")
            smoke.check(page.locator("#doc-confirm-text").inner_text().strip() == FULL_CONFIRM, "Full control confirm copy")
            smoke.check(page.get_attribute("body", "data-doc-overlay") == "open", "confirm sets overlay open")
            shot(page, "agents-full-confirm-hey-1280.png", full=False)
            page.locator("#doc-confirm-modal .btn-outline-secondary").click()
            page.wait_for_selector("#doc-confirm-modal", state="hidden")
            smoke.check(scout.locator('input[name="level"]:checked').get_attribute("value") == "read_only", "Cancel reverts to previous level")
            # Confirm, open Scope, change limit, Save policy.
            scout.locator(f'label[for="agent-{ids["scout"]}-full_manage"]').click()
            page.wait_for_selector("#doc-confirm-modal.show")
            page.click("#doc-confirm-go")
            page.wait_for_selector("#doc-confirm-modal", state="hidden")
            smoke.check(scout.locator("[data-policy-sentence]").inner_text().strip() == SENTENCES[2], "full control sentence verbatim")
            scout.locator(".doc-agent__scope summary").click()
            scout.locator('input[name="max_proposals_per_hour"]').fill("12")
            scout.locator('label[for="agent-share-%s"]' % ids["scout"]).click()
            scout.locator("[data-save-policy]").click()
            page.wait_for_load_state("networkidle")
            smoke.check("Saved Scout’s policy: Full control." in page.inner_text("#doc-toasts"), "Save policy toast")
            pol = page.request.get(f"{base}/api/get-agent-policy.php?agent_user_id={ids['scout']}").json()["data"]["policy"]
            smoke.check(pol["level"] == "full_manage" and pol["max_proposals_per_hour"] == 12 and pol["allow_public_share"], f"policy saved {pol}")
            audit = page.request.get(f"{base}/api/list-audit-logs.php?action=agent_policy.set").json()
            smoke.check(len(audit["data"].get("logs") or audit["data"].get("audit_logs") or []) >= 1, "Save policy audit-logged")
            # Second time: no confirm.
            scout = page.locator(f'article.doc-agent[data-agent-id="{ids["scout"]}"]')
            scout.locator(f'label[for="agent-{ids["scout"]}-propose"]').click()
            scout.locator(f'label[for="agent-{ids["scout"]}-full_manage"]').click()
            page.wait_for_timeout(400)
            smoke.check(page.locator("#doc-confirm-modal.show").count() == 0, "no confirm the second time")
            smoke.overflow(page, "agents 1280")
            shot(page, "agents-hey-1280.png")

            # ---------------------------------------------------------------- Agents at 390: vertical radios
            page.set_viewport_size(MOBILE)
            page.goto(base + "/admin/agents.php")
            page.wait_for_load_state("networkidle")
            direction = page.evaluate("getComputedStyle(document.querySelector('.doc-policy__levels')).flexDirection")
            smoke.check(direction == "column", f"vertical radio list below 768 ({direction})")
            opt = page.locator(".doc-policy__opt-sentence").first
            smoke.check(opt.is_visible() and opt.inner_text().strip() == SENTENCES[0], "sentences beside each radio on mobile")
            smoke.overflow(page, "agents mobile")
            shot(page, "agents-hey-mobile.png")

            smoke.check(foreign == [], f"third-party requests: {foreign[:5]}")
            # The one forced 409 above (Accept on a stale card) is logged by Chrome as a failed resource load.
            errors = [c for c in console if "status of 409 (Conflict)" not in c]
            smoke.check(sum("status of 409" in c for c in console) <= 1, f"only the forced 409: {console[:5]}")
            smoke.check(errors == [], f"console errors: {errors[:5]}")
            browser.close()
    finally:
        if server is not None:
            server.kill()
            server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    for s in shots:
        path = OUT / s
        smoke.check(path.is_file(), f"screenshot exists: {s}")
        if path.is_file():
            smoke.check(not blankish(path), f"screenshot not blank: {s}")
            print("  screenshot:", path)

    print(f"\n{smoke.checks} checks, {len(smoke.failures)} failed")
    if smoke.failures:
        print("FAIL")
        return 1
    print("PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
