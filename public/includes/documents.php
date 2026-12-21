<?php
// Sanctum Docs - documents CRUD, optimistic locking, trash, soft edit lease, FTS sync, agent write policy.

require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/agent_policies.php';
require_once __DIR__ . '/folders.php';
require_once __DIR__ . '/revisions.php';
require_once __DIR__ . '/outbox.php';

const DOCS_LEASE_TTL_SECONDS = 300;
const DOCS_MAX_TITLE_LENGTH = 300;
const DOCS_MAX_BODY_BYTES = 2000000;

// ---------------------------------------------------------------- policy

/** Global (folder_id NULL) agent policy level; a missing policy means 'propose'. */
function docsAgentPolicyLevel(int $agentUserId, ?PDO $db = null): string
{
    return docsResolveAgentPolicyLevel($agentUserId, null, $db);
}

/**
 * Humans may write canonical content; agents only when the policy resolved for the folder
 * (folder override, else global, else propose) is full_manage. $folderId null = global policy.
 */
function docsCanWriteCanonical(array $user, ?PDO $db = null, ?int $folderId = null): bool
{
    if (($user['account_type'] ?? 'human') !== 'agent') {
        return true;
    }
    return docsResolveAgentPolicyLevel((int)$user['id'], $folderId, $db) === 'full_manage';
}

function docsRequireCanonicalWrite(array $user, ?PDO $db = null, ?int $folderId = null): void
{
    if (!docsCanWriteCanonical($user, $db, $folderId)) {
        throw new DocsForbiddenException('Your agent policy does not allow changing canonical documents.', 'policy.write_denied');
    }
}

/** Current folder of a document (trashed included), null when unknown. */
function docsDocumentFolderId(int $documentId, ?PDO $db = null): ?int
{
    $db = $db ?? docsGetDb();
    $stmt = $db->prepare('SELECT folder_id FROM documents WHERE id = :id');
    $stmt->execute([':id' => $documentId]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (int)$v;
}

/** Require write on every listed folder (null entries = global policy). */
function docsRequireCanonicalWriteIn(array $user, array $folderIds, ?PDO $db = null): void
{
    foreach (array_unique($folderIds, SORT_REGULAR) as $fid) {
        docsRequireCanonicalWrite($user, $db, $fid);
    }
}

/** Folder id from a request field (null when absent/empty). */
function docsInputFolderId(array $in, string $key): ?int
{
    return isset($in[$key]) && $in[$key] !== '' && is_numeric($in[$key]) ? (int)$in[$key] : null;
}

/** Shared API catch block: domain exceptions map to the standard envelope; DocsApiResponse passes through. */
function docsApiHandleException(Throwable $e): void
{
    if ($e instanceof DocsApiResponse) {
        throw $e;
    }
    if ($e instanceof DocsConflictException) {
        docsApiError($e->errorCode, $e->getMessage(), 409, $e->details, $e->extra);
    }
    if ($e instanceof DocsNotFoundException) {
        docsApiError($e->errorCode, $e->getMessage(), 404);
    }
    if ($e instanceof DocsForbiddenException) {
        docsApiError($e->errorCode, $e->getMessage(), 403);
    }
    if ($e instanceof DocsValidationException) {
        docsApiError($e->errorCode, $e->getMessage(), 400, $e->details);
    }
    docsApiError('server.error', 'Internal server error.', 500);
}

/** Positive integer from request input or query string; 400 when missing. */
function docsApiId(array $in, string $key = 'id'): int
{
    $v = $in[$key] ?? $_GET[$key] ?? null;
    if (!is_numeric($v) || (int)$v < 1) {
        throw new DocsValidationException("$key is required.", 'validation.missing_' . $key);
    }
    return (int)$v;
}

// ---------------------------------------------------------------- shaping

function docsUtcPlus(int $seconds): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("+$seconds seconds")->format('Y-m-d\TH:i:s\Z');
}

function docsLeaseActive(array $row): bool
{
    return $row['locked_by'] !== null && $row['lock_expires_at'] !== null && (string)$row['lock_expires_at'] > docsUtcNow();
}

