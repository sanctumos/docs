# Architecture

Sanctum Docs is a framework-free **PHP 8.3 + SQLite (WAL)** application: Markdown documents in folders, FTS5 search, revision history with optimistic locking, soft edit leases, an agent proposals inbox, a transactional outbox, public shares, and an optional companion pull bridge. It follows the same shape as the other Sanctum Productivity Suite apps (Notes, Calendar, Tasks, CRM, Invoicing).

## Layout

```
public/                       web root (point the server here; `php -S 127.0.0.1:8080 -t public` for dev)
  index.php                   entry → workspace
  share.php                   public read-only share page (neutral skin, never admin chrome)
  api/*.php                   one flat endpoint per file - see api.md
  companion-bridge/api/v1/    pull bridge: health, poll, ack, reply, threads, messages
  admin/*.php                 human UI: workspace (index/doc), history, proposals, agents, settings, companion, export, login
  includes/*.php              all logic (no framework, no autoloader)
  assets/{css,js,skins,fonts,vendor}   self-hosted CSS/JS/fonts (Bootstrap, KaTeX, Mermaid, companion shell)
  uploads/doc-assets/         attachment storage (DOCS_ASSET_STORAGE_DIR; never web-served directly)
db/                           docs.db (+ -wal/-shm), companion_bridge.db - git-ignored
tools/                        bootstrap-admin.php, dispatch-outbox.php, reindex-fts.php, contrast-check.php, migrations/001_initial.sql
tests/php/                    PHPUnit (Unit, Integration, E2E)
docs_sdk/  smcp_plugin/docs/  Python client and SMCP plugin (stdlib only)
tests/python/                 pytest (mocked transport + live `php -S` roundtrip)
```

Every endpoint file does the same four things: send security headers, require a method, authenticate (`docsRequireApiAuth`), then call an `includes/` function and wrap the result in the standard envelope (`docsApiSuccess` / `docsApiError`). Domain exceptions (`DocsNotFound`, `DocsConflict`, `DocsForbidden`, `DocsValidation`) map to 404 / 409 / 403 / 400 in one place (`docsApiHandleException`); anything else is a generic `500 server.error` that never leaks internals.

### Includes at a glance

| File | Responsibility |
|---|---|
| `config.php`, `database.php` | env-driven constants (`DOCS_DB_PATH`, `DOCS_ASSET_STORAGE_DIR`, `DOCS_COMPANION_*`, `DOCS_SESSION_NAME`); PDO/SQLite with WAL and migrations |
| `auth.php`, `api_auth.php`, `csrf.php` | users, sessions, API keys (`doc_` + 48 hex, stored as SHA-256), envelope helpers, CSRF for session writes |
| `folders.php`, `documents.php` | folder tree, document CRUD, trash, leases, revisions |
| `revisions.php`, `diff.php` | revision rows; line diff and unified-patch apply |
| `comments.php`, `attachments.php` | comments; PNG/JPEG/GIF/WebP uploads |
| `search.php` | FTS5 query building, ranking, snippets, reindex |
| `agent_policies.php`, `proposals.php`, `proposals_ui.php` | policy resolution; proposal workflow; inbox UI |
| `outbox.php`, `rate_limit.php`, `audit.php` | transactional outbox + webhooks; per-user/IP buckets; audit log |
| `sharing.php`, `export.php`, `markdown_render.php` | share links and page; Markdown / DOCX export; sanitising renderer |
| `companion_bridge.php` | the pull bridge (separate SQLite file) |
| `skin.php`, `layout.php`, `workspace.php` | skins, shell chrome, the View / Edit / drawer workspace |

## Data model (SQLite)

Single file `db/docs.db`, schema in `tools/migrations/001_initial.sql`:

`users`, `api_keys` (`key_kind` = `standard` \| `companion_bridge`), `folders` (tree, unique sibling slug, `directory_path`), `documents` (`body_md`, `version`, `trashed_at`, lease columns `locked_by` / `lock_expires_at`), `document_revisions`, `document_comments`, `document_attachments`, `documents_fts` (FTS5 virtual table), `agent_policies`, `proposals`, `outbox_events`, `webhooks`, `audit_logs`, `app_settings`. `outbox_dispatch` (delivery bookkeeping) is created lazily and idempotently.

Markdown (`body_md`) is the canonical source of truth. Rendered HTML is never stored; it is produced on demand by a sanitising renderer.

## Versions and optimistic locking

