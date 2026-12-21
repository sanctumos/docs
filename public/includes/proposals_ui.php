<?php
// Sanctum Docs - Proposals inbox and Agent policies HTML (P5-3). Contract: docs/VISUAL-SPEC.md §6, §8, §10, §14.
//
// /admin/proposals.php decides one card at a time (Accept · Edit & Accept · Reject); there is no bulk anything
// (§6.4). Accept / Reject go through the existing JSON API (accept-proposal.php, reject-proposal.php); Edit & Accept
// opens /admin/doc.php?…&proposal={id} and its `Save & Accept` posts the edited text to accept-proposal.php. Reject's
// Undo toast (Undo, "Tell {agent} why") posts to proposals.php itself (docsProposalsPagePost).
// /admin/agents.php edits each agent's all-folders policy (folder_id IS NULL) with an explicit `Save policy`.
//
// The diff is the one `.doc-diff` component (docsDiffHtml in workspace.php); nothing here computes a second diff.

require_once __DIR__ . '/workspace.php';
require_once __DIR__ . '/proposals.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/audit.php';

/** `replace` cards clamp at this many diff lines behind `Show full diff` (§6.2). */
const DOCS_PROPOSAL_CLAMP_LINES = 24;
/** Rationale shows one line of at most this many characters; the full text sits in `title` (§6.2). */
const DOCS_PROPOSAL_RATIONALE_CHARS = 140;
/** `Decided in the last 7 days` (§6.1). */
const DOCS_PROPOSAL_DECIDED_DAYS = 7;

/**
 * Policy levels in UI order (L9): enum => [label, sentence]. The sentences are Athena's, verbatim (§8).
 */
const DOCS_POLICY_UI = [
    'read_only' => ['Read-only', 'Can read everything, change nothing.'],
    'propose' => ['Propose', 'Can comment and propose changes; nothing ships without a human yes.'],
    'full_manage' => ['Full control', 'Can create, edit and save directly.'],
];

/** The first-time Full control confirm (§8), verbatim. */
const DOCS_FULL_CONTROL_CONFIRM = 'This agent will change your documents without asking. Every change stays in History.';

// ------------------------------------------------------------------ proposal pieces

/** `± Patch` / `⇄ Replace`; null for anything else (`comment` proposals are never rendered, §6.2). */
function docsProposalTypeLabel(string $type): ?string
{
    return match ($type) {
        'patch' => '± Patch',
        'replace' => '⇄ Replace',
        default => null,
    };
}

/** Lower-case noun for sentences: "Scout's patch". */
function docsProposalTypeNoun(string $type): string
{
    return $type === 'replace' ? 'replace' : 'patch';
}

/** The proposal author's display name (display name, else username). */
function docsProposalAgentName(array $p, array $people): string
{
    return $people[(int)$p['created_by_user_id']]['name'] ?? (string)$p['author_username'];
}

/** Default Accept change note: "Accepted {agent}'s {type}" (§6.3). */
function docsProposalAcceptSummary(array $p, array $people): string
{
    return 'Accepted ' . docsProposalAgentName($p, $people) . "'s " . docsProposalTypeNoun((string)$p['proposal_type']);
}

/** One-line rationale (≤ 140 characters, `…` when cut). */
function docsProposalRationaleLine(string $rationale): string
{
    $line = trim((string)preg_replace('/\s+/u', ' ', $rationale));
    if (mb_strlen($line) <= DOCS_PROPOSAL_RATIONALE_CHARS) {
        return $line;
    }
    return rtrim(mb_substr($line, 0, DOCS_PROPOSAL_RATIONALE_CHARS - 1)) . '…';
}

/**
 * The card's `.doc-diff`: the document at `base_version` (what the agent saw) → the proposed text, with the title
 * pair first when `proposed_title` is set and differs. Falls back to the live body if the base revision is missing.
 */
