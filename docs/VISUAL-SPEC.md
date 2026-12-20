# Sanctum Docs — Visual & UX Contract (P0-3, LOCKED)

> **Status:** LOCKED (P0-3). This file supersedes `docs/UX-CANDIDATES.md` wherever the two disagree. **Where this spec and the candidates differ, this spec wins**; §0.2 lists every deliberate difference.
> **Lock inputs:** Athena's critique and Otto's lock rules in [`ATHENA-UX-DECISIONS.md`](ATHENA-UX-DECISIONS.md) · Architecture Tasks Doc #2066 · Visionboard Tasks Doc #2067 · the shipped P1-1 schema (`tools/migrations/001_initial.sql`) and config (`public/includes/config.php`).
> **Implemented by:** the P4/P5 UI slices in Doc #2066. They SHOULD land in the same order as Notes' P5 slices (shell + skins → document workspace → proposals/agents → companion), so tested Notes CSS keeps porting 1:1.
> **Sibling contracts:** `sanctum-notes/docs/VISUAL-SPEC.md` (cited **Notes §n**) and `sanctum-calendar/docs/VISUAL-SPEC.md` (cited **Cal §n**). Docs mirrors their skin system, overlay rule and public-page rule. Deviations are marked **Δ Notes**.
> **Stack:** PHP 8.3 + SQLite (FTS5) + Bootstrap 5.3 + vanilla ES modules + CSS custom properties. No Node, no SPA, no build step. No `.htaccess`. No hostname or deploy work.
> **Keywords:** **MUST**, **MUST NOT** and **SHOULD** are normative. Anything not stated here follows `UX-CANDIDATES.md`, unless that conflicts with this file.

**Guiding rule:** each screen has one main job and one primary button. If a feature needs a tutorial, it is not in v1.

---

## 0. Locked decisions

### 0.1 Athena's calls as locked

Source: `docs/ATHENA-UX-DECISIONS.md` §1 (verbatim critique) and §2 (lock table). Two of Athena's picks are overridden by Doc #2066 or shipped config; both are marked.