/** @param array<string,mixed> $r row incl. folder_path */
function docsShapeDocument(array $r, bool $includeBody = true): array
{
    $active = docsLeaseActive($r);
    $out = [
        'id' => (int)$r['id'],
        'folder_id' => (int)$r['folder_id'],
        'folder_path' => $r['folder_path'] ?? null,
        'slug' => $r['slug'],
        'title' => $r['title'],
        'version' => (int)$r['version'],
        'lease' => [
            'active' => $active,
            'locked_by' => $active ? (int)$r['locked_by'] : null,
            'lock_expires_at' => $active ? $r['lock_expires_at'] : null,
        ],
        'created_by_user_id' => (int)$r['created_by_user_id'],
        'updated_by_user_id' => (int)$r['updated_by_user_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
        'trashed_at' => $r['trashed_at'],
        'body_length' => strlen((string)$r['body_md']),
    ];
    if ($includeBody) {
        $out['body_md'] = $r['body_md'];
    }
    return $out;
}

function docsFetchDocumentRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare('SELECT d.*, f.directory_path AS folder_path FROM documents d JOIN folders f ON f.id = d.folder_id WHERE d.id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function docsGetDocument(int $id, bool $includeTrashed = false, ?PDO $db = null): ?array
{
    $row = docsFetchDocumentRow($id, $db ?? docsGetDb());
    if ($row === null || (!$includeTrashed && $row['trashed_at'] !== null)) {
        return null;
    }
    return docsShapeDocument($row);
}

function docsRequireDocument(int $id, bool $includeTrashed = false, ?PDO $db = null): array
{
    return docsGetDocument($id, $includeTrashed, $db) ?? throw new DocsNotFoundException('Document not found.', 'document.not_found');
}

function docsGetDocumentBySlug(int $folderId, string $slug, ?PDO $db = null): ?array
{
    $db = $db ?? docsGetDb();
    $stmt = $db->prepare('SELECT id FROM documents WHERE folder_id = :f AND slug = :s AND trashed_at IS NULL');
    $stmt->execute([':f' => $folderId, ':s' => $slug]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : docsGetDocument((int)$id, false, $db);
}

// ---------------------------------------------------------------- FTS

/** Make documents_fts mirror the document: present when live, absent when trashed or deleted. */
function docsFtsSync(int $documentId, ?PDO $db = null): void
{
    $db = $db ?? docsGetDb();
    $db->prepare('DELETE FROM documents_fts WHERE document_id = :id')->execute([':id' => $documentId]);
    $row = docsFetchDocumentRow($documentId, $db);
    if ($row !== null && $row['trashed_at'] === null) {
        $db->prepare('INSERT INTO documents_fts (document_id, title, body_md, folder_path) VALUES (:id, :t, :b, :p)')
            ->execute([':id' => $documentId, ':t' => $row['title'], ':b' => $row['body_md'], ':p' => $row['folder_path']]);
    }
}

// ---------------------------------------------------------------- validation helpers

function docsCleanTitle(mixed $v): string
{
    $title = trim((string)$v);
    if ($title === '') {
        return 'Untitled';
    }
    if (mb_strlen($title) > DOCS_MAX_TITLE_LENGTH) {
        throw new DocsValidationException('title is too long (max ' . DOCS_MAX_TITLE_LENGTH . ' characters).', 'validation.invalid_title');
    }
    return $title;
}

function docsCleanBody(mixed $v): string
{
    if (!is_string($v)) {
        throw new DocsValidationException('body_md must be a string.', 'validation.invalid_body');
    }
    if (strlen($v) > DOCS_MAX_BODY_BYTES) {
        throw new DocsValidationException('body_md is too large.', 'validation.body_too_large');
    }
    return $v;
}

function docsLiveSlugTaken(int $folderId, string $slug, ?int $exceptId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM documents WHERE folder_id = :f AND slug = :s AND trashed_at IS NULL AND id != CAST(:x AS INTEGER)');
    $stmt->execute([':f' => $folderId, ':s' => $slug, ':x' => $exceptId ?? 0]);
    return $stmt->fetchColumn() !== false;
}

// ---------------------------------------------------------------- CRUD

/**
 * Create document at version 1 plus its first revision. Fields: title (empty becomes Untitled), body_md,
 * folder_id (default Unfiled), slug (default from title; a derived slug gets -2, -3... on collision, an
 * explicit one is a 409), change_summary.
 */
function docsCreateDocument(array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $title = docsCleanTitle($data['title'] ?? '');
    $body = docsCleanBody($data['body_md'] ?? '');
    if (isset($data['folder_id']) && $data['folder_id'] !== '') {
        $folder = docsRequireFolder((int)$data['folder_id'], $db);
    } else {
        $folder = docsEnsureUnfiledFolder($db);
    }
    $explicit = isset($data['slug']) && $data['slug'] !== '';
    $slug = $explicit ? docsValidateSlug((string)$data['slug']) : docsSlugify($title);
    if ($explicit) {
        if (docsLiveSlugTaken($folder['id'], $slug, null, $db)) {
            throw new DocsConflictException('A document with this slug already exists in the folder.', 'document.slug_exists');
        }
    } else {
        $base = $slug;
        for ($n = 2; docsLiveSlugTaken($folder['id'], $slug, null, $db); $n++) {
            $slug = $base . '-' . $n;
        }
    }
    $now = docsUtcNow();
    $db->beginTransaction();
    try {
        $db->prepare(
            'INSERT INTO documents (folder_id, slug, title, body_md, version, created_by_user_id, updated_by_user_id, created_at, updated_at)
             VALUES (:f, :s, :t, :b, 1, :u, :u, :n, :n)'
        )->execute([':f' => $folder['id'], ':s' => $slug, ':t' => $title, ':b' => $body, ':u' => $userId, ':n' => $now]);
        $id = (int)$db->lastInsertId();
        $doc = docsRequireDocument($id, true, $db);
        docsCreateRevision($doc + ['body_md' => $body], (string)($data['change_summary'] ?? 'Created'), $userId, $db);
        docsFtsSync($id, $db);
        docsEmitDocumentEvent($db, 'document.created', $doc, $userId);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return docsRequireDocument($id, false, $db);
}

/**
 * Save with optimistic locking. `expected_version` is required; a mismatch throws DocsConflictException carrying the
 * live snapshot (never overwrites). Optional fields: title, body_md, slug, folder_id (move), change_summary.
 * A lease held by someone else does NOT block the save.
 */
function docsUpdateDocument(int $id, array $data, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    if (!isset($data['expected_version']) || !is_numeric($data['expected_version'])) {
        throw new DocsValidationException('expected_version is required.', 'validation.missing_expected_version');
    }
    $expected = (int)$data['expected_version'];
    $db->beginTransaction();
    try {
        $cur = docsRequireDocument($id, true, $db);
        if ($cur['trashed_at'] !== null) {
            throw new DocsConflictException('Document is in the trash; restore it first.', 'document.trashed', ['document' => $cur]);
        }
        if ($cur['version'] !== $expected) {
            throw new DocsConflictException(
                'Document has been changed since you loaded it.',
                'document.version_conflict',
                ['document' => $cur, 'current_version' => $cur['version']],
                ['expected_version' => $expected, 'current_version' => $cur['version']]
            );
        }
        $title = array_key_exists('title', $data) ? docsCleanTitle($data['title']) : $cur['title'];
        $body = array_key_exists('body_md', $data) ? docsCleanBody($data['body_md']) : docsFetchDocumentRow($id, $db)['body_md'];
        $folderId = array_key_exists('folder_id', $data) && $data['folder_id'] !== '' ? docsRequireFolder((int)$data['folder_id'], $db)['id'] : $cur['folder_id'];
        $slug = array_key_exists('slug', $data) && $data['slug'] !== '' ? docsValidateSlug((string)$data['slug']) : $cur['slug'];
        if (($folderId !== $cur['folder_id'] || $slug !== $cur['slug']) && docsLiveSlugTaken($folderId, $slug, $id, $db)) {
            throw new DocsConflictException('A document with this slug already exists in the folder.', 'document.slug_exists');
        }
        $stmt = $db->prepare(
            'UPDATE documents SET folder_id = :f, slug = :s, title = :t, body_md = :b, version = version + 1,
                    updated_by_user_id = :u, updated_at = :n WHERE id = :id AND version = :v AND trashed_at IS NULL'
        );
        $stmt->execute([':f' => $folderId, ':s' => $slug, ':t' => $title, ':b' => $body, ':u' => $userId, ':n' => docsUtcNow(), ':id' => $id, ':v' => $expected]);
        $new = docsRequireDocument($id, true, $db);
        docsCreateRevision($new + ['body_md' => $body], (string)($data['change_summary'] ?? ''), $userId, $db);
        docsFtsSync($id, $db);
        docsEmitDocumentEvent($db, 'document.updated', $new, $userId);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    return docsRequireDocument($id, false, $db);
}

/**
 * @param array{folder_id?:mixed,include_trashed?:mixed,include_body?:mixed,limit?:mixed,offset?:mixed} $filters
 * @return list<array<string,mixed>>
 */
function docsListDocuments(array $filters = [], ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $where = [];
    $params = [];
    if (isset($filters['folder_id']) && $filters['folder_id'] !== '') {
        $where[] = 'd.folder_id = :f';
        $params[':f'] = (int)$filters['folder_id'];
    }
    if (isset($filters['directory_path']) && is_string($filters['directory_path']) && $filters['directory_path'] !== '') {
        $where[] = 'f.directory_path = :dp';
        $params[':dp'] = $filters['directory_path'];
    }
    if (empty($filters['include_trashed'])) {
        $where[] = 'd.trashed_at IS NULL';
    }
    $limit = isset($filters['limit']) && is_numeric($filters['limit']) ? max(1, min(500, (int)$filters['limit'])) : 100;
    $offset = isset($filters['offset']) ? max(0, (int)$filters['offset']) : 0;
    $stmt = $db->prepare(
        'SELECT d.*, f.directory_path AS folder_path FROM documents d JOIN folders f ON f.id = d.folder_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY d.updated_at DESC, d.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute($params);
    $body = !empty($filters['include_body']);
    return array_map(static fn(array $r): array => docsShapeDocument($r, $body), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Soft delete: set trashed_at, clear any lease, drop from FTS. */
function docsTrashDocument(int $id, ?PDO $db = null, ?int $actorId = null): array
{
    $db = $db ?? docsGetDb();
    docsRequireDocument($id, false, $db);
    $db->prepare('UPDATE documents SET trashed_at = :t, locked_by = NULL, lock_expires_at = NULL WHERE id = :id')
        ->execute([':t' => docsUtcNow(), ':id' => $id]);
    docsFtsSync($id, $db);
    $doc = docsRequireDocument($id, true, $db);
    docsEmitDocumentEvent($db, 'document.trashed', $doc, $actorId);
    return $doc;
}

/**
 * Clear trashed_at. If a live document already uses the slug, append -2, -3, ... Version is unchanged.
 */
function docsRestoreDocument(int $id, ?PDO $db = null, ?int $actorId = null): array
{
    $db = $db ?? docsGetDb();
    $doc = docsRequireDocument($id, true, $db);
    if ($doc['trashed_at'] === null) {
        throw new DocsConflictException('Document is not in the trash.', 'document.not_trashed');
    }
    $slug = $doc['slug'];
    if (docsLiveSlugTaken($doc['folder_id'], $slug, $id, $db)) {
        $base = $slug;
        for ($n = 2; ; $n++) {
            $suffix = '-' . $n;
            $candidate = substr($base, 0, max(1, 80 - strlen($suffix))) . $suffix;
            $candidate = docsValidateSlug($candidate);
            if (!docsLiveSlugTaken($doc['folder_id'], $candidate, $id, $db)) {
                $slug = $candidate;
                break;
            }
        }
    }
    $db->prepare('UPDATE documents SET trashed_at = NULL, slug = :s WHERE id = :id')->execute([':s' => $slug, ':id' => $id]);
    docsFtsSync($id, $db);
    $restored = docsRequireDocument($id, false, $db);
    docsEmitDocumentEvent($db, 'document.restored', $restored, $actorId);
    return $restored;
}

// ---------------------------------------------------------------- soft lease

/**
 * Take (or re-take) the lease. 409 with the holder when someone else's lease is active, unless $force
 * (Edit anyway). The lease never blocks a correct save.
 */
function docsAcquireLease(int $id, int $userId, bool $force = false, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $doc = docsRequireDocument($id, false, $db);
    if (!$force && $doc['lease']['active'] && $doc['lease']['locked_by'] !== $userId) {
        throw new DocsConflictException('Another user is editing this document.', 'lease.held', ['lease' => $doc['lease']]);
    }
    return docsSetLease($id, $userId, $db);
}

/** Extend the caller's active lease from now. 409 when the caller holds no active lease. */
function docsRenewLease(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $doc = docsRequireDocument($id, false, $db);
    if (!$doc['lease']['active'] || $doc['lease']['locked_by'] !== $userId) {
        throw new DocsConflictException('You do not hold an active lease on this document.', 'lease.not_held', ['lease' => $doc['lease']]);
    }
    return docsSetLease($id, $userId, $db);
}

/** Release. Idempotent when no active lease. Only the holder (or an admin) may release someone's active lease. */
function docsReleaseLease(int $id, int $userId, bool $isAdmin = false, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $doc = docsRequireDocument($id, false, $db);
    if ($doc['lease']['active'] && $doc['lease']['locked_by'] !== $userId && !$isAdmin) {
        throw new DocsConflictException('Another user holds the lease.', 'lease.held', ['lease' => $doc['lease']]);
    }
    $db->prepare('UPDATE documents SET locked_by = NULL, lock_expires_at = NULL WHERE id = :id')->execute([':id' => $id]);
    return docsRequireDocument($id, false, $db);
}

function docsSetLease(int $id, int $userId, PDO $db): array
{
    $db->prepare('UPDATE documents SET locked_by = :u, lock_expires_at = :e WHERE id = :id')
        ->execute([':u' => $userId, ':e' => docsUtcPlus(DOCS_LEASE_TTL_SECONDS), ':id' => $id]);
    return docsRequireDocument($id, false, $db);
}