function docsProposalDiffHtml(array $p, PDO $db): string
{
    $base = docsGetRevision((int)$p['document_id'], (int)$p['base_version'], $db);
    if ($base === null) {
        $row = docsFetchDocumentRow((int)$p['document_id'], $db) ?? ['title' => '', 'body_md' => ''];
        $base = ['title' => (string)$row['title'], 'body_md' => (string)$row['body_md']];
    }
    $proposed = array_key_exists('proposed_body_md', $p) ? (string)$p['proposed_body_md'] : (string)(docsFetchProposalRow((int)$p['id'], $db)['proposed_body_md'] ?? '');
    $title = null;
    if ($p['proposed_title'] !== null && (string)$p['proposed_title'] !== (string)$base['title']) {
        $title = ['old' => (string)$base['title'], 'new' => (string)$p['proposed_title']];
    }
    $html = docsDiffHtml(docsComputeLineDiff((string)$base['body_md'], $proposed), $title, 'Proposed changes');
    if ($p['proposal_type'] === 'replace' && substr_count($html, 'class="doc-diff__line"') > DOCS_PROPOSAL_CLAMP_LINES) {
        $html = '<div class="doc-proposal__diff" data-clamp="' . DOCS_PROPOSAL_CLAMP_LINES . '">' . $html
            . '<button type="button" class="btn btn-link btn-sm doc-proposal__more" data-show-full-diff aria-expanded="false">Show full diff</button></div>';
    } else {
        $html = '<div class="doc-proposal__diff">' . $html . '</div>';
    }
    return $html;
}

/**
 * `article.doc-proposal[data-proposal-id][data-proposal-type][data-doc-id][data-base-version][data-stale]` (§2.5, §6.2).
 * Actions, one card at a time: **Accept** (primary; disabled while stale) · Edit & Accept (outline) · Reject (text).
 * A live lease by another human adds a muted line and never disables anything.
 *
 * @param array<int,array{name:string,agent:bool}> $people
 */
