<?php
// Sanctum Docs - proposals inbox. Agents without canonical write access submit `patch` / `replace` proposals;
// a human accepts (applied as the next document version), rejects, or the author withdraws. One proposal per
// action - there is deliberately no bulk accept/reject. `comment` proposals are never created through the API.

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/outbox.php';
require_once __DIR__ . '/diff.php';

const DOCS_PROPOSAL_TYPES = ['patch', 'replace'];
const DOCS_PROPOSAL_STATUSES = ['pending', 'accepted', 'rejected', 'withdrawn'];
const DOCS_PROPOSAL_MAX_RATIONALE = 2000;
const DOCS_PROPOSAL_DEFAULT_MAX_PER_HOUR = 60;

/** 429 */
class DocsRateLimitedException extends DocsDomainException
{
    public function __construct(string $message, string $errorCode = 'proposal.rate_limited')
    {
        parent::__construct($message, $errorCode);
    }
}

/** API catch block: adds the 429 mapping on top of the shared handler. */
function docsProposalApiHandleException(Throwable $e): void
{
    if ($e instanceof DocsRateLimitedException) {
        docsApiError($e->errorCode, $e->getMessage(), 429);
    }
    docsApiHandleException($e);
}

// ---------------------------------------------------------------- unified diff apply

/**
 * Apply a unified diff to $base. Returns the resulting full text, or null when the patch is malformed or does
 * not apply cleanly (every context/removed line must match; hunks may be offset from their stated position).
 * Line endings are normalised to LF.
 */
function docsApplyUnifiedPatch(string $base, string $patch): ?string
{
    $baseLines = array_map(static fn(array $l): string => $l['text'], docsDiffSplitLines($base));
    $baseNoEol = $base !== '' && !str_ends_with($base, "\n") && !str_ends_with($base, "\r");
    $pl = explode("\n", str_replace(["\r\n", "\r"], "\n", $patch));
    if (end($pl) === '') {
        array_pop($pl);
    }
    $n = count($pl);
    $i = 0;
    $hunks = [];
    while ($i < $n && !str_starts_with($pl[$i], '@@')) {
        $i++;
    }
    while ($i < $n) {
        if (preg_match('/^@@ -(\d+)(?:,(\d+))? \+(\d+)(?:,(\d+))? @@/', $pl[$i], $m) !== 1) {
            return null;
        }
        $oldStart = (int)$m[1];
        $oldLen = $m[2] === '' || !isset($m[2]) ? 1 : (int)$m[2];
        $newLen = !isset($m[4]) || $m[4] === '' ? 1 : (int)$m[4];
        $i++;
        $ops = [];
        $o = 0;
        $w = 0;
        while ($i < $n && ($o < $oldLen || $w < $newLen)) {
            $line = $pl[$i];
            $c = $line === '' ? ' ' : $line[0];
            $text = $line === '' ? '' : substr($line, 1);
            if ($c === ' ') {
                $ops[] = ['ctx', $text, false];
                $o++;
                $w++;
            } elseif ($c === '-') {
                $ops[] = ['del', $text, false];
                $o++;
            } elseif ($c === '+') {
                $ops[] = ['add', $text, false];
                $w++;
            } else {
                return null;
            }
            $i++;
            if ($i < $n && str_starts_with($pl[$i], '\\')) {
                $ops[count($ops) - 1][2] = true;
                $i++;
            }
        }
        if ($o !== $oldLen || $w !== $newLen) {
            return null;
        }
        // Skip trailing markers / blank separators until the next hunk.
        while ($i < $n && !str_starts_with($pl[$i], '@@')) {
            if ($pl[$i] !== '' && $pl[$i][0] !== '\\' && !str_starts_with($pl[$i], '--- ') && !str_starts_with($pl[$i], '+++ ')) {
                return null;
            }
            $i++;
        }
        $hunks[] = ['start' => $oldLen === 0 ? $oldStart : $oldStart - 1, 'ops' => $ops];
    }
    if ($hunks === []) {
        return null;
    }

    $out = [];
    $noeol = [];
    $push = static function (string $text, bool $ne) use (&$out, &$noeol): void {
        if ($out !== []) {
            $noeol[count($noeol) - 1] = false;
        }
        $out[] = $text;
        $noeol[] = $ne;
    };
    $baseCount = count($baseLines);
    $pos = 0;
    foreach ($hunks as $h) {
        $old = [];
        foreach ($h['ops'] as [$t, $text]) {
            if ($t !== 'add') {
                $old[] = $text;
            }
        }
        $start = max($pos, $h['start']);
        $at = null;
        foreach (array_merge([$start], range($pos, $baseCount)) as $cand) {
            if ($cand < $pos || $cand + count($old) > $baseCount) {
                continue;
            }
            if (array_slice($baseLines, $cand, count($old)) === $old) {
                $at = $cand;
                break;
            }
        }
        if ($at === null) {
            return null;
        }
        for (; $pos < $at; $pos++) {
            $push($baseLines[$pos], $baseNoEol && $pos === $baseCount - 1);
        }
        foreach ($h['ops'] as [$t, $text, $ne]) {
            if ($t === 'del') {
                $pos++;
            } elseif ($t === 'ctx') {
                $push($text, $baseNoEol && $pos === $baseCount - 1);
                $pos++;
            } else {
                $push($text, $ne);
            }
        }
    }
    for (; $pos < $baseCount; $pos++) {
        $push($baseLines[$pos], $baseNoEol && $pos === $baseCount - 1);
    }
    if ($out === []) {
        return '';
    }
    return implode("\n", $out) . ($noeol[count($noeol) - 1] ? '' : "\n");
}

