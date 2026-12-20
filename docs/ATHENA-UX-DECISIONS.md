# Sanctum Docs — Athena UX Critique & Locked Calls (P0-3)

**Date:** 2026-12-20
**Reviewed:** `docs/UX-CANDIDATES.md` (P0-2, Tasks Doc #2068)
**Constraints:** Architecture Tasks Doc #2066 · Visionboard Tasks Doc #2067 · shipped P1-1 schema (`tools/migrations/001_initial.sql`) and config (`public/includes/config.php`)
**Output:** [`VISUAL-SPEC.md`](VISUAL-SPEC.md) (LOCKED)

This file records Athena's critique exactly as given, then the lock Otto applied. Athena's picks are the UX lock **except where they contradict Doc #2066 or the shipped schema/config**. Two picks were overridden on that rule (§2.1, §2.2). Both are recorded with her reasoning so the dissent stays visible.

---

## 1. Athena's critique (verbatim)

> **ATHENA UX CRITIQUE — Docs P0-3 (review of Doc #2068 / UX-CANDIDATES.md)**
>
> Overall: the candidate set is sound and I agree with most recommended picks. The strongest property is that every escape hatch already exists in the sibling apps (⤢ expand, 409 banner, drawer caps), so nothing here needs a tutorial. Verdicts per call:
>
> **1. Split vs Write|Preview — lock B.** `Write | Split | Preview`, Split only ≥1200px, Split default there. The argument is correct: for Markdown-canonical docs with Mermaid and KaTeX, the toggle loop is a real productivity tax, and Split costs one grid plus a debounced renderer call. Notes' ban was right for short notes and is not precedent for Docs. Accept all six locked constraints. One refinement, take or leave: persisting the last mode per user (already spec'd) will self-correct for people writing mostly short docs, so don't add a length-based default on top — that's a conditional nobody asked for.
>
> **2. Companion label — neutral placeholder, no persona.** Ship `Assistant` via `DOCS_COMPANION_NAME`, nothing hard-coded. Mark has not named one and inventing a persona is exactly the kind of thing he should get to do himself. If he names it later it's a one-line config change; until then the label is honest. Don't ask him to name it now either — it'll come up naturally the first time he uses the app.
>
> **3. Save model — explicit Save, change note optional.** Autosave revisions would destroy History's usefulness on long docs; the audit trail is a Docs product feature, not noise to manage. Local draft recovery is the right substitute. Keep the change note optional — a required field turns a one-line typo fix into a form.
>
> **4. Lease — TTL 5 minutes, renewed on activity (heartbeat ~60s while typing), silent expiry.** The banner should only ever show while a lease is *actively* held; a lapsed lease should look like no lease at all, never "lease expired." Keep `Edit anyway` as the exact wording — it says precisely what the button does and admits the lease is a courtesy. The lease must never block, including never disabling Save for the lease holder after TTL lapse.
>
> **5. Helper row — keep the 7 buttons.** Image upload genuinely has no keyboard-only equivalent in an ACL-gated store, and once one button exists, H·B·I·Link·Image·Code·Table is the honest KISS ceiling. Lock the cap as a hard number in the spec, not prose ("at most 7" has a way of becoming 9). Buttons insert syntax only; no transforms, ever. That's the line between a helper row and a ribbon.
>
> **6. Contents — lock 1400px / ≥3 headings.** 1200px is already spent hosting Split's two columns; a third 200px column there starves the article. Two placements of one list is learn-once, not a tutorial.
>
> **7. Share links — current version, never pin.** Pinning creates two mental models and stale-link confusion for zero real use case; the .md download *is* the pin when someone needs a frozen copy. Comments never public — confirmed, non-negotiable.
>
> **8. Agent comments — yes for `propose` and `full_manage`, no for `read_only`.** Comments are the cheap collaboration channel; proposals are the heavy one. Comments never touch canonical Markdown, so they're safe at the propose level. The mapping is clean: read_only reads; propose reads + comments + proposes; full_manage does everything. Comments out of FTS5 in v1 — agreed; searching non-canonical text mixed into canonical results is confusing, add it later if asked. Quote-on-select: include in v1 — it's a pre-filled string, not an anchoring engine, and it's 90% of the value of range anchors.
>
> **9. Policy labels — lock the shipped three, render them in plain words.** Read-only · Propose · Full control. With one plain sentence each in the Agents screen: "Can read everything, change nothing." / "Can comment and propose changes; nothing ships without a human yes." / "Can create, edit and save directly." Don't invent five levels; the three-level enum matches how the fleet actually works.
>
> **10. Tutorial-risk / Notes-copy flags:**
> - The lease UI is correctly minimal (two surfaces). Keep it that way; the moment lease state appears on the tree or folder page it becomes a status system people have to learn.
> - The proposal flow (global queue + doc banner + stale guard + full-diff escape) is the densest part of the spec but each piece is single-purpose and the verbs are plain. Approve.
> - One real gap: **Trash has no home.** `Move to Trash` exists in the ⋯ menu and Trash is banned from nav, but nothing in the candidates says where a trashed doc is listed or restored from. Name it — I'd put a Trash section at the bottom of the root folder page (visible only when non-empty), consistent with "sort order, not a place."
> - Export: cut DOCX from v1. One-way Markdown→DOCX needs a rendering dependency for a lossy result nobody has asked for yet; `Download .md` + PDF-via-print-CSS are the no-build KISS answers. Add DOCX the day someone actually requests it. Code highlighting: out of v1, agreed — fenced monospace is enough and a vendored highlighter is a second JS surface to test.
> - The `⌘/Ctrl+E` mode cycle is fine since the visible segmented control exists; shortcuts decorate buttons here, they don't replace them. Good.
>
> **Nothing in the candidates makes Docs a tutorial or a Notes clone.** The deltas from Notes are all justified by the canonical-Markdown reality (read-first, mono source, image button, title-as-metadata, proposals-not-inbox). The one thing I'd watch in build: every additional mode (Split) and surface (Contents column) is testable surface — keep P5 slices in the same order as Notes' so the tested CSS keeps porting 1:1.
>
> That's my full pass — the only genuinely open question I'd bounce back to the candidates doc is the Trash placement, since everything else had a defensible pick already.

---

## 2. Lock applied (input for `VISUAL-SPEC.md`)

`A`-numbers below index Athena's calls; `VISUAL-SPEC.md` §0.1 restates the lock with its own `L`-numbers.

| # | Call | Athena | **Locked** | Spec |
|---|---|---|---|---|
| A1 | Editor modes | B, all six constraints, no length-based default | **As Athena.** `Write \| Split \| Preview`; Split only `≥ 1200px` and the default there; the six constraints locked with a 200 KB size guard; no length-based default. | §5.3 |
| A2 | Companion label | Placeholder `Assistant`, no persona | **Overridden in the default string only** (§2.1). `DOCS_COMPANION_NAME` stays the source; shipped default stays `Companion`. No persona. | §12 |
| A3 | Save model | Explicit Save, optional note, local draft | **As Athena.** | §5.6 |
| A4 | Lease | 5 min TTL, ~60s heartbeat, silent expiry, `Edit anyway`, never blocks | **As Athena.** | §5.7 |
| A5 | Helper row | 7 buttons, hard number, insert syntax only | **As Athena.** Hard cap **7**: `H · B · I · Link · Image · Code · Table`. | §5.4 |
| A6 | Contents | 1400px / ≥ 3 headings | **As Athena.** | §5.2 |
| A7 | Share links | Current version, never pin; comments never public | **As Athena.** | §11 |
| A8 | Agent comments | `propose` + `full_manage` yes, `read_only` no; out of FTS5; quote-on-select in v1 | **As Athena.** | §7.2, §8 |
| A9 | Policy labels | Read-only · Propose · Full control + three sentences | **As Athena.** Enum stays `read_only` / `propose` / `full_manage`. | §8 |
| A10 | Trash | Section at the bottom of the root folder page, only when non-empty | **As Athena.** Restore lives there. Trash is not a nav or rail item. | §4.4 |
| A11 | DOCX | Cut from v1 | **Overridden** (§2.2). DOCX stays in v1 as one click in `⋯`. | §5.9 |
| A12 | Code highlighting | Out of v1 | **As Athena.** | §15 |
| A13 | `⌘/Ctrl+E` | Fine, decorates the visible control | **As Athena.** | §14 |
| A14 | Lease surfaces | Two only; never tree or folder page | **As Athena.** | §5.7 |
| A15 | P5 slice order | Same order as Notes so CSS ports 1:1 | **Recorded** as a SHOULD for the build plan. | header |

Locked by Otto from the candidates' open calls that Athena did not address (§4.2 of `UX-CANDIDATES.md`):

| # | Open call | **Locked** | Spec |
|---|---|---|---|
| O1 | Folders | Explicit `folders` rows (shipped P1-1). Nested tree + folder page. Delete only when the folder holds no subfolders and no documents, trashed included (`ON DELETE RESTRICT`). | §4 |
| O2 | Local draft privacy | Drafts are keyed by user and document, cleared on successful Save and on Sign out. | §5.6 |
| O3 | Accept during a live lease | Warn inline; `Accept` stays enabled. | §6.3 |
| O4 | Proposal types | `± Patch` and `⇄ Replace` only render as cards. | §6.2 |
| O5 | PDF path | Print CSS of View (no build, no server renderer). Still one click. | §5.9 |
| O6 | Out of v1 | No CRDT, live cursors, presence, Word ribbon, bulk proposals, Tasks document-store swap, hostname or deploy. | §15 |

### 2.1 Companion default — `Companion`, not `Assistant`

Athena asked for the placeholder `Assistant`. P1-1 already shipped `DOCS_COMPANION_NAME` with default `Companion` (`public/includes/config.php`, asserted in `tests/php/Unit/ConfigTest.php`). Both are neutral placeholders; neither is a persona, and Athena's real requirement — **no invented persona, nothing hard-coded, renaming is one line of config** — holds either way. The lock keeps the shipped default so the spec and the code agree without a schema/config churn. Visible label: `Ask Companion`.

If Mark prefers `Assistant`, it is a one-line default change in `config.php` plus the one assertion in `ConfigTest.php`; no markup or CSS changes, because none may contain the name.

### 2.2 DOCX — kept in v1 (Athena's dissent recorded)

**Athena's position:** cut DOCX from v1. One-way Markdown → DOCX needs a rendering dependency for a lossy result nobody has asked for; `Download .md` + PDF via print CSS are the no-build answers. Add DOCX the day someone requests it.

**Why it is overridden:** Architecture Doc #2066 lists "One-way export to PDF and DOCX" under **In v1**. Mark set that scope; a UX review does not remove an architecture line item. Athena's KISS concerns are honoured in the *shape*:

- `Export DOCX` is **one click** in the View header `⋯` menu. No wizard, no options dialog, no import, no round-trip.
- It is labelled one-way in the menu (`Export DOCX (one-way)`).
- The writer MUST stay inside the no-build rule (pure PHP, zero runtime Composer deps per Doc #2066). Mermaid and KaTeX export as their source text in monospace, not as rendered images, so no headless renderer is required. That is the "lossy" part, stated up front rather than hidden.

If Mark later agrees with Athena, removing one `⋯` menu item and one endpoint is the whole change.

### 2.3 Schema-driven adjustments to the candidates

The candidates were written before P1-1's schema was reviewed against them. The lock follows the shipped schema:

| Candidate said | Shipped schema | **Locked** |
|---|---|---|
| Comment **threads with replies**, `on v{n}` | `document_comments` has no `parent_id` and no version column | Flat document comments, each with `Resolve` / `Reopen`. A reply is a new comment (quote-on-select pre-fills context). No `on v{n}` label. |
| Many share links per doc, per-link `Allow .md download` | `documents.share_token` + `share_expires_at` (one link per doc), no download flag | One share link per document. `Download .md` is always offered on the share page (it is the "pin", per Athena item 7). |
| Root folder page | No root folder row; `documents.folder_id` is `NOT NULL` | The Docs home (`/admin/index.php`) **is** the root folder page. Top-level folders have `parent_id IS NULL`. New documents created from the home go to a top-level `Unfiled` folder (follow-up below). |
| Two proposal types | `proposal_type IN ('patch','replace','comment')` | Cards render `patch` and `replace` only. Agent comments post directly as comments (A8), not as proposals. |

**Follow-ups for backend slices (not done in P0-3; no schema edits here):**

1. Seed one top-level folder `Unfiled` (`directory_path` `/unfiled`) on first run, mirroring Notes' `Unfiled`, so `+ New document` from the home always has a target.
2. Decide whether `proposal_type = 'comment'` stays in the CHECK constraint. The UI never renders it (§6.2). Until decided, the API MUST NOT create `comment` proposals; agent comments go to `document_comments`.
