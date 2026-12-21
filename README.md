# Sanctum Docs

Self-hosted, agent-first documents for the Sanctum Productivity Suite: Markdown as the canonical source of truth, folders, comments, FTS5 search, revision history with optimistic locking, and an agent **proposals** inbox where agents propose and humans decide. PHP 8.3 + SQLite (WAL). No framework.

- **Board:** [DSC Tasks project #89](https://tasks.decisionsciencecorp.com/admin/project.php?id=89) (`Sanctum Productivity Suite`)
- **Architecture & build plan:** Tasks Doc #2066
- **Repo:** [github.com/sanctumos/docs](https://github.com/sanctumos/docs)

![Docs workspace in the hey skin](docs/screenshots/workspace-hey-desktop.png)

*Workspace (`hey` skin). Folder tree, Markdown document, proposal banner, companion bubble.*

## Licensing

- **All code** in this repository is licensed under the **GNU Affero General Public License v3.0 or later (AGPL-3.0-or-later)**. See [LICENSE](LICENSE).
- **All other content** (documentation, screenshots, and any non-code material) is licensed under **Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)**. See [LICENSE-DOCS](LICENSE-DOCS).

## Features

* **Documents** — folders, Markdown bodies, comments, attachments, public share links, `.md` export (PDF via print; DOCX one-way).
* **Editor** — View / Edit with **Write · Split · Preview** (Split from 1200px up); soft lease + optimistic `expected_version` (409 on conflict).
* **Search** — SQLite FTS5 across titles and bodies.
* **History** — every save is a revision; diff and restore create a new version.
* **Agents** — per-agent policies, proposals inbox (accept / reject / withdraw), signed webhooks + outbox.
* **Companion** — optional pull-bridge chat (`DOCS_COMPANION_ENABLED`, configurable name). The server never calls an LLM.
* **Python** — [`docs_sdk`](#python-sdk) (stdlib only) and an SMCP plugin with reader / proposer / admin profiles.

How to use the UI: [docs/user-guide.md](docs/user-guide.md). Operator docs: [docs/README.md](docs/README.md).

### Four Sanctum skins

`hey`, `ledger`, `brutalist`, `obsidian` — same slugs as Calendar, Notes, Tasks, CRM, and Invoicing. Chosen under *Settings → Appearance*. The public share page is deliberately neutral and ignores skins. Locked layout: [`docs/VISUAL-SPEC.md`](docs/VISUAL-SPEC.md).

## Screenshots

| | |
|---|---|
| ![Split edit](docs/screenshots/edit-split-hey-desktop.png) | ![Companion drawer](docs/screenshots/drawer-companion-hey-desktop.png) |
| Edit — Write / Split / Preview. | Drawer — Comments, History, companion tab. |
| ![Proposals](docs/screenshots/proposals-hey-desktop.png) | ![Agents](docs/screenshots/agents-hey-desktop.png) |
| Proposals inbox. | Agent policies. |
| ![Public share](docs/screenshots/share-public-hey-desktop.png) | ![Mobile](docs/screenshots/workspace-hey-mobile.png) |
| Public read-only share (skin-neutral). | Mobile workspace. |

Same workspace in the other skins:

| ledger | brutalist | obsidian |
|---|---|---|
| ![ledger](docs/screenshots/workspace-ledger-desktop.png) | ![brutalist](docs/screenshots/workspace-brutalist-desktop.png) | ![obsidian](docs/screenshots/workspace-obsidian-desktop.png) |

## Quick start (local)

```bash
composer install
php tools/bootstrap-admin.php   # creates admin; prints credentials once
php -S 127.0.0.1:8765 -t public
# open http://127.0.0.1:8765/admin/login.php
```

SQLite path defaults under the app data dir (see `docs/architecture.md`). No hostname / deploy story yet — GitHub only until hosting is ordered.

### Tests

```bash
vendor/bin/phpunit --testsuite unit,integration
php -d pcov.enabled=1 vendor/bin/phpunit --coverage-text --coverage-filter public/includes
python3 -m venv .venv && .venv/bin/pip install -e '.[dev]'
.venv/bin/python -m pytest tests/python -q --cov=docs_sdk --cov=smcp_plugin/docs
/root/projects/sanctum-tasks/.venv/bin/python tools/design-smoke/verify.py   # or any Playwright+Chrome venv
```

## Python SDK

```python
from docs_sdk import DocsClient

client = DocsClient(base_url="http://127.0.0.1:8765", api_key="…")
print(client.health())
docs = client.list_documents(folder_id=1)
```

SMCP plugin: `smcp_plugin/docs/` — tools are `docs__*`. Profiles: `docs_reader`, `docs_proposer` (default), `docs_admin`.

## Companion (optional)

Set `DOCS_COMPANION_ENABLED=1` and optionally `DOCS_COMPANION_NAME=Zephyr` (or any label). The UI shows an “Ask …” bubble and a drawer tab; `/admin/companion.php` is the full-page chat. A companion process polls `/companion-bridge/api/v1/*` with a per-user key that never appears in the browser DOM.

## Status

App through P6 is on `main`. Visual taste (**E**) is Mark’s. Hosting / DNS not started.
