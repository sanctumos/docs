<?php
// Sanctum Docs - flat document-level comments. Stored only in document_comments (never in body_md or FTS5).

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/markdown_render.php';

const DOCS_MAX_COMMENT_LENGTH = 20000;

/**
 * Humans may comment; agents need propose or full_manage.
 * Folder override beats the global policy; missing policy = propose.
 */
function docsCanComment(array $user, ?PDO $db = null, ?int $folderId = null): bool
{
    if (($user['account_type'] ?? 'human') !== 'agent') {
        return true;
    }
    return docsResolveAgentPolicyLevel((int)$user['id'], $folderId, $db) !== 'read_only';
}

function docsRequireCommentWrite(array $user, ?PDO $db = null, ?int $folderId = null): void
{
    if (!docsCanComment($user, $db, $folderId)) {
        throw new DocsForbiddenException('Your agent policy does not allow commenting.', 'policy.comment_denied');
    }
}

function docsCleanCommentBody(mixed $v): string
{
    if (!is_string($v) || trim($v) === '') {
        throw new DocsValidationException('body_md is required.', 'validation.missing_body');
    }
    if (mb_strlen($v) > DOCS_MAX_COMMENT_LENGTH) {
        throw new DocsValidationException('Comment is too long.', 'validation.body_too_large');
    }
    return $v;
}

/** @param array<string,mixed> $r */
function docsShapeComment(array $r, bool $withHtml = false): array
{
    $out = [
        'id' => (int)$r['id'],
        'document_id' => (int)$r['document_id'],
        'author_user_id' => (int)$r['author_user_id'],
        'author_username' => $r['author_username'] ?? null,
        'author_account_type' => $r['author_account_type'] ?? null,
        'body_md' => $r['body_md'],
        'resolved_at' => $r['resolved_at'],
        'created_at' => $r['created_at'],
    ];
    if ($withHtml) {
        $out['html'] = docsRenderMarkdown((string)$r['body_md'], ['mode' => 'admin', 'id_prefix' => 'c-']);
    }
    return $out;
}

function docsFetchCommentRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare(
        'SELECT c.*, u.username AS author_username, u.account_type AS author_account_type
         FROM document_comments c JOIN users u ON u.id = c.author_user_id WHERE c.id = :id'
    );
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function docsRequireCommentRow(int $id, PDO $db): array
{
    $row = docsFetchCommentRow($id, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Comment not found.', 'comment.not_found');
    }
    return $row;
}

function docsCreateComment(int $documentId, mixed $body, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $doc = docsGetDocument($documentId, true, $db);
    if ($doc === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    if ($doc['trashed_at'] !== null) {
        throw new DocsConflictException('Document is in the trash.', 'document.trashed');
    }
    $body = docsCleanCommentBody($body);
    $now = docsUtcNow();
    $db->prepare(
        'INSERT INTO document_comments (document_id, author_user_id, body_md, created_at, updated_at)
         VALUES (:d, :u, :b, :t, :t)'
    )->execute([':d' => $documentId, ':u' => $userId, ':b' => $body, ':t' => $now]);
    return docsShapeComment(docsRequireCommentRow((int)$db->lastInsertId(), $db));
}

/** Open comments newest first; resolved included on request. */
function docsListComments(int $documentId, bool $includeResolved = false, bool $includeTrashed = false, bool $withHtml = false, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    if (docsGetDocument($documentId, $includeTrashed, $db) === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    $sql = 'SELECT c.*, u.username AS author_username, u.account_type AS author_account_type
            FROM document_comments c JOIN users u ON u.id = c.author_user_id
            WHERE c.document_id = :d' . ($includeResolved ? '' : ' AND c.resolved_at IS NULL') . '
            ORDER BY c.created_at DESC, c.id DESC';
    $stmt = $db->prepare($sql);
    $stmt->execute([':d' => $documentId]);
    return array_map(static fn(array $r): array => docsShapeComment($r, $withHtml), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function docsSetCommentResolved(int $id, bool $resolved, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $row = docsRequireCommentRow($id, $db);
    if (($row['resolved_at'] !== null) !== $resolved) {
        $now = docsUtcNow();
        $db->prepare('UPDATE document_comments SET resolved_at = :r, updated_at = :t WHERE id = :id')
            ->execute([':r' => $resolved ? $now : null, ':t' => $now, ':id' => $id]);
    }
    return docsShapeComment(docsRequireCommentRow($id, $db));
}

/** Author only; admins get no exception. */
function docsDeleteComment(int $id, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $row = docsRequireCommentRow($id, $db);
    if ((int)$row['author_user_id'] !== $userId) {
        throw new DocsForbiddenException('Only the author may delete a comment.', 'comment.author_only');
    }
    $db->prepare('DELETE FROM document_comments WHERE id = :id')->execute([':id' => $id]);
    return docsShapeComment($row);
}
