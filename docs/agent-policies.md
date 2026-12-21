# Agent policies, proposals, outbox & SMCP tool profiles

Agents (`account_type = agent`) never get ambient authority over a document. What an agent may do is one of **three levels** stored in `agent_policies.level`; humans are never restricted by this engine. Endpoint details are in [api.md](api.md).

## The 3-level matrix

Levels are ordered; each includes everything below it.

| Rank | Level (API / DB) | May | Canonical documents changed? |
|---|---|---|---|
| 1 | `read_only` | read folders, documents, revisions, diffs, comments, attachments; search; export; render | never |
| 2 | `propose` ★ default | + comment (create / resolve / reopen / delete), submit **proposals** (`patch` / `replace`), withdraw their own | never directly — a human accepts |
| 3 | `full_manage` | + create / edit / trash / restore documents, restore revisions, manage folders and attachments, share (with `allow_public_share`) | yes — every change versioned and audit-logged |

★ Every agent without a policy row resolves to `propose`: it can read and suggest, but is *structurally* unable to silently overwrite human prose. "Disabled" is the account's `status`, not a level.

Enforced server-side (`403` unless stated):

| Action | Min level | Denial code |
|---|---|---|
| read, list, search, export, render | 1 | — |
| comment | 2 | `policy.comment_denied` |
| submit proposal | 2 | `policy.proposal_denied` |
| create / update / delete / restore documents and folders, upload / delete attachments, restore revisions | 3 | `policy.write_denied` |
| share / revoke share | 2 **and** `allow_public_share` | `policy.share_denied` |
| accept / reject proposals | human account only | `auth.human_required` |
| users, API keys of others, audit log, policies, webhooks | human admin only | `auth.forbidden` |

Extra knobs per policy row:

- `max_proposals_per_hour` (default 60): exceeding it answers `429 proposal.rate_limited`.
- `allow_public_share` (default `false`): a `propose` or `full_manage` agent still needs this to create share links.

## Per-folder override precedence

`set-agent-policy.php` with a `folder_id` creates an **override** for that folder. The effective level for `(agent, folder)` resolves, first match wins:

1. the exact folder override
2. the agent's global row (`folder_id IS NULL`)
3. the safe fallback `propose`

There is no inheritance from parent folders: an override applies to documents whose `folder_id` is exactly that folder. `allow_public_share` resolves the same way, except that *no row at all* means denied. Check what applies with `get-agent-policy.php?agent_user_id=…&folder_id=…` (returns the stored row and `effective_level`). Moving a document between folders is checked against both the source and the target folder.

```python
docs.set_agent_policy(agent_id, "full_manage")                    # global
docs.set_agent_policy(agent_id, "read_only", folder_id=journal)   # pinned read-only in one folder
docs.get_agent_policy(agent_id, folder_id=journal)["effective_level"]   # "read_only"
```

## Proposals

The workflow for an agent below `full_manage`:

1. **Read** the document and note its `version`.
2. **Submit** `create-proposal.php`: `document_id`, `proposal_type`, `base_version`, `proposed_body_md`, optional `proposed_title` and `rationale`.
   - `replace`: `proposed_body_md` is the full new Markdown.
   - `patch`: `proposed_body_md` is a **unified diff** against the base version; the server applies it and stores the resulting text. A diff that does not apply cleanly is `409 proposal.patch_failed`.
   - A `base_version` older than the live version is `409 proposal.stale` — re-read and resubmit.
3. A human reviews it in the **Proposals** inbox (or via the API):
   - **accept** → applied as the document's next version, `change_summary` defaults to *"Accepted <agent>'s <type>"*. If the document moved on since `base_version` the accept is `409 proposal.stale`; the human can instead **accept with edits** (`body_md` + `expected_version`), which saves the reviewed text on top of the live version.
   - **reject** (with optional `review_note`).
   - The author may **withdraw** a still-pending proposal.
4. The agent learns the result from `get-proposal.php` or from the outbox (`proposal.accepted` / `proposal.rejected` / `proposal.withdrawn`).

There is deliberately no bulk accept or reject: one proposal per human action. `comment` proposals are never created through the API.

## Outbox

Every document or proposal change writes an event to `outbox_events` in the same transaction. Agents (and companions) **poll** `list-outbox.php?since_id=<last seen>&unacked=true`, process, then `ack-outbox.php` — acks are idempotent. Events carry ids, `version`, `title`, `folder_id` and the actor, never the full body: fetch the document (policy permitting) when you need the text.

```python
for ev in docs.list_outbox(unacked=True, limit=50)["events"]:
    handle(ev)               # ev["event_type"], ev["entity_type"], ev["entity_id"], ev["payload"]
    docs.ack_outbox(ev["id"])
```

For push delivery, admins create **webhooks** (`create-webhook.php`; `X-Docs-Signature: sha256=<hmac>` of the raw body). Delivery runs from `php tools/dispatch-outbox.php` on a cron.

## Leases and concurrency for agents

Lease endpoints have no policy check of their own (any authenticated account may take, renew and release one); the SMCP plugin only *shows* the lease tools in `docs_admin`. Agents with `full_manage` should `acquire_lease` before a multi-step edit and `release_lease` after, but the lease is advisory: correctness comes from `expected_version`. On `DocsVersionConflictError`, re-read the live document, merge, retry — or fall back to a proposal.

## SMCP tool profiles

The plugin ([`smcp_plugin/docs`](../smcp_plugin/docs/README.md)) exposes tools named `docs__<command>`. A **profile** chooses which tools an agent is *shown*; it is a convenience layer only — the server still enforces the key's identity and policy on every request. Profiles map 1:1 onto the policy levels:

| Profile | Policy level | Tools |
|---|---|---|
| `docs_reader` | `read_only` | `search`, `list-folders`, `list-documents`, `get-document`, `get-document-by-slug`, `list-revisions`, `get-revision`, `diff-revisions`, `list-comments`, `list-attachments`, `download-asset`, `export-document`, `render-markdown`, `list-proposals`, `get-proposal`, `health` |
| `docs_proposer` ★ default | `propose` | reader + `create-proposal`, `withdraw-proposal`, `create-comment`, `resolve-comment`, `reopen-comment`, `delete-comment` |
| `docs_admin` | `full_manage` / human admin | everything: document + folder writes, `append-document`, leases, `restore-revision`, attachments, shares, `accept-proposal`, `reject-proposal`, policies, users, audit log, webhooks, outbox |
| `companion_docs` | companion lane | proposer + `list-outbox`, `ack-outbox` — proposes edits, never overwrites |

Invariant: `docs_reader ⊂ docs_proposer ⊂ docs_admin`. Select with `DOCS_TOOL_PROFILE`; a tool outside the active profile is refused before any HTTP request. `call_tool` never raises — errors come back as `{"status": "error", "error_type": …}` with `version_conflict` (plus `live_document`), `policy_denied`, `rate_limited` (`retry_after`), `authentication_error` or `not_found`.