function docsRenderProposalCard(array $p, array $viewer, array $people, PDO $db): string
{
    $label = docsProposalTypeLabel((string)$p['proposal_type']);
    if ($label === null || $p['status'] !== 'pending') {
        return '';
    }
    $id = (int)$p['id'];
    $docId = (int)$p['document_id'];
    $base = (int)$p['base_version'];
    $live = (int)$p['live_version'];
    $stale = $base !== $live;
    $agent = docsProposalAgentName($p, $people);
    $isAgent = $people[(int)$p['created_by_user_id']]['agent'] ?? ($p['author_account_type'] === 'agent');
    $docTitle = (string)$p['document_title'] !== '' ? (string)$p['document_title'] : 'Untitled';
    $noun = docsProposalTypeNoun((string)$p['proposal_type']);
    $row = docsFetchDocumentRow($docId, $db);
    $holder = $row === null ? null : docsLeaseHolderName(docsShapeDocument($row, false), (int)$viewer['id'], $db);
    $staleWhy = 'Document changed since this proposal (v' . $base . ' → v' . $live . ')';

    $html = '<article class="doc-proposal doc-card" tabindex="0" data-proposal-id="' . $id . '" data-proposal-type="' . docsE($p['proposal_type']) . '"'
        . ' data-doc-id="' . $docId . '" data-base-version="' . $base . '" data-live-version="' . $live . '" data-stale="' . ($stale ? '1' : '0') . '"'
        . ' data-agent="' . docsE($agent) . '" data-type-noun="' . $noun . '" data-accept-summary="' . docsE(docsProposalAcceptSummary($p, $people)) . '"'
        . ' aria-labelledby="doc-proposal-' . $id . '-title">' . "\n";
    $html .= '<header class="doc-proposal__head"><span class="doc-proposal__meta">'
        . '<span class="doc-proposal__type">' . $label . '</span> · <span class="doc-proposal__agent">' . docsE($agent) . '</span>' . ($isAgent ? docsAgentChip() : '')
        . ' · ' . docsTimeTag((string)$p['created_at']) . '</span>'
        . '<span class="doc-proposal__base">based on v' . $base . '</span></header>' . "\n";
    $html .= '<h2 class="doc-proposal__target" id="doc-proposal-' . $id . '-title"><a href="/admin/doc.php?id=' . $docId . '">→ ' . docsE($docTitle) . '</a></h2>' . "\n";
    $rationale = trim((string)$p['rationale']);
    if ($rationale !== '') {
        $html .= '<p class="doc-proposal__rationale" title="' . docsE($rationale) . '">“' . docsE(docsProposalRationaleLine($rationale)) . '”</p>' . "\n";
    }
    $html .= '<p class="doc-proposal__stale" data-stale-line' . ($stale ? '' : ' hidden') . '><span aria-hidden="true">▲</span> <span data-stale-text>' . docsE($staleWhy) . '</span></p>' . "\n";
    if ($holder !== null) {
        $html .= '<p class="doc-proposal__lease" data-lease-line>' . docsE($holder) . " is editing; their next save will conflict.</p>\n";
    }
    $html .= docsProposalDiffHtml($p, $db) . "\n";
    $html .= '<div class="doc-proposal__actions" role="group" aria-label="Decide">'
        . '<button type="button" class="btn btn-primary btn-sm" data-proposal-action="accept" aria-keyshortcuts="A"'
        . ($stale ? ' disabled title="' . docsE($staleWhy . '. Use Edit & Accept to review it against the current version.') . '"' : ' title="Accept (A)"') . '>Accept</button>'
        . '<a class="btn btn-outline-secondary btn-sm" data-proposal-action="edit" aria-keyshortcuts="E" title="Edit &amp; Accept (E)"'
        . ' href="/admin/doc.php?id=' . $docId . '&amp;mode=split&amp;proposal=' . $id . '">Edit &amp; Accept</a>'
        . '<button type="button" class="btn btn-link btn-sm doc-proposal__reject" data-proposal-action="reject" aria-keyshortcuts="R" title="Reject (R)">Reject</button>'
        . '<span class="doc-proposal__error" data-proposal-error role="alert" hidden></span>'
        . "</div>\n</article>\n";
    return $html;
}

/** Read-only row in `Decided in the last 7 days` (no actions). */
function docsRenderDecidedProposal(array $p, array $people): string
{
    $label = docsProposalTypeLabel((string)$p['proposal_type']) ?? '';
    $status = ucfirst((string)$p['status']);
    $docTitle = (string)$p['document_title'] !== '' ? (string)$p['document_title'] : 'Untitled';
    $agent = docsProposalAgentName($p, $people);
    $isAgent = $people[(int)$p['created_by_user_id']]['agent'] ?? false;
    $when = $p['reviewed_at'] ?? $p['updated_at'];
    return '<li class="doc-proposal-decided" data-proposal-id="' . (int)$p['id'] . '" data-status="' . docsE($p['status']) . '">'
        . '<span class="doc-proposal-decided__status">' . docsE($status) . '</span> '
        . '<span class="doc-proposal-decided__what">' . $label . ' · ' . docsE($agent) . ($isAgent ? docsAgentChip() : '')
        . ' → <a href="/admin/doc.php?id=' . (int)$p['document_id'] . '">' . docsE($docTitle) . '</a></span> '
        . '<span class="doc-muted">' . docsTimeTag((string)$when) . '</span>'
        . ((string)$p['review_note'] !== '' ? '<span class="doc-proposal-decided__note">“' . docsE((string)$p['review_note']) . '”</span>' : '')
        . "</li>\n";
}

/**
 * Data for /admin/proposals.php: pending patch/replace proposals oldest first, the `?doc=` filter, and those
 * decided in the last 7 days (newest decision first).
 *
 * @return array{filter_doc:?array,pending:list<array>,decided:list<array>,people:array<int,array{name:string,agent:bool}>}
 */
