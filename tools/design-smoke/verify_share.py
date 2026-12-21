#!/usr/bin/env python3
"""Design smoke for the public share page (/share.php) — VISUAL-SPEC §11.2.

Run:  /root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify_share.py

* Starts `php -S 127.0.0.1:<ephemeral>` as a child of this script (docroot public/) and kills it in `finally`.
* Seeds a temp SQLite DB + temp upload dir with one shared document (heading, list, mermaid, inline math,
  one referenced PNG).
* Checks 390x844 and 1280x800: HTTP 200, title visible, no admin chrome, `Download .md`, 0px horizontal
  overflow, Mermaid/KaTeX hydrated, image loaded, no console/CSP errors, no third-party requests.
* Bad token -> 404 + the identical unavailable sentence. `&format=md` -> markdown attachment.
* Screenshots: build/design-smoke/share-mobile.png, share-desktop.png, share-404.png.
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

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "public"
OUT = ROOT / "build" / "design-smoke"
UNAVAILABLE = "This link isn't available. It may have expired or been turned off."
TITLE = "Quarterly Field Guide"
BODY = """# Overview

A short shared document with a list, a diagram, math and an image.

- First item with **bold** text
- Second item with `inline code`
- Third item linking to [the spec](https://example.com/spec)

Inline math: $E = mc^2$ and $a^2 + b^2 = c^2$.

```mermaid
graph TD
  A[Draft] --> B{Review}
  B -->|ok| C[Publish]
  B -->|changes| A
```

![Weekly chart](/api/get-asset.php?id=__ASSET__)

## Details

| Metric | Value |
| --- | ---: |
| Readers | 1,204 |
"""

SEED_PHP = r"""
require $argv[1] . '/public/includes/sharing.php';
$db = docsGetDb();
$folder = docsEnsureUnfiledFolder($db)['id'];
$u = docsCreateUser(['username' => 'smoke', 'email' => 'smoke@example.invalid', 'password' => 'smoke-pass-123'], $db);
$user = docsGetUserById($u['id'], $db);
$doc = docsCreateDocument(['title' => $argv[2], 'body_md' => 'seed', 'folder_id' => $folder], $user['id'], $db);
$im = imagecreatetruecolor(480, 160);
imagefill($im, 0, 0, imagecolorallocate($im, 0, 71, 255));
imagefilledrectangle($im, 24, 24, 200, 136, imagecolorallocate($im, 255, 255, 255));
$png = tempnam(sys_get_temp_dir(), 'png');
imagepng($im, $png);
$a = docsUploadAttachment($db, $user, $doc['id'], ['tmp_name' => $png, 'name' => 'chart.png', 'size' => filesize($png), 'error' => UPLOAD_ERR_OK]);
$body = str_replace('__ASSET__', (string)$a['id'], (string)file_get_contents($argv[3]));
docsUpdateDocument($doc['id'], ['body_md' => $body, 'expected_version' => 1], $user['id'], $db);
$s = docsEnableShare($db, $user, $doc['id']);
$broken = docsCreateDocument(['title' => 'Broken bits', 'body_md' => "Bad math \$\\frac{1}{\$ here.\n\n```mermaid\ngraph TD\n  A --> --> ((\n```\n", 'folder_id' => $folder], $user['id'], $db);
$s2 = docsEnableShare($db, $user, $broken['id']);
echo json_encode(['token' => $s['share_token'], 'asset_id' => $a['id'], 'body' => $body, 'broken_token' => $s2['share_token']]);
"""


def free_port() -> int:
    with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


def wait_up(base: str, proc: subprocess.Popen, timeout: float = 10.0) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        if proc.poll() is not None:
            raise RuntimeError("php -S exited early")
        try:
            with urllib.request.urlopen(base + "/api/health.php", timeout=1) as r:
                if json.loads(r.read().decode()).get("app") == "sanctum-docs":
                    return
        except Exception:
            time.sleep(0.1)
    raise RuntimeError("php -S did not come up")


def check(cond: bool, msg: str, failures: list[str]) -> None:
    print(("  ok   " if cond else "  FAIL ") + msg)
    if not cond:
        failures.append(msg)


def main() -> int:
    OUT.mkdir(parents=True, exist_ok=True)
    tmp = Path(tempfile.mkdtemp(prefix="docs-share-smoke-"))
    env = dict(os.environ)
    env.update({
        "DOCS_DB_PATH": str(tmp / "docs.db"),
        "DOCS_ASSET_STORAGE_DIR": str(tmp / "assets"),
        "DOCS_RATE_LIMIT_SHARE_HTML": "1000",
        "DOCS_RATE_LIMIT_SHARE_ASSET": "1000",
    })
    body_file = tmp / "body.md"
    body_file.write_text(BODY, encoding="utf-8")
    seed = subprocess.run(["php", "-r", SEED_PHP, str(ROOT), TITLE, str(body_file)],
                          env=env, capture_output=True, text=True, check=False)
    if seed.returncode != 0:
        print(seed.stdout, seed.stderr, file=sys.stderr)
        return 2
    seeded = json.loads(seed.stdout)
    token = seeded["token"]

    port = free_port()
    base = f"http://127.0.0.1:{port}"
    server = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", "-t", str(PUBLIC)], env=env,
                              stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    failures: list[str] = []
    shots: list[Path] = []
    try:
        wait_up(base, server)
        url = f"{base}/share.php?token={token}"
        with sync_playwright() as p:
            browser = p.chromium.launch(channel="chrome", headless=True)
            try:
                for name, (w, h) in {"mobile": (390, 844), "desktop": (1280, 800)}.items():
                    print(f"[{name} {w}x{h}]")
                    ctx = browser.new_context(viewport={"width": w, "height": h}, device_scale_factor=2 if name == "mobile" else 1)
                    page = ctx.new_page()
                    console_errors: list[str] = []
                    foreign: list[str] = []
                    page.on("console", lambda m: console_errors.append(m.text) if m.type == "error" else None)
                    page.on("pageerror", lambda e: console_errors.append(str(e)))
                    page.on("response", lambda r: console_errors.append(f"{r.status} {r.url}") if r.status >= 400 else None)
                    page.on("request", lambda r: foreign.append(r.url) if not (r.url.startswith(base) or r.url.startswith("data:") or r.url.startswith("blob:")) else None)
                    resp = page.goto(url, wait_until="load")
                    check(resp is not None and resp.status == 200, "HTTP 200", failures)
                    page.wait_for_selector("html[data-share-hydrated='1']", timeout=20000)
                    page.wait_for_function("() => [...document.images].every(i => i.complete)", timeout=10000)
                    check(page.locator("h1.share-title", has_text=TITLE).is_visible(), "title visible", failures)
                    check(page.locator("nav, #doc-rail, #doc-drawer, [data-skin-comp], [data-skin]").count() == 0, "no admin nav / skin", failures)
                    check(page.get_attribute("html", "style") == "--share-accent:#0047ff", "accent on <html>", failures)
                    check(page.get_attribute("html", "data-bs-theme") == "light", "data-bs-theme=light", failures)
                    check(page.locator("a.share-download", has_text="Download .md").is_visible(), "Download .md visible", failures)
                    check(page.locator(".share-credit", has_text="Shared with Sanctum Docs").is_visible(), "credit visible", failures)
                    check(page.locator(".share-updated").inner_text().startswith("Updated "), "Updated {date}", failures)
                    overflow = page.evaluate("() => document.documentElement.scrollWidth - document.documentElement.clientWidth")
                    check(overflow == 0, f"horizontal overflow {overflow}px", failures)
                    check(page.locator(".doc-mermaid[data-rendered='1'] svg").count() == 1, "mermaid rendered to SVG", failures)
                    check(page.locator(".doc-mermaid .doc-diagram-error").count() == 0, "no diagram error", failures)
                    check(page.locator(".doc-math[data-rendered='1'] .katex").count() == 2, "KaTeX rendered (2 inline)", failures)
                    nat = page.evaluate("() => [...document.querySelectorAll('.share-prose img')].map(i => [i.naturalWidth, i.getAttribute('src')])")
                    check(len(nat) == 1 and nat[0][0] == 480 and "/share.php?token=" in nat[0][1] and "&asset=" in nat[0][1],
                          f"image loaded via share asset URL {nat}", failures)
                    fs, lh = page.evaluate("() => [parseFloat(getComputedStyle(document.body).fontSize), parseFloat(getComputedStyle(document.body).lineHeight)]")
                    check(fs == 17 and abs(lh / fs - 1.7) < 0.01, f"body type {fs}px / {lh / fs:.2f}", failures)
                    check(not console_errors, f"no console/CSP errors {console_errors[:3]}", failures)
                    check(not foreign, f"no third-party requests {foreign[:3]}", failures)
                    shot = OUT / f"share-{name}.png"
                    page.screenshot(path=str(shot), full_page=True)
                    shots.append(shot)
                    ctx.close()

                print("[errors show source]")
                ctx = browser.new_context(viewport={"width": 1280, "height": 800})
                page = ctx.new_page()
                page.goto(f"{base}/share.php?token={seeded['broken_token']}")
                page.wait_for_selector("html[data-share-hydrated='1']", timeout=20000)
                err = page.locator(".doc-mermaid .doc-diagram-error")
                check(err.count() == 1 and err.inner_text().startswith("Diagram error: "), "mermaid error message", failures)
                check("A --> --> ((" in page.locator(".doc-mermaid pre").inner_text(), "mermaid source kept", failures)
                me = page.locator(".doc-math.doc-math-error")
                check(me.count() == 1 and "\\frac{1}{" in me.inner_text(), "math error keeps TeX source", failures)
                ctx.close()

                print("[no JS]")
                ctx = browser.new_context(viewport={"width": 390, "height": 844}, java_script_enabled=False)
                page = ctx.new_page()
                page.goto(url)
                check(page.locator("h1.share-title", has_text=TITLE).is_visible(), "no-JS title visible", failures)
                check("graph TD" in page.locator(".doc-mermaid").inner_text(), "no-JS mermaid source readable", failures)
                check(page.locator(".doc-math").first.inner_text() == "E = mc^2", "no-JS TeX source readable", failures)
                ctx.close()

                print("[404]")
                ctx = browser.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2)
                page = ctx.new_page()
                resp = page.goto(f"{base}/share.php?token={'0' * 32}")
                check(resp is not None and resp.status == 404, "bad token 404", failures)
                check(page.locator("p.share-message").inner_text() == UNAVAILABLE, "unavailable sentence", failures)
                check(page.locator("nav, [data-skin-comp]").count() == 0, "404 has no admin chrome", failures)
                bad2 = page.request.get(f"{base}/share.php?token=not-a-real-token-at-all")
                check(bad2.status == 404 and bad2.text() == page.request.get(f"{base}/share.php?token={'0' * 32}").text(),
                      "404 bodies identical", failures)
                check(bad2.headers.get("x-robots-tag") == "noindex, nofollow", "404 X-Robots-Tag", failures)
                shot = OUT / "share-404.png"
                page.screenshot(path=str(shot), full_page=True)
                shots.append(shot)

                print("[format=md]")
                md = page.request.get(f"{url}&format=md")
                check(md.status == 200, "md 200", failures)
                check(md.headers.get("content-type") == "text/markdown; charset=utf-8", "md content-type", failures)
                check(md.headers.get("content-disposition") == 'attachment; filename="quarterly-field-guide.md"', f"md disposition {md.headers.get('content-disposition')}", failures)
                check(md.text() == seeded["body"], "md body is current body_md", failures)
                check(md.headers.get("cache-control") == "private, no-store", "md Cache-Control", failures)
                check(md.headers.get("referrer-policy") == "no-referrer", "md Referrer-Policy", failures)

                print("[asset scope]")
                ok = page.request.get(f"{url}&asset={seeded['asset_id']}")
                check(ok.status == 200 and ok.headers.get("content-type") == "image/png", "referenced asset 200 image/png", failures)
                nope = page.request.get(f"{url}&asset={seeded['asset_id'] + 1}")
                check(nope.status == 404, "unreferenced asset 404", failures)
                ctx.close()
            finally:
                browser.close()
    finally:
        server.kill()
        server.wait(timeout=5)
        shutil.rmtree(tmp, ignore_errors=True)

    print()
    for s in shots:
        print(f"screenshot: {s}")
    if failures:
        print(f"\nFAILED ({len(failures)}):")
        for f in failures:
            print(f"  - {f}")
        return 1
    print("\nverify_share: all checks passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