| # | Decision | Spec |
|---|---|---|
| L1 | **Editor modes:** `Write \| Split \| Preview`. Split exists only at `≥ 1200px` and is the default there. All six candidate constraints are locked. There is **no** length-based default. | §5.3 |
| L2 | **Companion:** the name comes only from `DOCS_COMPANION_NAME`. The shipped default `Companion` stays (Athena asked `Assistant`; overridden to match shipped config). It is a placeholder, not a character. No persona. | §12 |
| L3 | **Save:** explicit `Save`; change note optional; local draft recovery. No autosave revisions. | §5.6 |
| L4 | **Lease:** TTL 5 minutes; heartbeat ~60s while typing; silent expiry; `Edit anyway`; the lease never blocks anything. | §5.7 |
| L5 | **Helper row:** hard cap **7** buttons, exactly `H · B · I · Link · Image · Code · Table`. They insert syntax only. | §5.4 |
| L6 | **Contents:** sticky column at `≥ 1400px` for documents with `≥ 3` headings; a popover otherwise. | §5.2 |
| L7 | **Share links** serve the current version, never a pinned one. Comments are never public. | §11 |
| L8 | **Agent comments:** `propose` and `full_manage` may comment; `read_only` may not. Comments are not in FTS5. Quote-on-select is in v1. | §7.2, §8 |
| L9 | **Policy labels:** `Read-only · Propose · Full control`, with Athena's three sentences verbatim. The enum stays `read_only` / `propose` / `full_manage`. | §8 |
| L10 | **Trash** lives in a section at the bottom of the **root folder page** (the Docs home), shown only when non-empty. Restore lives there. Trash is never a nav or rail item. | §4.4 |
| L11 | **DOCX stays in v1** (Athena asked to cut it; overridden by Doc #2066). `Export DOCX` is one click in the View header `⋯`, no wizard. PDF is print CSS of View, also one click. | §5.9 |
| L12 | **No code syntax highlighting** in v1. | §5.5, §15 |
| L13 | **Folders are explicit rows** (P1-1 `folders`). Nested tree in the rail plus a folder page. | §4 |
| L14 | **Four skins** with `--doc-*` tokens ported from `--note-*`, plus `--doc-mono`, `--doc-measure: 72ch`, `--doc-contents-w: 200px`. | §13 |
| L15 | **Out of v1:** CRDT, live cursors, presence, Word ribbon, bulk proposals, swapping Tasks' document store. | §15 |

### 0.2 Where this spec differs from `UX-CANDIDATES.md`

These are deliberate. Implementers follow this column, not the candidates.

| Topic | Candidates | **Locked here** | Reason |
|---|---|---|---|
| Companion default | Suggested `Assistant` | `Companion` (shipped) | L2 |
| Comment threads | Threads with replies, `on v{n}` | **Flat** comments, `Resolve` / `Reopen`, no version label | `document_comments` has no `parent_id` or version column |
| Share links | Many per doc, `Allow .md download` switch | **One link per document**; `Download .md` always offered | `documents.share_token` / `share_expires_at`; no download flag |
| Lease banner | "{name} is editing · since 14:02" | "{name} is editing" | No lease-start column; `lock_expires_at` moves with every heartbeat |
| Header `⋯` | Included `Rename…` | No `Rename…`; the title is edited in Edit | The title is versioned in `document_revisions`; one place to change it |
| Contents in Split | Not stated | Split never shows the Contents column; the popover only | L6 (Athena item 6): 1200px is spent on Split's two panes |
| Provenance chip | Notes `source_type` chip | An `Agent` chip only | The Docs schema has no `source_*` columns |
| Trash | No home | Root folder page section | L10 |
| Settings tabs | Appearance, Share | Appearance, Share Links, **Webhooks** | P1-1 shipped the `webhooks` table |

---

## 1. Routes

| Route | Screen | Primary button | Top-nav item |
|---|---|---|---|
| `/admin/index.php` | **Docs home = root folder page**: `Recently updated`, top-level folders, Trash section (§4.4) | `+ New document` | **Docs** |
| `/admin/index.php?folder={id}` | **Folder page** (§4.3) | `+ New document` | **Docs** |
| `/admin/doc.php?id={id}` | **View** a document (§5.1) | `Edit` | **Docs** |
| `/admin/doc.php?id={id}&mode=write\|split\|preview` | **Edit** a document (§5.3) | `Save` | **Docs** |
| `/admin/doc.php?new=1&folder={id}&mode=…` | **Edit** a document that does not exist yet; the first `Save` creates v1 | `Save` | **Docs** |
| `/admin/history.php?doc={id}&a={v}&b={v}` | Compare two revisions (§7.3) | `Restore as v{n+1}` | **Docs** |
| `/admin/proposals.php[?doc={id}]` | Decide agent proposals one at a time (§6) | `Accept` (per card) | **Proposals (n)** |
| `/admin/agents.php` | Agent policies (§8) | `Save policy` (per row) | **Agents** |
| `/admin/settings.php?tab=appearance\|share\|webhooks` | Settings (§9) | `Save` | **Settings** |
| `/admin/companion.php` | Fullscreen companion (§12) | `Send` | none |
| `/admin/export.php?doc={id}&format=md\|docx` | Download, not a screen (§5.9) | n/a | n/a |
| `/share.php?token=…` | Public read-only document (§11) | none | n/a |

- `?folder=` and `?doc=` take ids. `directory_path` appears in breadcrumbs and companion context, never as the route key.
- `?mode=split` below 1200px renders as `write` (the server cannot know the width, so the client rewrites the URL with `history.replaceState`).
- These routes MUST NOT exist: `/admin/search.php` (§5.10), `/admin/comments.php` (§7.2), `/admin/trash.php` (§4.4), any shelves/books/chapters route, any bulk-proposal endpoint (§6.4), any DOCX or PDF import.

---

## 2. Global chrome & required HTML attributes

### 2.1 `<html>` (every `/admin/*` page)

```html
<html lang="en" data-bs-theme="light|dark" data-skin-comp="hey|ledger|brutalist|obsidian">
```

Identical to Notes §2.1: skin CSS is scoped `html[data-skin-comp="<slug>"]`; `data-bs-theme="dark"` only for `obsidian`. **Skin resolution chain:** `?preview_skin=` (admins only, not persisted) → `users.skin_slug` → `app_settings['default_skin_slug']` → `hey`. An unknown slug falls through. `/share.php` MUST NOT carry `data-skin-comp`.

### 2.2 `<body>` state

```html
<body data-doc-overlay="closed|open" data-doc-mode="view|edit|none">
```

- **`data-doc-overlay`** is `open` while **any** offcanvas, modal or sheet is shown: `#doc-drawer`, `#cmdk-modal`, the Share modal, the Move modal, the mobile Menu sheet, the `< 992px` rail overlay and every confirm modal. It is driven by `show.bs.*` / `hidden.bs.*` with an **open-count**, not a boolean. Non-modal popovers (Contents popover, `⋯` dropdown, the quote-on-select button, tooltips) do **not** change it.
- **`data-doc-mode`** is `view` on View, `edit` on Edit (all three modes), and `none` on every other page.
- The companion bubble is hidden by CSS alone (§12):

```css
body[data-doc-overlay="open"] .doc-companion-bubble,
body[data-doc-mode="edit"]    .doc-companion-bubble { display: none; }
```

So the bubble can never cover `Save`, `Accept`, `Restore`, a confirm button, or the Split preview.

### 2.3 `<main>` companion context

```html
<main id="doc-main" data-companion-context='{"page":"doc","doc_id":42,"doc_version":16,"folder_path":"/handbook/ops","mode":"view","focused_proposal_id":null}'>
```

- JSON with **exactly these keys**. `page` ∈ `docs | doc | history | proposals | agents | settings | companion`. `mode` ∈ `view | write | split | preview | null`. Absent concepts are `null`, never omitted.
- Pages update it client-side when the document, version, mode or focused proposal changes. The companion tab reads it at send time.
- Server output: `htmlspecialchars(json_encode($ctx), ENT_QUOTES)`.
- Document **content** MUST NOT be placed in this attribute. The companion fetches content by `doc_id` under its own policy.

### 2.4 Top navigation (`≥ 768px`)

```
[◆ Docs]   Docs · Proposals (2) · Agents          [ Search ⌘K ]          ⚙ Settings
```

- Exactly **3 items + Settings**, in this order; Settings is right-aligned. `Search ⌘K` is a **button** that opens `#cmdk-modal`, not a nav item.
- **Proposals badge:** `badge rounded-pill.doc-nav-badge` with the pending count, polled every 60s. Hidden at 0; never renders "0". `--doc-accent` / `--doc-on-accent`.
- `Docs` is active on `index.php`, `doc.php` and `history.php`.
- Comments, History, Trash, Recent and Shared MUST NOT be nav items.
- **Below 768px** the navbar shrinks to a 48px header (brand glyph and page title only). Navigation moves to the bottom bar's `Menu` sheet (§4.5).

### 2.5 Shared component hooks (normative for JS and tests)

| Element | Selector & attributes |
|---|---|
| Overlay / mode | `body[data-doc-overlay="closed\|open"][data-doc-mode="view\|edit\|none"]` |
| Companion context | `main#doc-main[data-companion-context]` (§2.3) |
| Rail | `nav#doc-rail` · home link `a[data-nav="home"]` · folder row `a.doc-tree-folder[data-folder-id][aria-expanded]` · document row `a.doc-tree-doc[data-doc-id]`; the open item carries `aria-current="page"` |
| Folder page | `section#doc-folder[data-folder-id]` (empty on home) · row `tr.doc-folder-row[data-folder-id]` or `tr.doc-row[data-doc-id]` |
| Recently updated | `section#doc-recent` (home only) |
| Trash | `section#doc-trash` (home only, absent when empty) · row `tr.doc-trash-row[data-doc-id]` |
| View | `article#doc-view[data-doc-id][data-version]` · title `h1#doc-title` · lease banner `#doc-lease-banner` · proposals banner `#doc-proposals-banner` |
| Contents | column `nav#doc-contents` (≥ 1400px) · popover trigger `button#doc-contents-btn` · item `a[data-heading-id]`; current item `aria-current="location"` |
| Editor | `form#doc-editor[data-doc-id][data-version]` · title input `input#doc-title-input` · mode control `.doc-mode[data-mode="write\|split\|preview"]` · helper row `div#doc-helper-row[role="toolbar"]` · `textarea#doc-body` · preview `article#doc-preview` · note `input#doc-change-note` · status `#doc-status` · save state `#doc-save-state` |
| Helper button | `button.doc-helper[data-insert="heading\|bold\|italic\|link\|image\|code\|table"]`. Exactly **7**. |
| Banners | 409: `#doc-conflict-banner` · draft: `#doc-draft-banner` |
| Shared drawer | `#doc-drawer.offcanvas.offcanvas-end[data-drawer-tab="comments\|history\|companion"]`. Exactly **one** in the DOM. |
| Drawer tabs | `#doc-drawer [role="tab"][data-tab="comments\|history\|companion"]`. Exactly **3**. |
| Comment | `article.doc-comment[data-comment-id][data-resolved="0\|1"]` |
| Command palette | `#cmdk-modal.modal` · `#cmdk-input` · `[role="option"][data-doc-id]` or `[role="option"][data-action]` |
| Proposal card | `article.doc-proposal[data-proposal-id][data-proposal-type="patch\|replace"][data-doc-id][data-base-version][data-stale="0\|1"]` |
| Diff block | `.doc-diff` · line `.doc-diff__line[data-op="add\|del\|ctx"]` · hunk `.doc-diff__hunk` |
| Agent chip | `span.doc-agent-chip` |
| Companion bubble | `button.doc-companion-bubble[aria-label="Ask {DOCS_COMPANION_NAME}"][data-attention="0\|1"]` |
| Mobile bottom bar | `nav#doc-bottom-bar` with `[data-bb="back\|search\|new\|menu"]` |

---

## 3. Responsive geometry (exact)

Bootstrap 5 breakpoints, mobile-first (`min-width`). The `≥ 1400px` row is Bootstrap's `xxl`.

| Range | Panes | Rail | Contents (View / Preview, ≥ 3 headings) | Split | Drawer | Navigation | Bubble |
|---|---|---|---|---|---|---|---|
| `< 768px` | **One pane** | A full-screen `offcanvas-start` sheet from `☰ Menu → Folders` | Popover | **No** | `offcanvas-bottom`, `h-100` | 48px header + bottom bar | `right:16px; bottom: calc(16px + var(--doc-bottom-bar-h) + env(safe-area-inset-bottom))` |
| `768–991px` | **Document only** | `offcanvas-start` overlay (280px) from `☰` or `[` | Popover | **No** | `offcanvas-end`, 420px | Top nav | `right:24px; bottom:24px` |
| `992–1199px` | `strip 44px \| document 1fr` | 44px icon strip; `[` expands it as an overlay | Popover | **No** | same | Top nav | same |
| `1200–1399px` | `rail 260px \| document 1fr` | Expanded; `[` collapses to the strip (persists in `localStorage['doc.rail']`) | Popover | **Yes** (default) | same | Top nav | same |
| `≥ 1400px` | `rail 260px \| contents 200px \| document 1fr` in View/Preview | same | **Sticky column** | **Yes** (default) | same | Top nav | same |

- **Measure:** the reading and writing column is `max-width: var(--doc-measure)` (`72ch`), centered in its pane, `width: 100%`, pane padding `clamp(16px, 4vw, 48px)`. No fixed pixel widths.
- **Split** spends the whole document pane: `grid-template-columns: 1fr 1fr`, a `1px var(--doc-border-strong)` divider, each half `min-width: 0`. The source half has no measure (the textarea fills it); the preview half keeps `max-width: var(--doc-measure)`.
- The drawer always **overlays**; it never reflows panes.
- P5 Playwright gates run at `390×844` and `1280×800` (Doc #2066). `1280` exercises Split but not the Contents column, so P5 MUST also capture **`1440×900`** for View with a ≥ 3-heading document.

### 3.1 Zero horizontal overflow (hard requirement)

At `390×844`, `1280×800` and `1440×900`, on every `/admin/*` route, `/share.php` and its 404, in all 4 skins, drawer closed **and** open, in every editor mode available at that width:

```js
document.documentElement.scrollWidth <= window.innerWidth   // MUST be true
```

Required CSS (Notes §3.1, extended):

1. Every pane grid/flex child sets `min-width: 0`.
2. Titles, paths and breadcrumbs use `overflow-wrap: anywhere`; single-line rows use `text-overflow: ellipsis; white-space: nowrap; overflow: hidden`.
3. `pre`, rendered tables, `.doc-diff`, KaTeX display blocks (`.katex-display`) and Mermaid containers (`.doc-mermaid`) scroll **inside** their own box: `overflow-x: auto; max-width: 100%`.
4. `textarea#doc-body` is `width: 100%; resize: none`; it grows with content.
5. `img, svg, video { max-width: 100%; height: auto; }` in View, Preview and `/share.php`.
6. Action rows (proposal cards, folder page header, Edit header) use `flex-wrap: wrap`.
7. `#cmdk-modal` is `width: min(640px, calc(100vw - 32px))`.
8. `#doc-helper-row` fits 7 × 44px targets at 390px; it MUST NOT wrap to a second line and MUST NOT scroll.

---

## 4. Folders, home and Trash

### 4.1 Model

- Folders are explicit `folders` rows (`parent_id`, unique `directory_path`). An empty folder can exist. Every document belongs to exactly one folder (`documents.folder_id NOT NULL`).
- The **Docs home is the root folder page**: it lists top-level folders (`parent_id IS NULL`). There is no root folder row.
- `+ New document` from the home targets the top-level **`Unfiled`** folder. Backend follow-up: seed it on first run (`ATHENA-UX-DECISIONS.md` §2.3).
- A folder can be deleted **only when it holds no subfolders and no documents, trashed ones included** (`ON DELETE RESTRICT`). Otherwise `Delete` is disabled with a `title` that says why.

### 4.2 Rail (`nav#doc-rail`)

1. **`Docs`** (`a[data-nav="home"]`) → `/admin/index.php`.
2. **One nested tree.** At each level: folders first (chevron, A–Z by `name`), then documents (A–Z by `title`). Clicking the chevron toggles the folder (`aria-expanded`; open set persisted in `localStorage['doc.tree.open']`); clicking the folder name opens its folder page. The open document's ancestors are always expanded.
3. Nothing else. The rail has **no** Trash, Recent, Starred, Shared, Templates or Drafts items, no counts, and **no lease, comment or proposal state** (Athena: lease UI stays on two surfaces).

### 4.3 Folder page (`/admin/index.php?folder={id}`)

- **Header:** breadcrumb (`Docs / Handbook / Ops`), folder name `h1`, then right-aligned: `+ Folder` (outline), `⋯` (`Rename…`, `Delete` — §4.1 rule), and **`+ New document`** (primary).
- **Table:** `Title · Updated · By · 💬`. Subfolder rows first (folder glyph, name, `—` in the other columns), then documents sorted `updated_at` descending. `💬` is the open-comment count, blank at 0. `By` is the display name of `updated_by_user_id`, with an `Agent` chip for agent accounts.
- `+ New document` opens `/admin/doc.php?new=1&folder={id}` in Edit at the default mode (§5.3), with focus in the title field. **No row is created until the first `Save`.** An empty title saves as `Untitled`.
- `+ Folder` creates a child folder via an inline name input in the table's first row (`Enter` saves, `Esc` cancels).
- **Empty state:** "This folder is empty."

### 4.4 Docs home (`/admin/index.php`) and Trash (L10)

Top to bottom:

1. `h1` `Docs`, with **`+ New document`** (primary, into `Unfiled`) and `+ Folder` (outline, top-level).
2. **`Recently updated`** (`section#doc-recent`): max **8** documents across all folders, `updated_at` descending. Each row: title, folder path (muted), relative time.
3. **`Folders`**: the §4.3 table for top-level folders only.
4. **`Trash (n)`** (`section#doc-trash`): rendered **only when at least one document has `trashed_at` set**; absent from the DOM otherwise. Rows: title · original folder path · trashed date · **`Restore`** (outline) · `Delete forever` (text, `--doc-danger`, confirm modal). Sorted `trashed_at` descending.

Trash rules:

- `Move to Trash` (View `⋯`) sets `trashed_at`, returns to the document's folder page and shows an Undo toast.
- `Restore` clears `trashed_at` and returns the document to its original folder (which still exists, by §4.1). If a live document already uses its slug, the server appends `-2`, `-3`… and the toast says "Restored as {slug}".
- Opening a trashed document's URL shows View with a muted banner "In Trash · `Restore`" and no `Edit` button.
- Trashed documents are excluded from the rail, folder tables, `Recently updated`, FTS5 results, and `/share.php` (its link 404s while trashed).

### 4.5 Mobile bottom bar (`< 768px`)

```
   ‹         ⌕         ＋         ☰
  Back     Search     New       Menu
```

- `nav#doc-bottom-bar`, fixed, `height: var(--doc-bottom-bar-h)` (56px) + safe-area padding, `--doc-bg-surface` with a top border in `--doc-border-strong`. Four targets, each ≥ 44×44px, labels visible.
- **`‹ Back`**: View → its folder page → parent folder → home. Disabled (`aria-disabled="true"`) on the home.
- **`⌕ Search`** opens `#cmdk-modal` (full-screen below 768px).
- **`＋ New`** = `+ New document` for the current folder (`Unfiled` from the home).
- **`☰ Menu`** opens an `offcanvas-bottom` sheet: `Folders` (opens the rail sheet) · `Docs · Proposals (n) · Agents · Settings` · skin name · Sign out. The icon carries a 6px `--doc-accent` dot while proposals are pending.
- Hidden on `/admin/companion.php`, and while the on-screen keyboard is up in Edit (`visualViewport.height < innerHeight * .75`).

---

## 5. Document: View, Edit and export

### 5.1 View (`/admin/doc.php?id={id}`)

```
 Docs / Handbook / Ops                                              💬 3   ⧉   Share   ⋯   [ Edit ]
 ─────────────────────────────────────────────────────────────────────────────────────────────────
  CONTENTS        Incident response runbook                                    ← h1#doc-title
  Overview        Updated 12 min ago by You · v16                              ← meta (muted)
 ▌Paging          ┌ Priya is editing ──────────────────────────────────────┐   ← lease banner (only while held)
  Escalation      └────────────────────────────────────────────────────────┘
                  ┌ 2 proposals for this doc → Review ─────────────────────┐   ← proposals banner (only when > 0)
                  └────────────────────────────────────────────────────────┘
                  ## Overview
                  Rendered Markdown, Mermaid, KaTeX, images … (≤ 72ch)
```

- **Header** (left: breadcrumb; right, in order): `💬 n` (open comments; hidden at 0; opens the drawer on Comments) · `⧉` (drawer, last-used tab, default Comments) · **`Share`** (outline; §11.1) · `⋯` (§5.9) · **`Edit`** (primary). Below 1400px with ≥ 3 headings, `Contents ▾` sits before `💬`.
- **Title** is `documents.title` as `h1#doc-title`. It is metadata, not the first body line (**Δ Notes**).
- **Meta line:** `Updated {relative} by {name} · v{version}` in `--doc-text-muted`, with an `Agent` chip when `updated_by` is an agent account. `v{version}` opens the drawer on History.
- **Body:** the server renderer (§5.5).
- **Lease banner** (§5.7) and **proposals banner** (§6.5) are the only banners View shows, plus the 409/draft banners after a redirect from Edit.
- **Quote-on-select** (L8): selecting text inside `article#doc-view` shows a small `💬 Comment` button beside the selection (a popover; does not set overlay state). It opens the drawer on Comments with the composer pre-filled `> {selected text}` + blank line, trimmed to 280 characters and to one paragraph.

### 5.2 Contents (L6)

- One list, built server-side from the rendered `h1`–`h3` heading ids of the **body** (the title is not included). Shown only when the body has **≥ 3** such headings.
- **`≥ 1400px`, View and Preview:** `nav#doc-contents`, a sticky `width: var(--doc-contents-w)` (200px) column left of the article, headed `CONTENTS` (`.75rem`, muted). `h2` indents 12px, `h3` 24px. The current section (IntersectionObserver) gets `aria-current="location"`, `--doc-text-primary`, weight 600 **and** a 3px `--doc-accent` left rail; others are `--doc-text-secondary`. Never shown by color alone.
- **Everywhere else** (below 1400px; and in Write and Split at any width): `button#doc-contents-btn` `Contents ▾` opens the same list as a popover. In View/Preview a click scrolls to the heading; in **Write** and **Split** it moves the caret to that heading's line (and Split's preview follows, §5.3).
- Contents MUST NOT be a drawer tab or a rail item.

### 5.3 Edit modes — `Write | Split | Preview` (L1)

```
 ≥ 1200px, Split (default)
 ┌───────────────────────────────────────────────────────────────────────────────────────────────┐
 │ [Incident response runbook                    ]     Write | Split | Preview     Unsaved        │
 │ [Describe change (optional)               ]   Done   [ Save ]                                  │
 │ H  B  I  Link  Image  Code  Table                                     Contents ▾               │
 ├───────────────────────────────────────────────┬───────────────────────────────────────────────┤
 │ ## Paging                                      │  Paging                                       │
 │ ```mermaid                                     │  ┌──────── diagram ────────┐                  │
 │ graph TD; A-->B                                │  └─────────────────────────┘                  │
 │ ```                                            │                                               │
 ├───────────────────────────────────────────────┴───────────────────────────────────────────────┤
 │ Ln 12, Col 4 · 1,284 words                                                                     │
 └───────────────────────────────────────────────────────────────────────────────────────────────┘
```

The six locked constraints:

1. **Breakpoint.** `Split` exists only at `≥ 1200px`. Below it the control renders exactly two segments, `Write | Preview`, and `?mode=split` falls back to `write`. Crossing 1200px while in Split switches to Write without losing text or caret.
2. **Default.** At `≥ 1200px` the default is `split`; below it, `write`. `?mode=` is always in the URL. The last explicit choice persists in `localStorage['doc.editMode']` and wins over the default when available at the current width. **There is no length-based or content-based default.**
3. **Renderer.** Split and Preview call the **same server renderer** as View and `/share.php` (one renderer, no client Markdown parser), after **600ms** of idle. Mermaid and KaTeX hydrate client-side from **vendored** files (no CDN). Mermaid runs with `securityLevel: 'strict'`.
4. **Sync.** Caret-follows-heading only: when the caret enters a new section, the preview scrolls that heading's anchor into view. No scroll-position sync, no line mapping, no reverse sync.
5. **Size guard.** When the source exceeds **200 KB** (UTF-8 bytes), Split stops auto-rendering and shows a `Refresh preview` button at the top of the preview pane. Preview mode still renders on entry.
6. **Shortcut.** `⌘/Ctrl+E` cycles the available modes: `Write → Split → Preview → Write` at `≥ 1200px`, `Write ↔ Preview` below. It decorates the visible control; it never replaces it.

Mode rules:

- **Write:** `textarea#doc-body` in `--doc-mono` (all skins), `--doc-source-size` / `--doc-source-leading`. No line numbers, no gutter, no highlighting. `Tab` inserts 2 spaces; `Esc` moves focus out of the textarea (no keyboard trap). Spellcheck stays on.
- **Split:** source left, preview right (§3). The preview is read-only.
- **Preview:** `article#doc-preview`, full width at the 72ch measure, Contents per §5.2.
- **Header** (wraps on narrow widths): title input `#doc-title-input` (large, the same size as View's `h1`); the mode control; `#doc-save-state`; `#doc-change-note`; `Done` (outline); **`Save`** (primary).
- **Status line** `#doc-status` (muted, `.8rem`, tabular-nums) under the source: exactly `Ln {l}, Col {c} · {n} words` in Write/Split, `{n} words` in Preview. Nothing else.

### 5.4 Helper row (L5)

`div#doc-helper-row[role="toolbar"][aria-label="Markdown"]` sits above the source in Write and Split; hidden in Preview. It holds **exactly 7** buttons, in this order, and **MUST NOT** gain an eighth, a dropdown, an overflow menu or a second row:

| # | Label | `data-insert` | Inserts |
|---|---|---|---|
| 1 | `H` | `heading` | `## ` at the start of the current line |
| 2 | `B` | `bold` | `**…**` around the selection, or `**bold**` with `bold` selected |
| 3 | `I` | `italic` | `_…_` around the selection, or `_italic_` with `italic` selected |
| 4 | `Link` | `link` | `[selection](url)` with `url` selected |
| 5 | `Image` | `image` | Opens the file picker, uploads to the attachment store (ACL-gated), then inserts `![{file name}]({attachment url})` at the caret. Paste and drop of image files do the same. |
| 6 | `Code` | `code` | `` `…` `` around a single-line selection; otherwise a fenced block ```` ``` ```` … ```` ``` ```` |
| 7 | `Table` | `table` | A 2-column, 2-row GFM table skeleton on new lines |

- **Insert only.** A button adds Markdown syntax; it never deletes, reformats, toggles off or rewrites existing text. No table formatter, no heading-level cycling, no case changes, ever.
- Inserts SHOULD go through `document.execCommand('insertText')` (or equivalent) so native undo works.
- Each button is ≥ 44×44px, has an `aria-label` (`Heading`, `Bold`, …) and a `title` with any shortcut. `⌘/Ctrl+B`, `⌘/Ctrl+I` work in the textarea.
- Mermaid and math have **no** buttons.

### 5.5 Rendering (View, Preview, `/share.php`)

- **GFM** with sanitized output: no raw HTML passthrough, no `<script>`, no inline event handlers. Links are underlined.
- Headings get stable ids for Contents and anchors.
- ` ```mermaid ` fences render in `.doc-mermaid` boxes; a parse error renders inside the box as `Diagram error: {message}` in `--doc-danger` plus the source in monospace, never a blank box. Theme map: **`neutral`** for `hey`, `ledger`, `brutalist`; **`dark`** for `obsidian`; `neutral` on `/share.php`.
- `$…$` inline and `$$…$$` display math render with KaTeX (vendored), inheriting `currentColor`. Errors render as the TeX source in `--doc-danger`.
- **Code blocks:** `--doc-mono` on `--doc-code-bg`, `.875rem`, **no syntax highlighting** (L12).
- **Images** load through the ACL-gated attachment URL (admin) or the share-scoped URL (§11).

### 5.6 Save and local drafts (L3)

- **`Save`** (`⌘/Ctrl+S`, works in inputs) sends `title`, `body_md`, `version` and `change_note` → a new immutable revision (`document_revisions.change_summary` = the note, or `''`). It **stays in Edit**, clears the note field, updates `data-version`, and sets the save state to `Saved`.
- **`Done`** saves if dirty, releases the lease, returns to View. If clean, it just releases and returns.
- **Change note** (`#doc-change-note`, placeholder "Describe change (optional)", max 200 characters) is **optional**. Save MUST NOT be disabled or prompted when it is empty.
- **No autosave revisions.** The server stores revisions only on Save.
- **Save state** text (`#doc-save-state`, muted): `Saved` · `Unsaved changes` · `Saving…` · `⚠ Not saved` (in `--doc-warn`, with the reason in `title`).
- **Local draft:** 1s after the last keystroke the client writes `{title, body, base_version, saved_at}` to `localStorage['doc.draft.{user_id}.{doc_id}']` (`new` instead of a doc id for unsaved new documents, keyed by folder). The draft is **cleared on successful Save and on Sign out**.
- **Draft recovery:** on entering Edit, if a draft exists and differs from the loaded body, `#doc-draft-banner` shows: "Unsaved draft from {time} · `Restore draft` · `Discard`". Restoring loads it as unsaved text; the next Save goes through the normal `version` check (§5.8).
- **Leaving Edit dirty** by navigation uses the browser `beforeunload` prompt only; the draft is already safe. `Esc` never leaves Edit.

### 5.7 Soft lease (L4)

| Parameter | Value |
|---|---|
| Acquire | On entering Edit (`locked_by = me`, `lock_expires_at = now + 5 min`) |
| TTL | **5 minutes** from the last heartbeat |
| Heartbeat | Every **60s** while there was input in the last 60s; none while idle |
| Release | `Done`, and SHOULD on `pagehide` via `navigator.sendBeacon` |
| Expiry | **Silent.** A lapsed lease looks exactly like no lease. |

- **Two surfaces only** (Athena, `ATHENA-UX-DECISIONS.md` §1 item 10):
  1. **View banner** `#doc-lease-banner`: "{name} is editing" — muted (`--doc-text-secondary` on `--doc-bg-soft`, no icon, no color alarm), shown only while another user holds an **unexpired** lease. It is never "lease expired", never a countdown.
  2. **The View primary button** then reads **`Edit anyway`** (outline instead of solid). Exact wording.
- **`Edit anyway`** enters Edit and takes the lease. The previous holder is not notified and not interrupted; their next Save is decided by the `version` check alone.
- **The lease never blocks:** Save, Done, Accept and Restore are never disabled by lease state, including for a holder whose lease lapsed or was taken. A heartbeat from a non-holder is a no-op.
- Lease state MUST NOT appear on the rail, folder pages, home, search results, proposal cards (except §6.3's inline warning), History or `/share.php`.

### 5.8 Optimistic lock — `409`

- A Save whose `version` is stale returns `409` with the live snapshot. `#doc-conflict-banner` is pinned above the source: "⚠ This document changed while you were editing — {actor} saved v{n}, {ago}." with **`Review changes`** (opens the drawer on History, diff of v{n} → your unsaved text) and **`Keep mine & save as v{n+1}`** (saves your text on top of v{n}).
- Nothing is silently overwritten. The banner uses `--doc-text-primary` on `--doc-bg-soft` with the `⚠` in `--doc-warn` and a 3px `--doc-warn` left rail.

### 5.9 Header `⋯` menu and export (L11)

View `⋯` holds, in order:

1. `Download .md` → `/admin/export.php?doc={id}&format=md` (`text/markdown; charset=utf-8`, `attachment; filename="{slug}.md"`).
2. `Export PDF` → `window.print()` on View. `@media print` prints only the title, meta line and article (no chrome, rail, Contents, banners or bubble), using the share page's print rules (§11). Mermaid and KaTeX are already rendered. The browser's dialog saves the PDF. One click; no server renderer.
3. **`Export DOCX (one-way)`** → `/admin/export.php?doc={id}&format=docx` (`application/vnd.openxmlformats-officedocument.wordprocessingml.document`, `attachment; filename="{slug}.docx"`). One click, **no options dialog, no wizard**. Pure PHP, no runtime dependency. Headings, paragraphs, emphasis, lists, links, tables, code (monospace) and images are converted; Mermaid and math export as their **source** in monospace.
4. divider · `Move…` (modal: folder tree picker, primary `Move here`) · `Move to Trash` (Undo toast, §4.4).

- There is no import of any format, no DOCX round-trip, no export screen, and no export defaults in Settings.
- In Edit, `⋯` is absent; export acts on saved versions only.

### 5.10 Search — `#cmdk-modal`

- One Bootstrap modal (sets overlay state), opened by `⌘/Ctrl+K` everywhere (including in the textarea), the top-bar `Search ⌘K` button and the mobile `Search` button. Full-screen below 768px.
- FTS5 over `title`, `body_md` and `folder_path` (debounced 120ms). **Comments and trashed documents are not indexed or returned** (L8).
- Results: **Documents** (title with `<mark>`, folder path, one-line snippet) then **Actions** (`New document "{query}"`, `Go to Proposals`, `Open folder…`).
- Opened from a folder page or a document, a `This folder | All docs` chip appears, defaulting to `All docs`.
- `↑`/`↓` move, `Enter` opens, `⌘/Ctrl+Enter` creates a new document titled with the query in the current folder (`Unfiled` from home). `listbox` / `option` ARIA with `aria-activedescendant`.

---

## 6. Proposals (`/admin/proposals.php`)

### 6.1 Page

- Header `Proposals` and a muted count. Single column, max-width 860px. Pending proposals, oldest `created_at` first (a queue).
- `?doc={id}` filters to one document and shows a `Showing proposals for "{title}" · Show all` line.
- **Empty state:** "No proposals waiting. Agents' suggested edits show up here." with a link to **Agents**.
- A collapsed `Decided in the last 7 days` section lists `accepted`, `rejected` and `withdrawn` items read-only, with no actions.

### 6.2 Card

```
┌──────────────────────────────────────────────────────────────────────────────────┐
┃ ± Patch · Scout [Agent] · 2 h ago                                  based on v14  │
┃ → Incident response runbook                                                       │
┃ "Adds the new on-call rotation link."                              ← rationale   │
┃ ┌ Lines 4–9 ───────────────────────────────────────────────────────────────────┐ │
┃ │   Page the primary on-call.                                                  │ │
┃ │ − Rotation lives in the wiki.                                                │ │
┃ │ + Rotation lives in Calendar → On-call.                                      │ │
┃ └──────────────────────────────────────────────────────────────────────────────┘ │
┃ [ Accept ]   Edit & Accept   Reject                                              │
└──────────────────────────────────────────────────────────────────────────────────┘
```

- **Types rendered:** `patch` → `± Patch`; `replace` → `⇄ Replace`. Only these two card types exist. (The shipped CHECK also allows `comment`; the UI never renders it and agent comments go to `document_comments` — follow-up in `ATHENA-UX-DECISIONS.md` §2.3.)
- **Header:** type · agent name + `Agent` chip · relative time · `based on v{base_version}` (right, tabular-nums).
- **Target:** `→ {document title}` linking to View.
- **Rationale:** one line, max 140 characters, full text in `title`; omitted when empty.
- **Title change:** when `proposed_title` is set and differs, a `.doc-diff` pair `− Old title` / `+ New title` precedes the body diff.
- **Diff:** `.doc-diff` (§6.6). `replace` cards collapse unchanged runs and clamp at 24 lines with `Show full diff`.
- Left rail 3px solid `--doc-proposal-rail`. Cards are distinguishable from everything else by type label and rail, not color alone.

### 6.3 Actions (one card at a time)

| Action | Style | Effect |
|---|---|---|
| **`Accept`** | `btn-primary` | Applies the proposal as a new version (author = the human; `change_summary` = "Accepted {agent}'s {type}" when empty). The card collapses; Undo toast (Undo restores the prior version as a new version). |
| `Edit & Accept` | `btn-outline` | Opens Edit at the default mode with the proposal applied as an **unsaved** draft. A banner: "Reviewing {agent}'s {type} — **Save & Accept** keeps your edits; **Discard** returns it to Proposals." The Save button reads **`Save & Accept`**. |
| `Reject` | text button | Rejects immediately. The Undo toast offers an optional one-line "Tell {agent} why" field (`review_note`). |

- **Stale guard:** when the document's `version` ≠ `base_version`, the card shows `▲ Document changed since this proposal (v14 → v16)` in `--doc-warn`, sets `data-stale="1"`, and **disables `Accept`** (with a `title` explaining why). `Edit & Accept` stays enabled. The server always rechecks; a `409` updates the card in place.
- **Live lease:** if another human holds an unexpired lease on the target, `Accept` stays **enabled** and the card shows an inline muted line "{name} is editing; their next save will conflict." This is the only place lease state appears outside View.
- **Keyboard:** `J`/`K` move focus between cards; on the focused card only: `A` Accept, `E` Edit & Accept, `R` Reject.

### 6.4 No bulk anything

There MUST NOT be checkboxes, select-all, `Accept all`, `Reject all`, multi-select chords, or any endpoint that accepts or rejects more than one proposal per request.

### 6.5 Document banner

View shows `#doc-proposals-banner` ("{n} proposal(s) for this doc → Review", muted, linking to `proposals.php?doc={id}`) only while `n > 0`.

### 6.6 Diff block (`.doc-diff`)

Notes §6.5 grammar, renamed: unified, line-level, server-computed; `--doc-mono` `.85rem`; each line identifiable without color by gutter glyph + rail + color:

| `data-op` | Background | Text | Glyph | Rail |
|---|---|---|---|---|
| `add` | `--doc-diff-add-bg` | `--doc-diff-add-fg` | `+` | 3px solid `--doc-diff-add-fg` |
| `del` | `--doc-diff-del-bg` | `--doc-diff-del-fg` | `−` | 3px solid `--doc-diff-del-fg` |
| `ctx` | transparent | `--doc-text-secondary` | space | none |

Visually hidden "added:" / "removed:" prefixes for screen readers. Hunk headers read `Lines 4–9` (never `@@`). More than 3 unchanged lines collapse to `⋯ 12 unchanged lines`. No word-level highlighting. History and `history.php` reuse this component.

---

## 7. Shared right drawer (`#doc-drawer`) — 3 tabs, hard cap

- One `offcanvas-end` element, `width: var(--doc-drawer-w)` (420px); a full-height `offcanvas-bottom` sheet below 768px.
- **Exactly three tabs**, in order: **`Comments` · `History` · `{DOCS_COMPANION_NAME}`**. A fourth tab MUST NOT be added (no Contents, Outline, Properties, Activity, Share), even behind a flag.
- On pages without a document, `Comments` and `History` render `aria-disabled="true"` and the drawer opens on the companion tab.
- Elevation: `--doc-shadow-md` **plus** `border-left: 2px solid var(--doc-border-strong)` (brutalist has no shadows). `Esc` closes.

| Trigger | Opens on |
|---|---|
| `💬 n`, quote-on-select `💬 Comment` | `comments` |
| `⧉` | last-used tab (default `comments`) |
| `v{n}` in the meta line; `Review changes` on a 409 banner | `history` (409: with the conflicting diff open) |
| The bubble; `/` outside inputs | companion |

### 7.1 Placement of comments in the product

Comments are internal conversation about a document. They are **never** stored in `body_md`, never anchored to ranges, never in FTS5, never in exports, and never on `/share.php`.

### 7.2 `Comments` tab

- **Composer** at the top: a textarea (placeholder "Add a comment…") and **`Comment`** (primary; `⌘/Ctrl+Enter`). Plain GFM; rendered with the §5.5 renderer **without** Mermaid or KaTeX.
- **List:** open comments, newest first. Each: author name (+ `Agent` chip for agent accounts), relative time, body, then `Resolve`. Comments are **flat** (no replies); to respond, write a new comment — quote-on-select (§5.1) pre-fills context.
- **Resolved** comments collapse under `Resolved (n)`, each with `Reopen`.
- **Delete** is available to the comment's author only (text button, Undo toast). There is no comment editing in v1.
- **Agents** with `propose` or `full_manage` may post comments via the API; `read_only` agents may read them but not post (L8).
- **Empty state:** "No comments yet."

### 7.3 `History` tab and `history.php`

- **List**, newest first: `v16 · You · 12 min ago`, then the change note in quotes (muted) when present; an `Agent` chip when `created_by` is an agent account. The current version carries a `Current` badge.
- Selecting a version shows `.doc-diff` (that version → current) and **`Restore as v{n+1}`** (`btn-outline`). Restore creates a new version; no confirm; Undo toast. It is available from View only; in Edit, History is read-only and Restore is hidden.
- **`⤢ Full diff`** → `/admin/history.php?doc={id}&a={v}&b={current}`: a real table on top (`#` · Who · When · Change note · `Current`), with `A` / `B` radio columns to pick the pair, and a full-width `.doc-diff` below. Primary: **`Restore as v{n+1}`** for version A (hidden when A is current).

### 7.4 Companion tab

The companion chat (§12).

---

## 8. Agents (`/admin/agents.php`) (L9)

One row per agent account: `Active` switch, name, last activity, and a **3-segment control** (`btn-group` of radios) bound 1:1 to `agent_policies.level`. The sentence under it restates the selected level **verbatim**:

| Enum (API / DB) | UI label | Sentence (verbatim) | Comments | Proposals | Direct writes |
|---|---|---|---|---|---|
| `read_only` | **Read-only** | "Can read everything, change nothing." | read | no | no |
| `propose` *(default)* | **Propose** | "Can comment and propose changes; nothing ships without a human yes." | read + post | yes | no |
| `full_manage` | **Full control** | "Can create, edit and save directly." | read + post | yes | yes |

- Every new agent defaults to **`propose`** (DB default and pre-selected segment). There are exactly three levels; no others MAY be added without a schema change ordered by Mark.
- Choosing `Full control` the first time for an agent shows a confirm modal: "This agent will change your documents without asking. Every change stays in History."
- **`Scope ▾`** (collapsed): `Max proposals per hour` (number, `max_proposals_per_hour`) and `May create share links` (switch, `allow_public_share`). The screen edits the agent's all-folders policy (`folder_id IS NULL`). Per-folder overrides are API-only in v1; when they exist the row shows a muted "+{n} folder overrides" line.
- Saving is explicit (**`Save policy`**, per row) and audit-logged. Below 768px the segments render as a vertical radio list with the same labels and sentences.

---

## 9. Settings (`/admin/settings.php`)

Real links in `nav-tabs` (`aria-current="page"` on the active one): `Appearance` → `?tab=appearance` (default) · `Share Links` → `?tab=share` · `Webhooks` → `?tab=webhooks`.

| Tab | Contents |
|---|---|
| **Appearance** | 4 skin cards with a live mini-preview (a folder row, a paragraph in the body font, a line of `--doc-mono` source, one `+` and one `−` diff line). Saves `users.skin_slug`. Admins also see the site default. |
| **Share Links** | A table of documents with an active share link: title · expires (`Never` / date) · `Copy link` · `Turn off` (confirm). Plus **Public page accent** (`app_settings['share_accent']`, default `#0047ff`); Save MUST reject values below 4.5:1 against `#ffffff` with an inline error. |
| **Webhooks** | Notes §9 pattern: URL, events, Active switch, a secret shown **once** on create, `Send test`, last-delivery pill. Event names follow the API slice. |

There is no Import/Export tab and no export defaults.

---

## 10. Shared components

- **Undo toast:** bottom-left, 8s, one at a time, `aria-live="polite"`. Used for Move to Trash, Restore (Trash), Restore version, Accept, Reject, Delete comment.
- **Confirm modals** only for: `Delete forever`, `Turn off` share link, first-time `Full control`, `Delete` folder.
- **Buttons:** at most one `btn-primary` per page header, card or drawer pane.
- **`Agent` chip:** outline pill, `--doc-control-border` border, `--doc-text-secondary` text, `.75rem`. It is the only provenance mark in Docs.

---

## 11. Public share page (`/share.php?token=…`) (L7)

### 11.1 Creating a link

The View header **`Share`** opens a modal (sets overlay state):

- **No link yet:** expiry `Never · 7 days · 30 days` (segmented), then **`Create link`**.
- **Link exists:** the URL (read-only input) + **`Copy link`**, the expiry line, and `Turn off link` (text, confirm).
- One link per document (`documents.share_token`). Agents may create links only when `allow_public_share = 1`.
- The modal states: "Anyone with the link sees the current version. Comments are never shared."

### 11.2 Page

- **Neutral, never the admin skin.** No `data-skin-comp`, no skin CSS, no skin fonts, no companion bubble, nav, rail, comments, Agent chips, version numbers or author names. Root exactly:
  `<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">`
- **Stylesheet:** `assets/share.css` only (on Bootstrap). Tokens as Notes §11: `--share-accent` (default `#0047ff`) · `--share-bg: #f6f7f9` · `--share-surface: #ffffff` · `--share-text: #111418` · `--share-muted: #5b6470` · `--share-border: #e3e6ea` · `--share-code-bg: #f3f4f6` · `--share-radius: 12px`.
- **Typography:** system stacks only (`system-ui, …` and `ui-monospace, …`). Body `1.0625rem / 1.7`.
- **Layout:** a centered card, `max-width: 72ch`, padding `clamp(20px, 5vw, 56px)`. In order: title `h1`; "Updated {date}" (muted); for ≥ 3 headings a `<details><summary>Contents</summary>…</details>` block; the rendered document; footer with **`Download .md`** (left) and "Shared with Sanctum Docs" (muted, right).
- **Current version always** (L7). There is no version pinning; `Download .md` is the way to keep a frozen copy.
- **Rendering:** the §5.5 renderer. Mermaid (`neutral`, `strict`) and KaTeX from self-hosted vendored files, no CDN. Images load through `share.php?token=…&asset={attachment_id}`, which serves **only** attachments referenced by the current body; anything else 404s.
- **Raw download:** `&format=md` → `200`, `text/markdown; charset=utf-8`, `attachment; filename="{slug}.md"`.
- **Identical 404** for unknown, expired, turned-off and trashed tokens: same body, "This link isn't available. It may have expired or been turned off."
- **Headers:** `X-Robots-Tag: noindex, nofollow` + `<meta name="robots" content="noindex">`, `Referrer-Policy: no-referrer`, `Cache-Control: private, no-store`.
- **Print CSS:** Notes §11 rules (2cm margins, chrome hidden, `#000` on `#fff`, 11pt/1.5, external URLs appended, `break-inside: avoid` on `pre`, `table`, `blockquote`, `.doc-mermaid`, `.katex-display`). View's `Export PDF` reuses these rules.

---

## 12. Companion (L2)

- **Name:** `DOCS_COMPANION_NAME` (config/env; shipped default **`Companion`**). It is a placeholder label, not a character: no avatar, persona copy, voice or backstory. Visible label `Ask {name}`; `aria-label="Ask {name}"` on the bubble; drawer tab label `{name}`; companion page `<title>` `Ask {name} · Docs`. **Markup and CSS MUST NOT hard-code the name** (not even the default); selectors use `data-tab="companion"` and `.doc-companion-*`.
- Changing the default (e.g. to `Assistant`, as Athena asked) is a one-line change to `config.php` and its config test; nothing else.
- **Rendered only when** `DOCS_COMPANION_ENABLED` is true. When false, there is no bubble, the drawer's third tab renders `aria-disabled="true"` with "Companion is off", and `/admin/companion.php` 404s. The 3-tab structure never changes.
- **Bubble:** `button.doc-companion-bubble`, 56px, fixed bottom-right (§3 positions), on every `/admin/*` page except `companion.php`. Hidden by `data-doc-overlay="open"` **and** `data-doc-mode="edit"` (§2.2). Never on `/share.php`. `data-attention="1"` shows a small `--doc-danger` dot for an unseen reply; no animation.
- **Drawer tab:** reads `#doc-main[data-companion-context]` on send. `⤢ Expand` → `/admin/companion.php?ctx=` (URL-encoded context).
- **Companion page:** a centered chat column (max-width 760px), same skin and nav, no bubble, no bottom bar.
- **Trust boundary:** the companion acts under its own agent account and policy (default `propose`). A change it wants becomes a proposal; its reply shows `± Patch sent to Proposals → Review`. It never edits the open document unless its policy is `full_manage`.

---

## 13. Four-skin token contract (`--doc-*`) (L14)

Docs component CSS MAY reference only `--doc-*` tokens (and `--share-*` on `/share.php`). A hard-coded color in component CSS fails review. Each `public/assets/skins/<slug>.css` declares every token under `html[data-skin-comp="<slug>"]`.

### 13.1 Base tokens (1:1 from Notes `--note-*`, which is 1:1 from Calendar `--cal-*`)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--doc-bg-app` | `#e9edf3` | `#faf6ef` | `#d8d8d6` | `#0a0b0f` |
| `--doc-bg-surface` | `#ffffff` | `#fffdf8` | `#ececea` | `#14161c` |
| `--doc-bg-soft` | `#ffffff` | `#f5f0e6` | `#cfcfcf` | `#101218` |
| `--doc-bg-elevated` | `#ffffff` | `#fffdf8` | `#f2f2f0` | `#1a1d24` |
| `--doc-bg-input` | `#ffffff` | `#ffffff` | `#ffffff` | `#0d1117` |
| `--doc-border-subtle` | `#000000` | `rgba(26,24,20,.14)` | `#000000` | `rgba(242,235,227,.10)` |
| `--doc-border-strong` | `#000000` | `rgba(26,24,20,.28)` | `#000000` | `rgba(242,235,227,.20)` |
| `--doc-text-primary` | `#000000` | `#1a1814` | `#000000` | `#f2ebe3` |
| `--doc-text-secondary` | `#111111` | `#3d3830` | `#111111` | `#cfc5b8` |
| `--doc-text-muted` | `#444444` | `#6b6458` | `#333333` | `#8f877c` |
| `--doc-accent` | `#0047ff` | `#1a1814` | `#000000` | `#e8a838` |
| `--doc-accent-soft` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `rgba(232,168,56,.12)` |
| `--doc-accent-hover` | `#0036cc` | `#000000` | `#000000` | `#f0b84a` |
| `--doc-on-accent` | `#ffffff` | `#fffdf8` | `#ffffff` | `#0a0b0f` |
| `--doc-shadow-sm` | `2px 2px 0 rgba(0,0,0,.12)` | `0 1px 2px rgba(26,24,20,.08), 0 5px 14px rgba(26,24,20,.05)` | `none` | `0 1px 2px rgba(0,0,0,.55), 0 7px 18px rgba(0,0,0,.28)` |
| `--doc-shadow-md` | `3px 3px 0 rgba(0,0,0,.14)` | `0 2px 4px rgba(26,24,20,.1), 0 8px 20px rgba(26,24,20,.06)` | `none` | `0 12px 32px rgba(0,0,0,.55)` |
| `--doc-radius` / `-sm` | `12px` / `8px` | `0` / `0` | `0` / `0` | `10px` / `8px` |

### 13.2 Ported Notes-only tokens (same values as Notes §13.2)

| Token | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `--doc-control-border` | `#000000` | `#8a8173` | `#000000` | `#7a7268` |
| `--doc-focus-ring` | `0 0 0 3px #e8f0ff, 0 0 0 5px #0047ff` | `0 0 0 2px #1a1814` | `outline: 3px solid #000000` (offset 2px) | `0 0 0 2px #e8a838` (solid) |
| `--doc-link` | `#0047ff` | `#2b4c7e` | `#0033cc` | `#8fb3e8` |
| `--doc-row-selected-bg` | `#e8f0ff` | `#efe9dc` | `#c8c8c6` | `#2d281f` |
| `--doc-mark-bg` | `#fff1a8` | `#f1e2a6` | `#ffe500` | `#544224` |
| `--doc-code-bg` | `#f3f5f8` | `#f5f0e6` | `#dcdcda` | `#0d1117` |
| `--doc-ok` | `#0a7a3d` | `#2f5d3a` | `#006b2e` | `#6fcf8e` |
| `--doc-warn` | `#8a5300` | `#7a5600` | `#8a3d00` | `#e0be7a` |
| `--doc-danger` | `#c8102e` | `#9b1c1c` | `#b00000` | `#ff6b6b` |
| `--doc-proposal-rail` | `#0047ff` | `#2b4c7e` | `#000000` | `#e8a838` |
| `--doc-diff-add-bg` | `#e6f4ea` | `#e9efe1` | `#c9e8d2` | `#16291e` |
| `--doc-diff-add-fg` | `#0a5c2e` | `#2f5d3a` | `#004d21` | `#8fe0a8` |
| `--doc-diff-del-bg` | `#fde8ea` | `#f5e4e1` | `#f2c9c9` | `#2e1719` |
| `--doc-diff-del-fg` | `#a10e25` | `#8a1a1a` | `#8f0000` | `#ff9a9a` |
| `--doc-diff-hunk-bg` / `-fg` | `var(--doc-code-bg)` / `var(--doc-text-muted)` | same | same | same |
| `--doc-body-font` (View, Preview; ex `--note-editor-font`) | `"IBM Plex Sans", system-ui, sans-serif` | `"Crimson Pro", Georgia, serif` | `"IBM Plex Mono", ui-monospace, monospace` | `"Source Sans 3", system-ui, sans-serif` |
| `--doc-body-size` / `-leading` | `1.0625rem` / `1.65` | `1.1875rem` / `1.6` | `1rem` / `1.6` | `1.0625rem` / `1.65` |

Not ported (no Docs concept): `--note-nb-*`, `--note-nb-fill-pct`, `--note-capture-rail`, `--note-editor-measure` (replaced by `--doc-measure`).

### 13.3 Docs-only tokens (all skins)

| Token | Value | Use |
|---|---|---|
| `--doc-mono` | `"IBM Plex Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace` | Source textarea (**all** skins, **Δ Notes**), code blocks, diffs |
| `--doc-source-size` / `-leading` | `.9375rem` / `1.6` | Source textarea |
| `--doc-measure` | `72ch` | Reading/writing column, Split preview half |
| `--doc-contents-w` | `200px` | Contents column (≥ 1400px) |
| `--doc-rail-w` / `--doc-strip-w` | `260px` / `44px` | Rail |
| `--doc-drawer-w` | `420px` | Drawer |
| `--doc-bottom-bar-h` | `56px` | Mobile bar |

**Mermaid theme map** (not a CSS token; read by the hydration script from `data-bs-theme`): `light` → `neutral`, `dark` → `dark`.

### 13.4 Contrast (WCAG 2.x)

Computed with the WCAG 2.x formula (sRGB linearization, `L = 0.2126R + 0.7152G + 0.0722B`, ratio `(L1+.05)/(L2+.05)`) over the exact hex values in §13.1–13.2. Targets: **text ≥ 4.5:1**; **UI boundaries, focus rings and meaningful rails ≥ 3:1**. Values are identical to Notes §13.4 because the tokens are identical; Docs-specific rows (lease/409/draft banners, comment quotes, Contents rail, warn on soft) were computed for this spec.

**Text (≥ 4.5:1)**

| Pair (where used) | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `text-primary` / `bg-surface` (body, title) | 21.00 | 17.44 | 17.75 | 15.30 |
| `text-primary` / `bg-app` | 17.87 | 16.45 | 14.71 | 16.64 |
| `text-primary` / `bg-soft` (409 banner, draft banner) | 21.00 | 15.61 | 13.48 | 15.84 |
| `text-primary` / `bg-elevated` (drawer) | 21.00 | 17.44 | 18.73 | 14.27 |
| `text-primary` / `bg-input` (source textarea, title input) | 21.00 | 17.73 | 21.00 | 16.01 |
| `text-primary` / `code-bg` (code blocks) | 19.23 | 15.61 | 15.29 | 16.01 |
| `text-primary` / `row-selected-bg` (selected rail row) | 18.34 | 14.65 | 12.53 | 12.38 |
| `text-primary` / `mark-bg` (search highlight) | 18.40 | 13.65 | 16.46 | 8.14 |
| `text-secondary` / `bg-surface` (Contents items, `ctx` lines, Agent chip) | 18.88 | 11.43 | 15.96 | 10.62 |
| `text-secondary` / `bg-soft` (lease banner) | 18.88 | 10.23 | 12.12 | 10.99 |
| `text-secondary` / `code-bg` (comment `> quote`) | 17.29 | 10.23 | 13.75 | 11.11 |
| `text-muted` / `bg-surface` (meta line, status line, save state) | 9.74 | 5.76 | 10.68 | 5.10 |
| `text-muted` / `bg-app` | 8.29 | 5.43 | 8.85 | 5.55 |
| `text-muted` / `bg-soft` | 9.74 | 5.15 | 8.11 | 5.28 |
| `text-muted` / `bg-elevated` (drawer meta) | 9.74 | 5.76 | 11.27 | **4.76** |
| `text-muted` / `code-bg` (diff hunk header) | 8.92 | 5.15 | 9.20 | 5.34 |
| `link` / `bg-surface` | 6.28 | 8.47 | 7.57 | 8.42 |
| `link` / `bg-elevated` (links in comments) | 6.28 | 8.47 | 7.99 | 7.86 |
| `on-accent` / `accent` (primary buttons, active mode segment, nav badge) | 6.28 | 17.44 | 21.00 | 9.45 |
| `ok` / `bg-surface` | 5.43 | 7.52 | 5.65 | 9.47 |
| `warn` / `bg-surface` (stale line, `⚠ Not saved`) | 6.33 | 6.54 | 6.46 | 10.17 |
| `warn` / `bg-soft` (`⚠` in the 409 banner) | 6.33 | 5.85 | **4.90** | 10.53 |
| `danger` / `bg-surface` (`Delete forever`, diagram/math errors) | 5.88 | 8.02 | 6.24 | 6.52 |
| `on-accent`-equivalent / `danger` (confirm buttons) | 5.88 | 8.02 | 7.38 | 7.09 |
| `diff-add-fg` / `diff-add-bg` | 7.16 | 6.51 | 7.66 | 9.78 |
| `diff-del-fg` / `diff-del-bg` | 6.87 | 7.61 | 6.45 | 8.25 |

**UI components (≥ 3:1)**

| Pair (where used) | `hey` | `ledger` | `brutalist` | `obsidian` |
|---|---|---|---|---|
| `control-border` / `bg-surface` (inputs, mode control, Agent chip) | 21.00 | 3.78 | 17.75 | 3.82 |
| `control-border` / `bg-input` | 21.00 | 3.84 | 21.00 | 4.00 |
| `control-border` / `bg-soft` | 21.00 | **3.38** | 13.48 | 3.95 |
| `control-border` / `bg-elevated` (drawer inputs) | 21.00 | 3.78 | 18.73 | 3.56 |
| focus-ring color / `bg-surface` | 6.28 | 17.44 | 17.75 | 8.69 |
| `accent` / `bg-surface` (Contents current rail, active nav) | 6.28 | 17.44 | 17.75 | 8.69 |
| `accent` / `bg-elevated` (active drawer tab) | 6.28 | 17.44 | 18.73 | 8.10 |
| `proposal-rail` / `bg-surface` | 6.28 | 8.47 | 17.75 | 8.69 |
| `diff-add-fg` rail / `bg-surface` | 8.13 | 7.52 | 8.52 | 11.54 |
| `diff-del-fg` rail / `bg-surface` | 8.06 | 9.21 | 8.19 | 8.90 |

**Minimums:** text **4.76:1** (`text-muted` on obsidian `bg-elevated`); warn text 4.90:1 (brutalist `bg-soft`); diff text 6.45:1; UI **3.38:1** (`control-border` on ledger `bg-soft`). Every listed pair passes its target.

**Not covered by this table, and therefore not claimed:**

- `--doc-border-subtle` / `--doc-border-strong` in `ledger` and `obsidian` are below 3:1 by design (hairline dividers, as in Notes §13.4). They MUST NOT be the only boundary of a control, the Split divider's meaning, or a drawer tab; those use `--doc-control-border`.
- Mermaid's internal `neutral` / `dark` theme colors and KaTeX glyph rendering (inherits `currentColor`, so it matches the row it sits in). P5 visual checks MUST eyeball one diagram per skin; no ratio is claimed.
- User-chosen `--share-accent` other than the default (guarded at save time, §9).

**`/share.php`** (`--share-*`)

| Pair | Ratio |
|---|---|
| `--share-text` / `--share-surface` | 18.47 |
| `--share-text` / `--share-bg` | 17.23 |
| `--share-text` / `--share-code-bg` | 16.78 |
| `--share-muted` / `--share-surface` | 6.00 |
| `--share-muted` / `--share-bg` | 5.59 |
| `--share-muted` / `--share-code-bg` | 5.45 |
| `--share-accent` (`#0047ff`) / `--share-surface` | 6.28 |
| `--share-accent` / `--share-bg` | 5.86 |

P5 MUST add a PHP CLI contrast check (no Node) that parses the four skin files and `share.css`, recomputes every row above, and exits non-zero below target. The `share_accent` setting is validated with the same function.

### 13.5 Skin guardrails

Notes §13.5 applies with `--doc-*` names: never derive status or diff colors from `--doc-accent` (ledger and brutalist accents are black); brutalist display type only on `.page-header__title`, never on the article, source, diffs, comments or drawer, and never `text-transform: uppercase` there; HEY stamp frames on cards, drawer, modals and buttons, never on tree rows, table rows or diff lines; brutalist layers always add `2px solid var(--doc-border-strong)`; obsidian gold is identity, never alarm; fonts load only for the active skin, plus IBM Plex Mono for `--doc-mono`; `/share.php` loads no skin fonts; `prefers-reduced-motion: reduce` disables drawer, toast, bubble and card-collapse transitions. No pulsing or bouncing anywhere.

---

## 14. Keyboard (desktop; ignored while typing unless noted)

**Global:** `⌘/Ctrl+K` search (works in inputs) · `/` companion · `?` cheat-sheet modal · `[` toggle rail · `N` new document in the current folder · `G` then `D` Docs home · `G` then `P` Proposals.
**View:** `E` Edit (or Edit anyway) · `C` drawer → Comments · `H` drawer → History.
**Edit:** `⌘/Ctrl+S` Save (works in inputs) · `⌘/Ctrl+E` cycle modes (§5.3) · `⌘/Ctrl+B` / `⌘/Ctrl+I` bold / italic (textarea) · `Tab` two spaces · `Esc` leaves the textarea.
**Comments composer:** `⌘/Ctrl+Enter` posts.
**Proposals:** `J`/`K` focus · `A` Accept · `E` Edit & Accept · `R` Reject — focused card only.

Every shortcut decorates a visible control; none is the only way to do something.

---

## 15. Out of v1

CRDT, WebSockets, live cursors, presence avatars or counters · Word-style ribbon, print-layout engine, WYSIWYG or block editor · a helper row beyond 7 buttons · line numbers or a vendored code editor · code syntax highlighting · scroll-position or bidirectional Split sync · a length-based default mode · range-anchored comments, threaded replies, comment editing, comments in FTS5, comments on `/share.php` · bulk proposal actions of any kind, `comment` proposal cards · version-pinned share links, multiple links per document · DOCX or PDF import, lossless DOCX round-trip, export wizards or options dialogs · Trash as a nav or rail item · lease state on the rail, folder pages or search · shelves/books/chapters, Starred, Templates, Drafts · a named companion persona · a fourth drawer tab · swapping Sanctum Tasks' document store (Tasks Doc #NNN links stay on Tasks) · Files/Drive, Forms, Grist · hostname, deploy or `.htaccess` work.

---

## 16. Acceptance checklist (P4/P5 PR review)

- [ ] Top nav is exactly `Docs | Proposals (n) | Agents | ⚙ Settings`, plus a `Search ⌘K` button. No Comments, History, Trash, Recent or Shared items.
- [ ] `<html>` carries `data-skin-comp` and `data-bs-theme`; `body` carries `data-doc-overlay` (open-count) and `data-doc-mode`; `main#doc-main` carries context JSON with exactly the §2.3 keys and no document content.
- [ ] The rail is one nested tree (folders then documents, A–Z) with no Trash and no lease/comment/proposal state.
- [ ] The Docs home shows `Recently updated` (≤ 8), top-level folders, and `section#doc-trash` only when a trashed document exists; `Restore` works from there.
- [ ] View's primary is `Edit`; it reads `Edit anyway` (outline) while another user holds an unexpired lease, with the banner "{name} is editing". A lapsed lease shows nothing.
- [ ] Edit's primary is `Save`; the change note is optional; no autosave revisions; local drafts are offered back and cleared on Save and Sign out.
- [ ] At `≥ 1200px` the mode control is `Write | Split | Preview` with Split default; below, `Write | Preview` only and `?mode=split` → `write`. No length-based default.
- [ ] Split uses the server renderer after 600ms idle, Mermaid `securityLevel: 'strict'`, caret-follows-heading only, and shows `Refresh preview` above 200 KB.
- [ ] `#doc-helper-row` has exactly 7 buttons `H · B · I · Link · Image · Code · Table` that only insert syntax.
- [ ] Contents: sticky 200px column at `≥ 1400px` in View/Preview for ≥ 3 headings; popover otherwise; never in the drawer.
- [ ] `⋯` holds `Download .md`, `Export PDF`, `Export DOCX (one-way)`, `Move…`, `Move to Trash`; each export is one click with no dialog of ours.
- [ ] Exactly one `#doc-drawer` with exactly 3 tabs `Comments · History · {name}`. Comments are flat, resolvable, never in the body, FTS5 or share page.
- [ ] Proposal cards render `± Patch` / `⇄ Replace` only; stale disables `Accept` only; a live lease warns but never disables; no bulk UI or endpoint.
- [ ] Agents shows `Read-only · Propose · Full control` with the §8 sentences verbatim; default `propose`; enum `read_only | propose | full_manage`.
- [ ] `/share.php` serves the current version, has no skin, comments or bubble, renders Mermaid/KaTeX from vendored files, serves only referenced images, gives identical 404s, and sends the §11 headers.
- [ ] No markup or CSS contains the companion's name; the label comes from `DOCS_COMPANION_NAME` (default `Companion`).
- [ ] 0px horizontal overflow at 390×844, 1280×800 and 1440×900 in every skin (§3.1).
- [ ] The PHP contrast script passes every §13.4 row.