function docsProposalsPageData(array $query, PDO $db): array
{
    $docId = isset($query['doc']) && ctype_digit((string)$query['doc']) && (int)$query['doc'] > 0 ? (int)$query['doc'] : null;
    $filterDoc = $docId !== null ? docsGetDocument($docId, true, $db) : null;
    $scope = $filterDoc !== null ? ['document_id' => $filterDoc['id']] : [];
    $visible = static fn(array $p): bool => in_array($p['proposal_type'], DOCS_PROPOSAL_TYPES, true);
    $pending = array_values(array_filter(docsListProposals(['status' => 'pending', 'limit' => 500, 'include_body' => true] + $scope, $db), $visible));
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . DOCS_PROPOSAL_DECIDED_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
    $decided = [];
    foreach (['accepted', 'rejected', 'withdrawn'] as $status) {
        foreach (docsListProposals(['status' => $status, 'limit' => 500] + $scope, $db) as $p) {
            if ($visible($p) && (string)($p['reviewed_at'] ?? $p['updated_at']) >= $cutoff) {
                $decided[] = $p;
            }
        }
    }
    usort($decided, static fn(array $a, array $b): int => strcmp((string)($b['reviewed_at'] ?? $b['updated_at']), (string)($a['reviewed_at'] ?? $a['updated_at'])) ?: $b['id'] <=> $a['id']);
    $people = docsUserLabels(array_merge(array_column($pending, 'created_by_user_id'), array_column($decided, 'created_by_user_id')), $db);
    return ['filter_doc' => $filterDoc, 'pending' => $pending, 'decided' => $decided, 'people' => $people];
}

/** The whole inbox column (header, filter line, cards or the empty state, decided section). */
function docsRenderProposalsPage(array $data, array $viewer, PDO $db): string
{
    $n = count($data['pending']);
    $html = '<div class="doc-page doc-proposals-page" id="doc-proposals">' . "\n"
        . '<div class="page-header"><div><h1 class="page-header__title">Proposals</h1>'
        . '<p class="page-header__subtitle" data-proposals-count>' . $n . ' waiting</p></div></div>' . "\n";
    if ($data['filter_doc'] !== null) {
        $t = (string)$data['filter_doc']['title'] !== '' ? (string)$data['filter_doc']['title'] : 'Untitled';
        $html .= '<p class="doc-muted doc-proposals-filter" data-proposals-filter="' . (int)$data['filter_doc']['id'] . '">Showing proposals for “' . docsE($t) . '” · <a href="/admin/proposals.php">Show all</a></p>' . "\n";
    }
    $html .= '<p class="doc-empty" data-empty="proposals"' . ($n === 0 ? '' : ' hidden') . '>No proposals waiting. Agents\' suggested edits show up here. <a href="/admin/agents.php">Agents</a></p>' . "\n";
    $html .= '<div class="doc-proposal-queue" id="doc-proposal-queue" aria-label="Pending proposals" aria-keyshortcuts="J K A E R">' . "\n";
    foreach ($data['pending'] as $p) {
        $html .= docsRenderProposalCard($p, $viewer, $data['people'], $db);
    }
    $html .= "</div>\n";
    if ($n > 0) {
        $html .= '<p class="doc-muted doc-proposals-keys small">J / K move between cards · A Accept · E Edit &amp; Accept · R Reject</p>' . "\n";
    }
    $html .= '<details class="doc-proposals-decided" id="doc-proposals-decided"><summary>Decided in the last 7 days (' . count($data['decided']) . ')</summary>' . "\n";
    if ($data['decided'] === []) {
        $html .= '<p class="doc-empty">Nothing decided in the last 7 days.</p>' . "\n";
    } else {
        $html .= '<ul class="doc-proposals-decided__list">' . "\n";
        foreach ($data['decided'] as $p) {
            $html .= docsRenderDecidedProposal($p, $data['people']);
        }
        $html .= "</ul>\n";
    }
    return $html . "</details>\n</div>\n";
}