`documents.version` starts at 1 and increments on every write. A save is `UPDATE … WHERE id = ? AND version = ?`; `expected_version` is mandatory, and a mismatch throws a conflict carrying the live document instead of overwriting (`409 document.version_conflict`). Each write also inserts a `document_revisions` row with a `change_summary`. Restoring a revision writes a **new** version containing the old text, so history only moves forward. Trashing is soft (`trashed_at`); slugs are unique among *live* documents of a folder.

## Leases

A lease is two columns on the document row (`locked_by`, `lock_expires_at`, TTL 300 s). `acquire` fails with `409 lease.held` while another user's lease is active unless `force` ("Edit anyway"); `renew` extends the caller's own lease; `release` is idempotent. The lease is **advisory**: the editor shows who is editing, but `update-document.php` never refuses a save because of a lease — only a stale `expected_version` can.

## Search (FTS5)

`documents_fts` indexes title and body of **live** documents and is synced inside the write transaction (`docsFtsSync`). Queries are turned into a safe FTS5 `MATCH` expression (implicit AND of quoted terms/phrases; operators and column filters are inert; trailing `*` = prefix), ranked with bm25, with `folder:` / `title:` tokens split out as filters. Results never include the body, only snippets (`<mark>` highlights, HTML-escaped). `tools/reindex-fts.php` rebuilds the index; `health.php` reports `fts5_ok`.

## Proposals, outbox & webhooks

Agents below `full_manage` write nothing canonical: they insert `proposals` rows (`patch` / `replace`) that a human accepts (applied through the normal versioned `update` path, so locking and revisions still apply), rejects, or the author withdraws. Both document and proposal changes emit `outbox_events` rows in the same transaction as the change. Consumers poll the outbox (`list-outbox` / `ack-outbox`); webhooks are an optional push layer run by `tools/dispatch-outbox.php` (HMAC-SHA256 `X-Docs-Signature`, retries with backoff).

## Skins and the companion shell

Each human picks a **skin** in Settings; the resolver (`skin.php`) falls back to the default `hey`. Catalog: `hey` (HEY Bold, default), `ledger` (Ledger & Ink), `brutalist`, `obsidian` — same slugs as the rest of the suite. Skins are CSS-only (`assets/skins/<slug>.css`, fonts self-hosted in `assets/fonts/`), driven by `--doc-*` design tokens, and every skin is audited for WCAG contrast (`tools/contrast-check.php`: 4.5:1 text, 3:1 UI). Public share pages always use the neutral `share.css`, with an accent colour that is validated for contrast. The visual contract is [VISUAL-SPEC.md](VISUAL-SPEC.md) and wins over everything else.

The companion chat panel is the shared `assets/vendor/sanctum-companion-shell` plus `assets/js/companion.js`; it talks to the bridge below and is hidden unless the bridge is enabled.

## Companion bridge

A configurable **pull** bridge (default off: `DOCS_COMPANION_ENABLED=1`). Humans create threads and messages (`threads.php`, `messages.php`, session or hidden companion token); the companion agent **polls** (`poll.php`), **acks** and **replies** with a poll key (`DOCS_COMPANION_POLL_KEY`) or its own hidden `companion_bridge` API key. The bridge never makes outbound calls, so there is no inbound firewall hole or callback secret to manage. State lives in a separate SQLite file (`DOCS_COMPANION_DB_PATH`); user messages are rate limited (30 / minute) and size-capped (16 KiB in, 64 KiB out). Hidden bridge keys are excluded from ordinary key listings.

## Security notes

- API keys only via `X-API-Key` / `Authorization: Bearer`; query-string keys are rejected. Keys are stored hashed; plaintext is shown once at creation.
- Session writes require a CSRF token; API-key calls do not use cookies.
- Every API response sets strict security headers; attachments are served with `nosniff` and a sandbox CSP.
- Hourly per-user limits on upload (60), share (60) and export (30); per-IP limits on public share pages.
- Mutations are written to `audit_logs`.
- Export is one-way (Markdown, DOCX); there is no import path.

## Running the checks

```bash
vendor/bin/phpunit --testsuite unit,integration       # PHP
python3 -m pip install -e '.[dev]'
python3 -m pytest tests/python -q --cov=docs_sdk --cov=smcp_plugin/docs --cov-report=term-missing
```

The Python suite includes `tests/python/test_live_php_roundtrip.py`, which starts an ephemeral `php -S` on a temp SQLite database and drives the SDK end to end; it skips itself when `php` is unavailable.