// ---------------------------------------------------------------- policy / rate limit

/** max_proposals_per_hour from the policy row that resolves for (agent, folder): folder row, else global, else 60. */
function docsProposalHourlyLimit(int $agentUserId, ?int $folderId, ?PDO $db = null): int
{
    $db = $db ?? docsGetDb();
    $row = $folderId !== null ? docsGetPolicyRow($agentUserId, $folderId, $db) : null;
    $row ??= docsGetPolicyRow($agentUserId, null, $db);
    if ($row === null) {
        return DOCS_PROPOSAL_DEFAULT_MAX_PER_HOUR;
    }
    return max(0, (int)$row['max_proposals_per_hour']);
}

function docsProposalsCreatedLastHour(int $userId, PDO $db): int
{
    $since = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 hour')->format('Y-m-d\TH:i:s\Z');
    $stmt = $db->prepare('SELECT COUNT(*) FROM proposals WHERE created_by_user_id = :u AND created_at >= :s');
    $stmt->execute([':u' => $userId, ':s' => $since]);
    return (int)$stmt->fetchColumn();
}

// ---------------------------------------------------------------- shaping / fetching

const DOCS_PROPOSAL_SELECT =
    'SELECT p.*, d.version AS live_version, d.title AS document_title, d.folder_id AS document_folder_id,
            au.username AS author_username, au.account_type AS author_account_type, ru.username AS reviewer_username
     FROM proposals p
     JOIN documents d ON d.id = p.document_id
     JOIN users au ON au.id = p.created_by_user_id
     LEFT JOIN users ru ON ru.id = p.reviewed_by_user_id';