/**
 * proposals.php POST (JSON in, JSON out; session + CSRF): the Reject Undo toast.
 *   action=undo_reject&id=N           → the proposal is pending again; returns its card HTML
 *   action=note&id=N&review_note=…    → "Tell {agent} why"
 *
 * @return array{status:int,body:array<string,mixed>}
 */
function docsProposalsPagePost(array $user, array $in, bool $csrfOk, PDO $db): array
{
    if (!$csrfOk) {
        return ['status' => 403, 'body' => ['success' => false, 'error' => 'Your session expired. Reload the page.']];
    }
    $id = isset($in['id']) && ctype_digit((string)$in['id']) ? (int)$in['id'] : 0;
    try {
        switch ((string)($in['action'] ?? '')) {
            case 'undo_reject':
                $p = docsUndoRejectProposal($user, $id, $db);
                docsAuditLog((int)$user['id'], 'proposal.undo_reject', 'proposal', $id, ['document_id' => $p['document_id']], null, $db);
                $people = docsUserLabels([(int)$p['created_by_user_id']], $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id, 'html' => docsRenderProposalCard($p, $user, $people, $db)]];
            case 'note':
                $p = docsSetRejectionNote($user, $id, is_string($in['review_note'] ?? null) ? $in['review_note'] : '', $db);
                docsAuditLog((int)$user['id'], 'proposal.review_note', 'proposal', $id, ['document_id' => $p['document_id']], null, $db);
                return ['status' => 200, 'body' => ['success' => true, 'proposal_id' => $id]];
            default:
                return ['status' => 400, 'body' => ['success' => false, 'error' => 'Unknown action.']];
        }
    } catch (DocsNotFoundException $e) {
        return ['status' => 404, 'body' => ['success' => false, 'error' => $e->getMessage()]];
    } catch (DocsConflictException $e) {
        return ['status' => 409, 'body' => ['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]];
    } catch (DocsDomainException $e) {
        return ['status' => 400, 'body' => ['success' => false, 'error' => $e->getMessage(), 'code' => $e->errorCode]];
    }
}

/** proposals.php?partial=card&id=N: one freshly rendered card (409 in-place update); null when not pending. */
function docsProposalCardPartial(array $user, array $query, PDO $db): ?string
{
    $id = isset($query['id']) && ctype_digit((string)$query['id']) ? (int)$query['id'] : 0;
    $row = $id > 0 ? docsFetchProposalRow($id, $db) : null;
    if ($row === null || $row['status'] !== 'pending') {
        return null;
    }
    $p = docsShapeProposal($row);
    return docsRenderProposalCard($p, $user, docsUserLabels([(int)$p['created_by_user_id']], $db), $db);
}

// ------------------------------------------------------------------ Edit & Accept (doc.php?…&proposal={id})

/**
 * The pending proposal a reviewer opened with Edit & Accept, shaped for the editor, or null when it is not a
 * pending patch/replace on this document.
 *
 * @return array{id:int,agent:string,noun:string,title:?string,body_md:string,summary:string}|null
 */
function docsEditAcceptProposal(mixed $proposalId, int $docId, PDO $db): ?array
{
    if (!is_string($proposalId) || !ctype_digit($proposalId)) {
        return null;
    }
    $row = docsFetchProposalRow((int)$proposalId, $db);
    if ($row === null || $row['status'] !== 'pending' || (int)$row['document_id'] !== $docId || !in_array($row['proposal_type'], DOCS_PROPOSAL_TYPES, true)) {
        return null;
    }
    $p = docsShapeProposal($row);
    $people = docsUserLabels([(int)$p['created_by_user_id']], $db);
    return [
        'id' => (int)$p['id'],
        'agent' => docsProposalAgentName($p, $people),
        'noun' => docsProposalTypeNoun((string)$p['proposal_type']),
        'title' => $p['proposed_title'],
        'body_md' => (string)$p['proposed_body_md'],
        'summary' => docsProposalAcceptSummary($p, $people),
    ];
}

/** "Reviewing {agent}'s {type} — **Save & Accept** keeps your edits; **Discard** returns it to Proposals." */
function docsRenderReviewBanner(array $review): string
{
    return '<div class="doc-banner doc-banner--review" id="doc-review-banner" data-proposal-id="' . (int)$review['id'] . '">'
        . '<span>Reviewing ' . docsE($review['agent']) . '’s ' . docsE($review['noun']) . ' — <strong>Save &amp; Accept</strong> keeps your edits; '
        . '<button type="button" class="btn btn-link btn-sm doc-banner__inline" data-review-discard><strong>Discard</strong></button> returns it to Proposals.</span>'
        . "</div>\n";
}

// ------------------------------------------------------------------ Agents (§8)

/** Latest activity of an agent account: API key use, proposals, revisions, comments or audit entries. */
function docsAgentLastActivity(int $agentId, PDO $db): ?string
{
    $stmt = $db->prepare(
        'SELECT MAX(t) FROM (
            SELECT MAX(last_used_at) AS t FROM api_keys WHERE user_id = :u
            UNION ALL SELECT MAX(created_at) FROM proposals WHERE created_by_user_id = :u
            UNION ALL SELECT MAX(created_at) FROM document_revisions WHERE created_by = :u
            UNION ALL SELECT MAX(created_at) FROM document_comments WHERE author_user_id = :u
            UNION ALL SELECT MAX(created_at) FROM audit_logs WHERE actor_user_id = :u
        )'
    );
    $stmt->execute([':u' => $agentId]);
    $t = $stmt->fetchColumn();
    return is_string($t) && $t !== '' ? $t : null;
}

