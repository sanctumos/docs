# Sanctum Docs — user guide

How to write documents, review agent proposals, and share read-only links. API details: [api.md](api.md). Policy levels: [agent-policies.md](agent-policies.md).

Screenshots below are from a local run of this repo. They are **CC BY-SA 4.0** (see [LICENSE-DOCS](../LICENSE-DOCS)).

## Sign in

1. Open `/admin/login.php`.
2. Sign in with the username and password from `tools/bootstrap-admin.php`.
3. You land on the Docs home. The top bar is **Docs**, **Proposals** (pending count), **Agents**, then **Settings** and your name.

![Login](screenshots/login-hey-desktop.png)

On a phone the chrome collapses; use the bottom bar for navigation and search.

## The workspace

![Docs workspace, hey skin](screenshots/workspace-hey-desktop.png)

*Folder tree on the left, document in the center. A proposal banner appears when agents have pending work on this doc.*

- Expand folders in the tree; click a document to open it in **View**.
- **Search (⌘K)** finds titles and bodies (FTS5).
- **Edit** opens Write / Split / Preview.
- The drawer (Comments · History · companion) opens from the toolbar icons.
- **Share** creates a public read-only link. **⋯** has export and more.

Mobile:

![Mobile workspace](screenshots/workspace-hey-mobile.png)

### Edit modes

![Split edit](screenshots/edit-split-hey-desktop.png)

*Write · Split · Preview. Split is available from about 1200px wide; narrower viewports fall back to Write.*

Save is automatic with a soft lease. If someone else saved first, you get a conflict (version mismatch) instead of a silent overwrite.

### Comments, history, companion

![Companion drawer](screenshots/drawer-companion-hey-desktop.png)

*Drawer tabs: Comments, History, and the companion (name comes from settings — here Zephyr).*

- **Comments** — threaded notes on the document.
- **History** — revisions; compare and restore (restore writes a *new* version).
- **Companion** — optional chat when enabled. It can send a ± patch into **Proposals**.

## Proposals

Agents do not silently overwrite your documents. Their work waits in **Proposals**.

![Proposals inbox](screenshots/proposals-hey-desktop.png)

Accept, reject, or withdraw one at a time. Only a **human** can accept. Agents get `403` if they try.

## Agents

![Agent policies](screenshots/agents-hey-desktop.png)

Set what each agent may do (read, propose, manage). Defaults are conservative — propose into the inbox, not direct edit.

## Share links

![Public share](screenshots/share-public-hey-desktop.png)

*Public read-only page. Neutral styling — ignores your skin. Mermaid and math render when present.*

Create a link from **Share** on a document. Revoke it anytime; the old URL then 404s.

## Skins

Settings → Appearance: **hey**, **ledger**, **brutalist**, **obsidian**.

| ledger | brutalist | obsidian |
|---|---|---|
| ![ledger](screenshots/workspace-ledger-desktop.png) | ![brutalist](screenshots/workspace-brutalist-desktop.png) | ![obsidian](screenshots/workspace-obsidian-desktop.png) |

## Companion (optional)

When `DOCS_COMPANION_ENABLED` is on, an “Ask …” bubble appears and `/admin/companion.php` is a full-page chat:

![Companion page](screenshots/companion-hey-desktop.png)

The server never calls an LLM. A companion process you run separately polls the pull bridge.

## Settings & home

![Home](screenshots/home-hey-desktop.png)

![Settings](screenshots/settings-hey-desktop.png)

![Search](screenshots/search-hey-desktop.png)