/** @return array<string,mixed> */
function docsShapeProposal(array $r, bool $includeBody = true): array
{
    $out = [
        'id' => (int)$r['id'],
        'proposal_type' => $r['proposal_type'],
        'status' => $r['status'],
        'document_id' => (int)$r['document_id'],
        'document_title' => $r['document_title'],
        'folder_id' => (int)$r['document_folder_id'],
        'base_version' => (int)$r['base_version'],
        'live_version' => (int)$r['live_version'],
        'stale' => (int)$r['live_version'] !== (int)$r['base_version'],
        'proposed_title' => $r['proposed_title'],
        'rationale' => $r['rationale'],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'author_username' => $r['author_username'],
        'author_account_type' => $r['author_account_type'],
        'reviewed_by_user_id' => $r['reviewed_by_user_id'] === null ? null : (int)$r['reviewed_by_user_id'],
        'reviewer_username' => $r['reviewer_username'],
        'review_note' => $r['review_note'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
        'reviewed_at' => $r['reviewed_at'],
        'proposed_body_length' => strlen((string)$r['proposed_body_md']),
    ];
    if ($includeBody) {
        $out['proposed_body_md'] = $r['proposed_body_md'];
    }
    return $out;
}

function docsFetchProposalRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare(DOCS_PROPOSAL_SELECT . ' WHERE p.id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function docsGetProposal(int $id, ?PDO $db = null): array
{
    $row = docsFetchProposalRow($id, $db ?? docsGetDb());
    if ($row === null) {
        throw new DocsNotFoundException('Proposal not found.', 'proposal.not_found');
    }
    return docsShapeProposal($row);
}

/**
 * Pending-first review queue: oldest created_at first. Filters: document_id, status, include_body, limit, offset.
 * Without a status filter every status is returned, pending ones first.
 *
 * @return list<array<string,mixed>>
 */
function docsListProposals(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $where = [];
    $params = [];
    if (isset($filters['document_id']) && $filters['document_id'] !== '') {
        $where[] = 'p.document_id = :d';
        $params[':d'] = (int)$filters['document_id'];
    }
    if (isset($filters['status']) && $filters['status'] !== '') {
        if (!in_array($filters['status'], DOCS_PROPOSAL_STATUSES, true)) {
            throw new DocsValidationException('status must be one of: ' . implode(', ', DOCS_PROPOSAL_STATUSES) . '.', 'validation.invalid_status');
        }
        $where[] = 'p.status = :s';
        $params[':s'] = $filters['status'];
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 100;
    $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $stmt = $db->prepare(
        DOCS_PROPOSAL_SELECT . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . " ORDER BY (p.status = 'pending') DESC, p.created_at ASC, p.id ASC LIMIT $limit OFFSET $offset"
    );
    $stmt->execute($params);
    $body = !empty($filters['include_body']);
    return array_map(static fn(array $r): array => docsShapeProposal($r, $body), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function docsEmitProposalEvent(PDO $db, string $eventType, array $p, ?int $actorId): void
{
    docsEmitOutboxEvent($db, $eventType, 'proposal', (int)$p['id'], [
        'proposal_id' => (int)$p['id'],
        'proposal_type' => $p['proposal_type'],
        'status' => $p['status'],
        'document_id' => (int)$p['document_id'],
        'base_version' => (int)$p['base_version'],
        'title' => (string)$p['document_title'],
        'folder_id' => (int)$p['folder_id'],
        'created_by_user_id' => (int)$p['created_by_user_id'],
        'actor' => docsOutboxActor($db, $actorId),
    ], $actorId);
}

// ---------------------------------------------------------------- submit

/**
 * Submit a proposal. Fields: document_id, proposal_type (patch|replace), base_version, proposed_body_md,
 * proposed_title?, rationale?. For `patch`, proposed_body_md is a unified diff; the stored value is the resulting
 * full Markdown.
 */
function docsSubmitProposal(array $actor, array $in, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $type = $in['proposal_type'] ?? null;
    if ($type === 'comment') {
        throw new DocsValidationException('comment proposals cannot be created through the API.', 'proposal.type_not_allowed');
    }
    if (!is_string($type) || !in_array($type, DOCS_PROPOSAL_TYPES, true)) {
        throw new DocsValidationException('proposal_type must be one of: ' . implode(', ', DOCS_PROPOSAL_TYPES) . '.', 'validation.invalid_proposal_type');
    }
    if (!isset($in['document_id']) || !is_numeric($in['document_id']) || (int)$in['document_id'] < 1) {
        throw new DocsValidationException('document_id is required.', 'validation.missing_document_id');
    }
    if (!isset($in['base_version']) || !is_numeric($in['base_version'])) {
        throw new DocsValidationException('base_version is required.', 'validation.missing_base_version');
    }
    if (!isset($in['proposed_body_md']) || !is_string($in['proposed_body_md'])) {
        throw new DocsValidationException('proposed_body_md is required and must be a string.', 'validation.invalid_body');
    }
    $rationale = $in['rationale'] ?? '';
    if (!is_string($rationale) || mb_strlen($rationale) > DOCS_PROPOSAL_MAX_RATIONALE) {
        throw new DocsValidationException('rationale must be a string of at most ' . DOCS_PROPOSAL_MAX_RATIONALE . ' characters.', 'validation.invalid_rationale');
    }
    $submitted = docsCleanBody($in['proposed_body_md']);
    $title = isset($in['proposed_title']) && $in['proposed_title'] !== '' ? docsCleanTitle($in['proposed_title']) : null;

    $documentId = (int)$in['document_id'];
    $docRow = docsFetchDocumentRow($documentId, $db);
    if ($docRow === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    if ($docRow['trashed_at'] !== null) {
        throw new DocsConflictException('Document is in the trash.', 'document.trashed');
    }
    $folderId = (int)$docRow['folder_id'];
    $userId = (int)$actor['id'];

    if (($actor['account_type'] ?? 'human') === 'agent') {
        if (docsResolveAgentPolicyLevel($userId, $folderId, $db) === 'read_only') {
            throw new DocsForbiddenException('Your agent policy does not allow submitting proposals.', 'policy.proposal_denied');
        }
        if (docsProposalsCreatedLastHour($userId, $db) >= docsProposalHourlyLimit($userId, $folderId, $db)) {
            throw new DocsRateLimitedException('Proposal rate limit reached; try again later.');
        }
    }

    $base = (int)$in['base_version'];
    $live = (int)$docRow['version'];
    if ($base !== $live) {
        throw new DocsConflictException(
            'The document changed since base_version; rebase and resubmit.',
            'proposal.stale',
            ['current_version' => $live],
            ['expected_version' => $base, 'current_version' => $live]
        );
    }

    $body = $submitted;
    if ($type === 'patch') {
        $body = docsApplyUnifiedPatch((string)$docRow['body_md'], $submitted);
        if ($body === null) {
            throw new DocsConflictException('The patch does not apply cleanly to the base version.', 'proposal.patch_failed', [], ['current_version' => $live]);
        }
        $body = docsCleanBody($body);
    }

    $now = docsUtcNow();
    $db->beginTransaction();
    try {
        $db->prepare(
            'INSERT INTO proposals (proposal_type, status, document_id, base_version, proposed_title, proposed_body_md, rationale, created_by_user_id, created_at, updated_at)
             VALUES (:t, \'pending\', :d, :v, :ti, :b, :r, :u, :n, :n)'
        )->execute([':t' => $type, ':d' => $documentId, ':v' => $base, ':ti' => $title, ':b' => $body, ':r' => $rationale, ':u' => $userId, ':n' => $now]);
        $id = (int)$db->lastInsertId();
        $p = docsShapeProposal(docsFetchProposalRow($id, $db));
        docsEmitProposalEvent($db, 'proposal.submitted', $p, $userId);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $p;
}

// ---------------------------------------------------------------- decisions

function docsRequireHumanActor(array $actor): void
{
    if (($actor['account_type'] ?? '') !== 'human') {
        throw new DocsForbiddenException('This action requires a human account.', 'auth.human_required');
    }
}

function docsRequirePendingProposal(int $id, PDO $db): array
{
    $row = docsFetchProposalRow($id, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Proposal not found.', 'proposal.not_found');
    }
    if ($row['status'] !== 'pending') {
        throw new DocsConflictException('Proposal is no longer pending.', 'proposal.not_pending');
    }
    return $row;
}

/** Move a pending proposal to a final status and emit the event. */
function docsFinishProposal(int $id, string $status, string $event, int $actorId, string $note, PDO $db): array
{
    $now = docsUtcNow();
    $db->beginTransaction();
    try {
        $n = $db->prepare(
            'UPDATE proposals SET status = :s, reviewed_by_user_id = :u, review_note = :n, reviewed_at = :t, updated_at = :t
             WHERE id = :id AND status = \'pending\''
        );
        $n->execute([':s' => $status, ':u' => $actorId, ':n' => $note, ':t' => $now, ':id' => $id]);
        if ($n->rowCount() !== 1) {
            throw new DocsConflictException('Proposal is no longer pending.', 'proposal.not_pending');
        }
        $p = docsShapeProposal(docsFetchProposalRow($id, $db));
        docsEmitProposalEvent($db, $event, $p, $actorId);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return $p;
}

/**
 * Accept (human only). Applies the proposal as the next document version authored by the accepting human.
 * 409 proposal.stale when the live version moved. The edit lease never blocks this.
 *
 * Edit & Accept (VISUAL-SPEC §6.3): $edited = ['body_md' => string, 'title' => ?string, 'expected_version' => int]
 * saves the human's reviewed text instead of the proposed text. The stale guard does not apply (the human edited
 * on top of the live version); the optimistic lock on expected_version does (409 document.version_conflict).
 *
 * @param array{body_md?:mixed,title?:mixed,expected_version?:mixed}|null $edited
 * @return array{proposal:array<string,mixed>,document:array<string,mixed>}
 */
function docsAcceptProposal(array $actor, int $id, ?string $changeSummary = null, ?PDO $db = null, ?array $edited = null): array
{
    $db = $db ?? docsGetDb();
    docsRequireHumanActor($actor);
    $row = docsRequirePendingProposal($id, $db);
    $doc = docsRequireDocument((int)$row['document_id'], true, $db);
    if ($doc['trashed_at'] !== null) {
        throw new DocsConflictException('Document is in the trash.', 'document.trashed');
    }
    if ($edited === null && $doc['version'] !== (int)$row['base_version']) {
        throw new DocsConflictException(
            'The document changed since this proposal was made.',
            'proposal.stale',
            ['current_version' => $doc['version']],
            ['expected_version' => (int)$row['base_version'], 'current_version' => $doc['version']]
        );
    }
    $summary = trim((string)$changeSummary);
    if ($summary === '') {
        $summary = "Accepted {$row['author_username']}'s {$row['proposal_type']}";
    }
    if ($edited !== null) {
        if (!isset($edited['body_md']) || !is_string($edited['body_md'])) {
            throw new DocsValidationException('body_md is required and must be a string.', 'validation.invalid_body');
        }
        if (!isset($edited['expected_version']) || !is_numeric($edited['expected_version'])) {
            throw new DocsValidationException('expected_version is required.', 'validation.missing_expected_version');
        }
        $data = ['expected_version' => (int)$edited['expected_version'], 'body_md' => $edited['body_md'], 'change_summary' => $summary];
        if (isset($edited['title']) && is_string($edited['title'])) {
            $data['title'] = $edited['title'];
        }
    } else {
        $data = ['expected_version' => $doc['version'], 'body_md' => (string)$row['proposed_body_md'], 'change_summary' => $summary];
        if ($row['proposed_title'] !== null) {
            $data['title'] = $row['proposed_title'];
        }
    }
    $updated = docsUpdateDocument($doc['id'], $data, (int)$actor['id'], $db);
    $p = docsFinishProposal($id, 'accepted', 'proposal.accepted', (int)$actor['id'], '', $db);
    return ['proposal' => $p, 'document' => $updated];
}

function docsRejectProposal(array $actor, int $id, ?string $reviewNote = null, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    docsRequireHumanActor($actor);
    docsRequirePendingProposal($id, $db);
    $note = trim((string)$reviewNote);
    if (mb_strlen($note) > DOCS_PROPOSAL_MAX_RATIONALE) {
        throw new DocsValidationException('review_note is too long.', 'validation.invalid_review_note');
    }
    return docsFinishProposal($id, 'rejected', 'proposal.rejected', (int)$actor['id'], $note, $db);
}

/** Only the author of a still-pending proposal may withdraw it. */
function docsWithdrawProposal(array $actor, int $id, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $row = docsRequirePendingProposal($id, $db);
    if ((int)$row['created_by_user_id'] !== (int)$actor['id']) {
        throw new DocsForbiddenException('Only the author can withdraw a proposal.', 'proposal.not_author');
    }
    return docsFinishProposal($id, 'withdrawn', 'proposal.withdrawn', (int)$actor['id'], '', $db);
}

// ---------------------------------------------------------------- Reject's Undo toast (VISUAL-SPEC §6.3, §10)

/** Minutes after a rejection during which its reviewer may still undo it or add a note. */
const DOCS_PROPOSAL_UNDO_MINUTES = 15;

/** A rejected proposal the actor rejected within the undo window; 409 otherwise. */
function docsRequireOwnRecentRejection(array $actor, int $id, PDO $db): array
{
    docsRequireHumanActor($actor);
    $row = docsFetchProposalRow($id, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Proposal not found.', 'proposal.not_found');
    }
    if ($row['status'] !== 'rejected' || (int)$row['reviewed_by_user_id'] !== (int)$actor['id']) {
        throw new DocsConflictException('Only your own rejection can be changed.', 'proposal.not_rejected_by_you');
    }
    $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-' . DOCS_PROPOSAL_UNDO_MINUTES . ' minutes')->format('Y-m-d\TH:i:s\Z');
    if ((string)$row['reviewed_at'] < $cutoff) {
        throw new DocsConflictException('It is too late to change this rejection.', 'proposal.undo_expired');
    }
    return $row;
}

/**
 * Undo a rejection: the proposal returns to `pending` (reviewer, note and reviewed_at cleared). Only the human who
 * rejected it, within DOCS_PROPOSAL_UNDO_MINUTES. One proposal per call. No outbox event: the rejection event
 * already went out, and agents read the current status from get-proposal.
 */
function docsUndoRejectProposal(array $actor, int $id, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    docsRequireOwnRecentRejection($actor, $id, $db);
    $db->prepare(
        "UPDATE proposals SET status = 'pending', reviewed_by_user_id = NULL, review_note = '', reviewed_at = NULL, updated_at = :t
         WHERE id = :id AND status = 'rejected'"
    )->execute([':t' => docsUtcNow(), ':id' => $id]);
    return docsGetProposal($id, $db);
}

/** "Tell {agent} why": set the review_note on the actor's own recent rejection. */
function docsSetRejectionNote(array $actor, int $id, string $note, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    docsRequireOwnRecentRejection($actor, $id, $db);
    $note = trim($note);
    if (mb_strlen($note) > DOCS_PROPOSAL_MAX_RATIONALE) {
        throw new DocsValidationException('review_note is too long.', 'validation.invalid_review_note');
    }
    $db->prepare('UPDATE proposals SET review_note = :n, updated_at = :t WHERE id = :id')
        ->execute([':n' => $note, ':t' => docsUtcNow(), ':id' => $id]);
    return docsGetProposal($id, $db);
}