/** Has this agent ever been given Full control (stored now, or an audit entry)? Drives the first-time confirm. */
function docsAgentEverFullControl(int $agentId, PDO $db): bool
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM agent_policies WHERE agent_user_id = :u AND level = 'full_manage'");
    $stmt->execute([':u' => $agentId]);
    if ((int)$stmt->fetchColumn() > 0) {
        return true;
    }
    $stmt = $db->prepare("SELECT details_json FROM audit_logs WHERE action = 'agent_policy.set' AND entity_type = 'agent_policy'");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $json) {
        $d = json_decode((string)$json, true);
        if (is_array($d) && (int)($d['agent_user_id'] ?? 0) === $agentId && ($d['level'] ?? null) === 'full_manage') {
            return true;
        }
    }
    return false;
}

/**
 * One row per agent account: the all-folders policy (defaults when no row), folder override count, last activity.
 *
 * @return list<array{agent:array,level:string,max_proposals_per_hour:int,allow_public_share:bool,overrides:int,last_activity:?string,ever_full:bool}>
 */
function docsAgentRows(PDO $db): array
{
    $rows = [];
    foreach (docsListUsers(['account_type' => 'agent', 'include_disabled' => true], $db) as $a) {
        $policies = docsListAgentPolicies((int)$a['id'], $db);
        $global = null;
        $overrides = 0;
        foreach ($policies as $pol) {
            if ($pol['folder_id'] === null) {
                $global = $pol;
            } else {
                $overrides++;
            }
        }
        $rows[] = [
            'agent' => $a,
            'level' => $global['level'] ?? DOCS_POLICY_DEFAULT,
            'max_proposals_per_hour' => (int)($global['max_proposals_per_hour'] ?? DOCS_PROPOSAL_DEFAULT_MAX_PER_HOUR),
            'allow_public_share' => (bool)($global['allow_public_share'] ?? false),
            'overrides' => $overrides,
            'last_activity' => docsAgentLastActivity((int)$a['id'], $db),
            'ever_full' => docsAgentEverFullControl((int)$a['id'], $db),
        ];
    }
    return $rows;
}

