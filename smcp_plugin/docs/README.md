# Docs SMCP plugin

MCP/SMCP tools for the Sanctum Docs API. Tool names are `docs__<command>`. The active **profile** decides which tools an agent is shown; the server's agent policy decides what the API key may do. Configure both.

## Setup

```bash
export DOCS_API_BASE_URL=https://docs.example.com
export DOCS_SMCP_API_KEY=<agent API key>
export DOCS_TOOL_PROFILE=docs_proposer    # default; matches the `propose` policy level
```

## Usage

```bash
python -m smcp_plugin.docs.plugin --describe
python -m smcp_plugin.docs.plugin call docs__search '{"q": "ledger"}'
```

From Python:

```python
from smcp_plugin.docs.plugin import get_tools, call_tool
get_tools(profile="docs_reader")
call_tool("docs__create-proposal", {"document_id": 7, "proposal_type": "replace",
                                    "base_version": 3, "proposed_body_md": "# New text"})
```

`call_tool` never raises: it returns `{"status": "success", ...}` or `{"status": "error", "error_type": ...}`. A 409 version conflict comes back as `error_type: "version_conflict"` with `live_document` and `current_version`.

## Profiles

| Profile | Matches policy | Tools (summary) |
|---|---|---|
| `docs_reader` | `read_only` | search, list/get documents and folders, revisions, diffs, comments (read), attachments, export, render, proposals (read) |
| `docs_proposer` | `propose` (default) | reader + create/withdraw proposals, create/resolve/reopen/delete comments |
| `docs_admin` | `full_manage` / human admin | everything: document and folder writes, leases, attachments, shares, proposal decisions, policies, users, audit log, webhooks, outbox |
| `companion_docs` | companion lane | proposer + outbox polling; proposes edits, never silently overwrites |

Invariants: `docs_reader ⊂ docs_proposer ⊂ docs_admin`. Only `docs_admin` decides proposals (the server additionally requires a human account). A tool outside the active profile is refused before any HTTP request.

Full matrix: [docs/agent-policies.md](../../docs/agent-policies.md). HTTP surface: [docs/api.md](../../docs/api.md).

## License

Code: AGPL-3.0-or-later ([LICENSE](../../LICENSE)). This README: CC BY-SA 4.0 ([LICENSE-DOCS](../../LICENSE-DOCS)).
