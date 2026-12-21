# Sanctum Docs — HTTP API

Flat `.php` endpoints under `/api/`, plus the companion pull bridge under `/companion-bridge/api/v1/`. The Python client for all of this is [`docs_sdk`](#python-sdk); the SMCP tools are in [`smcp_plugin/docs`](../smcp_plugin/docs/README.md) and [agent-policies.md](agent-policies.md#smcp-tool-profiles).

## Conventions

| | |
|---|---|
| **Auth** | `X-API-Key: doc_…` or `Authorization: Bearer doc_…`. Keys in the query string are rejected (`400 auth.query_key_rejected`). Browser sessions also work; session writes need a CSRF token. |
| **Bodies** | `POST` takes a JSON object (or form fields). `GET` takes query parameters. Booleans accept `true/false/1/0`. Upload is `multipart/form-data`. |
| **Success** | `{"success": true, <payload keys…>, "data": {<same payload>}, "meta": {…}}`. Listings add `meta.count`. Created resources answer `201`. |
| **Error** | `{"success": false, "error": "<message>", "error_object": {"code": "document.not_found", "message": "…", "details": {…}}, <extra keys…>}` |
| **`health.php`** | The one unenveloped endpoint: `{"status":"ok","app":"sanctum-docs","version":…,"db_ok":true,"fts5_ok":true,"time_utc":…}`; `503` when the DB or FTS5 is unavailable. |
| **Timestamps** | UTC, ISO-8601 (`2026-12-21T10:00:00Z`). |
| **Sizes** | `body_md` ≤ 2,000,000 bytes; titles ≤ 300 chars. |

### Status codes

| Status | Meaning | SDK exception |
|---|---|---|
| `400` | Validation (`validation.*`), malformed JSON (`request.invalid_json`) | `DocsApiError` |
| `401` | Missing / invalid / revoked key (`auth.required`, `auth.invalid_api_key`) | `DocsAuthError` |
| `403` | Agent policy (`policy.*`), admin- or human-only endpoint (`auth.forbidden`, `auth.human_required`) | `DocsPolicyDeniedError` |
| `404` | Not found (`document.not_found`, `folder.not_found`, …) | `DocsNotFoundError` |
| `405` | Wrong HTTP method (`request.method_not_allowed`) | `DocsApiError` |
| `409` | **Optimistic lock** (`document.version_conflict`, `proposal.stale`) → `DocsVersionConflictError`. Other conflicts (`document.slug_exists`, `document.trashed`, `lease.held`, `lease.not_held`, `folder.exists`, `folder.not_empty`, `proposal.not_pending`, …) → `DocsApiError`. | see left |
| `429` | Rate limited (`share`, `upload`, `export`, proposals); `Retry-After` header + `details.retry_after` when the limiter supplies them | `DocsRateLimitError` (`.retry_after`) |
| `5xx` | `server.error` | `DocsApiError` |

### Optimistic locking (409)

Every document write is versioned. `update-document.php` **requires** `expected_version`; a mismatch never overwrites and answers:

```json
{"success": false, "error": "Document has been changed since you loaded it.",
 "error_object": {"code": "document.version_conflict", "message": "…",
                  "details": {"expected_version": 3, "current_version": 5}},
 "document": {"id": 7, "version": 5, "body_md": "…", "…": "…"},
 "expected_version": 3, "current_version": 5}
```

The SDK raises `DocsVersionConflictError` with `.live_document`, `.current_version`, `.expected_version`. Re-read, merge, retry with the new version (or, as an agent, submit a proposal). A **lease held by someone else never blocks a correct save** — the lease is advisory.

## Python SDK

```python
from docs_sdk import DocsClient, DocsVersionConflictError

docs = DocsClient("https://docs.example.com", api_key="doc_…")
doc = docs.create_document("Runbook", "# Runbook\n")["document"]
try:
    docs.update_document(doc["id"], doc["version"], body_md="# Runbook\nStep 1\n")
except DocsVersionConflictError as e:
    print(e.live_document["version"])
```

Stdlib only (`urllib`). Install from the repo root: `pip install -e .` (dev: `pip install -e '.[dev]'`). Binary endpoints return a `Download(content, content_type, filename)`.

## Endpoints

"Policy" shows what an **agent** account needs (humans are never restricted by policy; see [agent-policies.md](agent-policies.md)): **R** = any level incl. `read_only`, **P** = `propose` or above, **F** = `full_manage`. **Admin** = human admin only.

### Health & identity

| Endpoint | Method | Params | Policy / auth | SDK |
|---|---|---|---|---|
| `health.php` | GET | — | none | `health()` |
| `session-login.php` | POST | `username` (or `email`), `password` | none (browser session; sets cookie + CSRF) | — |
| `session-logout.php` | POST | — | session | — |
| `session-me.php` | GET | — | session only; returns `user` + `csrf_token` | — |

The three `session-*` endpoints serve the browser UI; the SDK authenticates with API keys only.

### Users, API keys, audit

| Endpoint | Method | Params | Auth | SDK |
|---|---|---|---|---|
| `list-users.php` | GET | `account_type` (`human`\|`agent`), `include_disabled` | Admin | `list_users()` |
| `create-user.php` | POST | `username`, `email`, `password`, `role`, `account_type`, `display_name` | Admin (duplicate username or email is rejected) | `create_user()` |
| `update-user.php` | POST | `user_id` (default: self), `display_name`, `timezone`, `skin_slug`, `password`; admin-only: `email`, `role`, `status`, `must_change_password` | self or Admin (`400 validation.self_lockout` if an admin demotes/disables self) | `update_user()` |
| `create-api-key.php` | POST | `name` (≤100), `user_id`, `scopes[]` | self, or Admin for another user. `201`; plaintext at `api_key.api_key`, **shown once** | `create_api_key()` |
| `list-api-keys.php` | GET | `user_id`, `all` (admin) | self or Admin | `list_api_keys()` |
| `revoke-api-key.php` | POST | `key_id` (alias `id`) | owner or Admin | `revoke_api_key()` |
| `list-audit-logs.php` | GET | `actor_user_id`, `action`, `entity_type`, `entity_id`, `limit`, `offset` | Admin | `list_audit_logs()` |

### Folders

Folders form a tree (`parent_id`); each has a unique `slug` among siblings and a derived `directory_path`. New documents without a `folder_id` land in the auto-created **Unfiled** folder.

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-folders.php` | GET | `parent_id`, `directory_path` | R | `list_folders()` |
| `create-folder.php` | POST | `name`, `parent_id`, `slug` → `201 {folder}` | F | `create_folder()` |
| `update-folder.php` | POST | `id`, `name`, `slug`, `parent_id` (move) | F (both source and target) | `update_folder()` |
| `delete-folder.php` | POST/DELETE | `id` → `{deleted, folder}`; `409 folder.not_empty` unless no child folders and no documents (trash included) | F | `delete_folder()` |

### Documents

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-documents.php` | GET | `folder_id`, `directory_path`, `include_trashed`, `include_body`, `limit`, `offset` | R | `list_documents()` |
| `get-document.php` | GET | `id`, or `folder_id` + `slug`; `include_trashed` → `{document}` (with `body_md`, `version`, `lease`) | R | `get_document()`, `get_document_by_slug()` |
| `create-document.php` | POST | `title`, `body_md`, `folder_id`, `slug`, `change_summary` → `201 {document}` at version 1. A derived slug gets `-2`, `-3` on collision; an explicit slug collision is `409 document.slug_exists` | F | `create_document()` |
| `update-document.php` | POST | `id`, **`expected_version`**, and any of `title`, `body_md`, `slug`, `folder_id` (move), `change_summary` | F | `update_document()`, `append_document()` |
| `delete-document.php` | POST/DELETE | `id` → moves to **trash** (`document.trashed` event) | F | `delete_document()` |
| `restore-document.php` | POST | `id` (`409 document.not_trashed`) | F | `restore_document()` |

Documents are Markdown (`body_md`) — the canonical source of truth. There is no import endpoint; export is one-way ([below](#attachments-export-sharing-rendering)).

### Soft edit lease

A lease marks "someone is editing" for 5 minutes (`DOCS_LEASE_TTL_SECONDS = 300`). It is advisory: it never blocks `update-document.php`.

| Endpoint | Method | Params | Notes | SDK |
|---|---|---|---|---|
| `acquire-document-lease.php` | POST | `id`, `force` | `409 lease.held` (holder in the response's `lease`) unless `force` ("Edit anyway") | `acquire_lease()` |
| `renew-document-lease.php` | POST | `id` | `409 lease.not_held` if you hold no active lease | `renew_lease()` |
| `release-document-lease.php` | POST | `id` | idempotent; only the holder (or a human admin) may release an active lease | `release_lease()` |

All three answer `{document, lease}` where `lease = {active, locked_by, lock_expires_at, …}`.

### Revisions

Every write stores a revision (`version`, `body_md`, `change_summary`, author). Revisions are immutable.

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-document-revisions.php` | GET | `id`, `include_body`, `limit` (default 50), `offset` | R | `list_revisions()`, `get_revision()` |
| `diff-document-revisions.php` | GET | `id`, `from`, `to` (versions) | R | `diff_revisions()` |
| `restore-document-revision.php` | POST | `id`, `version`, `expected_version` → writes a **new** version with the old content | F | `restore_revision()` |

### Comments

Comments are plain Markdown threads on a document; they are not versioned with the body.

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `list-document-comments.php` | GET | `document_id`, `include_resolved`, `include_trashed`, `html` | R | `list_comments()` |
| `create-document-comment.php` | POST | `document_id`, `body_md` → `201 {comment}` | P | `create_comment()` |
| `resolve-document-comment.php` | POST | `id` | P | `resolve_comment()` |
| `reopen-document-comment.php` | POST | `id` | P | `reopen_comment()` |
| `delete-document-comment.php` | POST | `id` | P | `delete_comment()` |

`read_only` agents get `403 policy.comment_denied`.

### Search

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `search.php` | GET | `q`, `folder_id`, `folder`, `title`, `limit` (≤100, default 20), `offset`, `snippets_only` | R | `search()` |

SQLite FTS5 with bm25 ranking over **live (non-trashed)** documents. `q` also accepts `folder:<name>` and `title:<text>` tokens; a trailing `*` on a word is a prefix search; FTS operators are inert. Items never contain the body — they carry a snippet (HTML-escaped with `<mark>` highlights, or a ~200-char plain excerpt when `snippets_only=true`). Response: `items` (alias `results`) + `meta.{total,count,query,filters}`.

### Agent policies (admin)

| Endpoint | Method | Params | SDK |
|---|---|---|---|
| `list-agent-policies.php` | GET | `agent_user_id` → `{policies}` | `list_agent_policies()` |
| `get-agent-policy.php` | GET | `agent_user_id`, `folder_id` → `{policy (row or null), effective_level}` | `get_agent_policy()` |
| `set-agent-policy.php` | POST | `agent_user_id`, `level` (`read_only`\|`propose`\|`full_manage`), `folder_id` (override), `max_proposals_per_hour`, `allow_public_share` | `set_agent_policy()` |

All **Admin** (human admin). Setting a policy for a non-agent account is `400 validation.not_agent`. See [agent-policies.md](agent-policies.md).

### Proposals (inbox)

An agent without canonical write access **proposes** an edit; a human accepts or rejects it. One proposal per action — there is deliberately no bulk accept/reject. Types: `patch` (`proposed_body_md` is a unified diff, applied to the base version) and `replace` (full Markdown). Statuses: `pending` → `accepted` | `rejected` | `withdrawn`.

| Endpoint | Method | Params | Who | SDK |
|---|---|---|---|---|
| `create-proposal.php` | POST | `document_id`, `proposal_type`, `base_version`, `proposed_body_md`, `proposed_title`, `rationale` (≤2000) → `201 {proposal}` | P (`403 policy.proposal_denied` for `read_only`; `429 proposal.rate_limited`) | `create_proposal()` |
| `list-proposals.php` | GET | `document_id`, `status`, `include_body`, `limit` (≤500, default 100), `offset`; pending first | any authed | `list_proposals()` |
| `get-proposal.php` | GET | `id` | any authed | `get_proposal()` |
| `accept-proposal.php` | POST | `id`, `change_summary`; **accept with edits**: `body_md` + `expected_version` (+ `title`) → `{proposal, document}` | human only (`403 auth.human_required`) | `accept_proposal()` |
| `reject-proposal.php` | POST | `id`, `review_note` | human only | `reject_proposal()` |
| `withdraw-proposal.php` | POST | `id` | the author, while pending (`403 proposal.not_author`) | `withdraw_proposal()` |

Conflicts: `409 proposal.stale` (document moved past `base_version`; carries `current_version`), `409 proposal.patch_failed` (diff does not apply cleanly), `409 proposal.not_pending`, `409 document.trashed`. Accepting *with edits* skips the stale check but enforces `expected_version` (`409 document.version_conflict`). `comment`-type proposals cannot be created through the API (`proposal.type_not_allowed`).

### Outbox & webhooks

A transactional outbox records changes in the same transaction as the change. Payloads carry ids, `version`, `title`, `folder_id` and the actor — **never the full body**. Event types: `document.created`, `document.updated`, `document.trashed`, `document.restored`, `proposal.submitted`, `proposal.accepted`, `proposal.rejected`, `proposal.withdrawn`.

| Endpoint | Method | Params | Who | SDK |
|---|---|---|---|---|
| `list-outbox.php` | GET | `since_id` (exclusive), `event_type`, `unacked`, `limit` (1–200, default 50) → `{events}` + `meta.{count,last_id}`, oldest first | any authed | `list_outbox()` |
| `ack-outbox.php` | POST | `event_id` (alias `id`); idempotent (first ack wins) | any authed | `ack_outbox()` |
| `list-webhooks.php` | GET | — | Admin | `list_webhooks()` |
| `create-webhook.php` | POST | `url`, `events[]` (empty = `*`), `name`, `is_active` → `201`; the signing `secret` (`whsec_…`) is returned **once** | Admin | `create_webhook()` |
| `update-webhook.php` | POST/PUT/PATCH | `id`, `url`, `events`, `name`, `is_active` | Admin | `update_webhook()` |
| `delete-webhook.php` | POST/DELETE | `id` → `{deleted, id}` | Admin | `delete_webhook()` |

Deliveries are pushed by `php tools/dispatch-outbox.php` (cron-safe, flock'd; up to 6 attempts with backoff). Each POST carries `X-Docs-Event`, `X-Docs-Timestamp` and `X-Docs-Signature: sha256=<hex>` — HMAC-SHA256 of the raw JSON body with the webhook secret.

### Attachments, export, sharing, rendering

| Endpoint | Method | Params | Policy | SDK |
|---|---|---|---|---|
| `upload-attachment.php` | POST (multipart) | `document_id`, file field `file` — PNG, JPEG, GIF or WebP only; `201 {attachment}`; 60/h per user | F | `upload_attachment()` |
| `list-attachments.php` | GET | `document_id` | R | `list_attachments()` |
| `get-asset.php` | GET | `id` → image bytes (`inline`, `nosniff`, sandbox CSP) | R | `download_asset()` |
| `delete-attachment.php` | POST | `id` | F | `delete_attachment()` |
| `export-document.php` | GET | `document_id`, `format` = `md` \| `docx`; attachment download; 30/h per user; `409 document.trashed` | R | `export_document()` |
| `share-document.php` | POST | `document_id`, `expires_in_hours` (1–8760) or `expires_at`; none = never expires; calling again rotates the link; 60/h per user | human, or agent with `propose`+ **and** `allow_public_share` | `share_document()` |
| `revoke-share.php` | POST | `document_id` | same as share | `revoke_share()` |
| `list-shares.php` | GET | — | any authed | `list_shares()` |
| `render-markdown.php` | POST | `body_md`, `mode` (`admin` default \| `public`), `collect_toc` → `{html, toc?}` | any authed | `render_markdown()` |

Export is **one-way** (Markdown / DOCX). There is no import and no PDF. Public shares are read-only pages at `/share.php?token=<token>` (add `&format=md` for raw Markdown, `&asset=<id>` for images the current body references); unknown, expired, revoked and trashed tokens all answer the same neutral 404.

## Companion bridge

`/companion-bridge/api/v1/*.php` — the configurable pull bridge for a companion agent. It is **off** unless `DOCS_COMPANION_ENABLED=1`. The bridge never calls out: the companion *polls*. Client: `CompanionBridgeClient` (or `DocsClient.companion(token)`); auth is always `Authorization: Bearer <token>`.

| Endpoint | Method | Params | Bearer token | SDK |
|---|---|---|---|---|
| `health.php` | GET | — → `{status, app, enabled, db_ok}` (`503` when the bridge DB is down) | none | `health()` |
| `poll.php` | GET | `since_id`, `limit` (≤100, default 20) → `{messages, next_since_id}`; each message carries the document context | poller | `poll()` |
| `ack.php` | POST | `ids[]` (alias `message_ids`) → `{acked}` | poller | `ack()` |
| `reply.php` | POST | `thread_id`, `body` (≤64 KiB), `in_reply_to_id`, `metadata` → `201 {message}` | poller | `reply()` |
| `threads.php` | GET / POST | POST: `title` → `201 {thread}` | human's companion token (or session) | `list_threads()`, `create_thread()` |
| `messages.php` | GET / POST | GET: `thread_id`, `after_id`, `limit`. POST: `body` (≤16 KiB), `thread_id`, `context` → `201`; 30 messages / minute / user | human's companion token (or session) | `list_messages()`, `send_message()` |

*Poller* tokens: `DOCS_COMPANION_POLL_KEY` (or the stored `companion_poll_key` setting), or the companion **agent**'s hidden `companion_bridge` API key. *User* tokens: a human's hidden `companion_bridge` key. Hidden keys never appear in `list-api-keys.php`.

## Browser routes (not API)

`/` and `/admin/*.php` (workspace, document, history, proposals, agents, settings, companion, export) are the human UI; `/share.php` is the public share page. They are not part of the SDK surface.