/**
 * `article.doc-agent[data-agent-id][data-level]`: a CSRF form with the Active switch, name, last activity, the
 * 3-segment level control (a vertical radio list below 768px), the verbatim sentence, `Scope ▾` and `Save policy`.
 */
function docsRenderAgentRow(array $r, bool $canEdit): string
{
    $a = $r['agent'];
    $id = (int)$a['id'];
    $name = $a['display_name'] !== '' ? $a['display_name'] : $a['username'];
    $dis = $canEdit ? '' : ' disabled';
    $html = '<article class="doc-agent doc-card" data-agent-id="' . $id . '" data-level="' . docsE($r['level']) . '" data-ever-full="' . ($r['ever_full'] ? '1' : '0') . '">' . "\n"
        . '<form method="post" action="/admin/agents.php" class="doc-agent__form" data-agent-form>' . docsCsrfField()
        . '<input type="hidden" name="action" value="save_policy"><input type="hidden" name="agent_user_id" value="' . $id . '">'
        . '<input type="hidden" name="confirm_full" value="0" data-confirm-full>' . "\n";
    $html .= '<header class="doc-agent__head">'
        . '<div class="form-check form-switch doc-agent__active"><input class="form-check-input" type="checkbox" role="switch" name="active" value="1" id="agent-active-' . $id . '"'
        . ($a['is_active'] ? ' checked' : '') . $dis . '><label class="form-check-label" for="agent-active-' . $id . '">Active</label></div>'
        . '<h2 class="doc-agent__name">' . docsE($name) . docsAgentChip() . '</h2>'
        . '<span class="doc-agent__activity doc-muted">' . ($r['last_activity'] !== null ? 'Last active ' . docsTimeTag($r['last_activity']) : 'No activity yet') . '</span>'
        . "</header>\n";
    $html .= '<fieldset class="doc-policy"' . $dis . '><legend class="visually-hidden">What ' . docsE($name) . ' may do</legend>'
        . '<div class="btn-group doc-segmented doc-policy__levels" role="radiogroup" aria-label="Policy for ' . docsE($name) . '">';
    foreach (DOCS_POLICY_UI as $level => [$label, $sentence]) {
        $rid = 'agent-' . $id . '-' . $level;
        $html .= '<input type="radio" class="btn-check" name="level" id="' . $rid . '" value="' . $level . '"' . ($r['level'] === $level ? ' checked' : '') . ' data-sentence="' . docsE($sentence) . '">'
            . '<label class="btn btn-outline-secondary btn-sm doc-policy__opt" for="' . $rid . '"><span class="doc-policy__label">' . docsE($label) . '</span>'
            . '<span class="doc-policy__opt-sentence">' . docsE($sentence) . '</span></label>';
    }
    $html .= '</div><p class="doc-policy__sentence" data-policy-sentence aria-live="polite">' . docsE(DOCS_POLICY_UI[$r['level']][1] ?? DOCS_POLICY_UI[DOCS_POLICY_DEFAULT][1]) . "</p></fieldset>\n";
    $html .= '<details class="doc-agent__scope"><summary>Scope</summary><div class="doc-agent__scope-body">'
        . '<div class="doc-agent__field"><label class="form-label" for="agent-max-' . $id . '">Max proposals per hour</label>'
        . '<input type="number" class="form-control form-control-sm" id="agent-max-' . $id . '" name="max_proposals_per_hour" min="1" max="100000" step="1" inputmode="numeric" value="' . (int)$r['max_proposals_per_hour'] . '"' . $dis . '></div>'
        . '<div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" name="allow_public_share" value="1" id="agent-share-' . $id . '"'
        . ($r['allow_public_share'] ? ' checked' : '') . $dis . '><label class="form-check-label" for="agent-share-' . $id . '">May create share links</label></div>'
        . '<p class="doc-muted small mb-0">Applies to all folders.</p>'
        . "</div></details>\n";
    if ($r['overrides'] > 0) {
        $html .= '<p class="doc-muted small doc-agent__overrides" data-overrides="' . $r['overrides'] . '">+' . $r['overrides'] . ' folder override' . ($r['overrides'] === 1 ? '' : 's') . "</p>\n";
    }
    $html .= '<div class="doc-agent__actions">' . ($canEdit
            ? '<button type="submit" class="btn btn-primary btn-sm" data-save-policy>Save policy</button>'
            : '<span class="doc-muted small">Only admins can change policies.</span>')
        . "</div>\n</form>\n</article>\n";
    return $html;
}

/**
 * agents.php POST `save_policy` (PRG): the all-folders policy (level, max_proposals_per_hour, allow_public_share)
 * plus the Active switch. Admin only; audit-logged. Choosing Full control for the first time needs confirm_full=1
 * (the confirm modal sets it). Returns the redirect target.
 */
function docsAgentsPagePost(array $user, array $post, PDO $db): string
{
    $back = '/admin/agents.php';
    if (!docsVerifyCsrf(is_string($post['csrf_token'] ?? null) ? $post['csrf_token'] : null)) {
        docsFlash('danger', 'Your session expired. Please try again.');
        return $back;
    }
    if (($user['role'] ?? '') !== 'admin') {
        docsFlash('danger', 'Only admins can change agent policies.');
        return $back;
    }
    if (($post['action'] ?? '') !== 'save_policy') {
        docsFlash('danger', 'Unknown action.');
        return $back;
    }
    $agentId = isset($post['agent_user_id']) && ctype_digit((string)$post['agent_user_id']) ? (int)$post['agent_user_id'] : 0;
    $level = is_string($post['level'] ?? null) ? $post['level'] : '';
    $maxRaw = (string)($post['max_proposals_per_hour'] ?? '');
    try {
        $agent = docsGetUserById($agentId, $db);
        if ($agent === null || $agent['account_type'] !== 'agent') {
            throw new DocsNotFoundException('That agent does not exist.', 'user.not_found');
        }
        if (preg_match('/^\d+$/', $maxRaw) !== 1) {
            throw new DocsValidationException('Max proposals per hour must be a whole number.', 'validation.invalid_max_proposals_per_hour');
        }
        if ($level === 'full_manage' && ($post['confirm_full'] ?? '') !== '1' && !docsAgentEverFullControl($agentId, $db)) {
            throw new DocsValidationException('Confirm Full control before saving: ' . DOCS_FULL_CONTROL_CONFIRM, 'policy.full_control_unconfirmed');
        }
        $policy = docsSetAgentPolicy($agentId, null, $level, $db, ($post['allow_public_share'] ?? '') === '1', (int)$maxRaw);
        docsAuditLog((int)$user['id'], 'agent_policy.set', 'agent_policy', $policy['id'], [
            'agent_user_id' => $agentId, 'folder_id' => null, 'level' => $policy['level'],
            'allow_public_share' => $policy['allow_public_share'], 'max_proposals_per_hour' => $policy['max_proposals_per_hour'], 'via' => 'admin',
        ], null, $db);
        $status = ($post['active'] ?? '') === '1' ? 'active' : 'disabled';
        if ($status !== $agent['status']) {
            docsUpdateUser($agentId, ['status' => $status], $db);
            docsAuditLog((int)$user['id'], 'user.update', 'user', $agentId, ['fields' => ['status'], 'status' => $status, 'via' => 'admin'], null, $db);
        }
        $name = $agent['display_name'] !== '' ? $agent['display_name'] : $agent['username'];
        docsFlash('success', 'Saved ' . $name . '’s policy: ' . DOCS_POLICY_UI[$policy['level']][0] . '.');
    } catch (DocsDomainException | InvalidArgumentException $e) {
        docsFlash('danger', $e->getMessage());
    }
    return $back;
}
