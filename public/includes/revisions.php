<?php
// Sanctum Docs - immutable document revisions, revision diffs, restore-as-new-version.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/folders.php';
require_once __DIR__ . '/diff.php';
require_once __DIR__ . '/documents.php';

/** @param array<string,mixed> $r */
function docsShapeRevision(array $r, bool $includeBody = true): array
{
    $out = [
        'id' => (int)$r['id'],
        'document_id' => (int)$r['document_id'],
        'version' => (int)$r['version'],
        'title' => $r['title'],
        'change_summary' => $r['change_summary'],
        'created_by' => (int)$r['created_by'],
        'created_at' => $r['created_at'],
        'body_length' => strlen((string)$r['body_md']),
    ];
    if ($includeBody) {
        $out['body_md'] = $r['body_md'];
    }
    return $out;
}

/**
 * Append an immutable snapshot of $doc (id, version, title, body_md). Insert-only: nothing updates a revision.
 */
function docsCreateRevision(array $doc, string $changeSummary, int $userId, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $db->prepare(
        'INSERT INTO document_revisions (document_id, version, title, body_md, change_summary, created_by, created_at)
         VALUES (:d, :v, :t, :b, :s, :u, :at)'
    )->execute([
        ':d' => $doc['id'], ':v' => $doc['version'], ':t' => $doc['title'], ':b' => $doc['body_md'],
        ':s' => mb_substr($changeSummary, 0, 500), ':u' => $userId, ':at' => docsUtcNow(),
    ]);
    $stmt = $db->prepare('SELECT * FROM document_revisions WHERE id = :id');
    $stmt->execute([':id' => $db->lastInsertId()]);
    return docsShapeRevision($stmt->fetch(PDO::FETCH_ASSOC));
}

/**
 * Newest version first.
 *
 * @return list<array<string,mixed>>
 */
function docsListRevisions(int $documentId, int $limit = 50, int $offset = 0, bool $includeBody = false, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $limit = max(1, min(200, $limit));
    $offset = max(0, $offset);
    $stmt = $db->prepare('SELECT * FROM document_revisions WHERE document_id = :d ORDER BY version DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    $stmt->execute([':d' => $documentId]);
    return array_map(static fn(array $r): array => docsShapeRevision($r, $includeBody), $stmt->fetchAll(PDO::FETCH_ASSOC));
}

function docsGetRevision(int $documentId, int $version, ?PDO $db = null): ?array
{
    $db = $db ?? docsGetDb();
    $stmt = $db->prepare('SELECT * FROM document_revisions WHERE document_id = :d AND version = :v');
    $stmt->execute([':d' => $documentId, ':v' => $version]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : docsShapeRevision($row);
}

function docsLatestRevisionVersion(int $documentId, PDO $db): int
{
    $stmt = $db->prepare('SELECT COALESCE(MAX(version), 0) FROM document_revisions WHERE document_id = :d');
    $stmt->execute([':d' => $documentId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Diff two revisions. $to defaults to the latest; $from defaults to the version before it. Version 0 = empty document.
 *
 * @throws DocsNotFoundException when a requested version does not exist
 */
function docsDiffRevisions(int $documentId, ?int $fromVersion = null, ?int $toVersion = null, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $to = $toVersion ?? docsLatestRevisionVersion($documentId, $db);
    $from = $fromVersion ?? max(0, $to - 1);
    if ($from < 0 || $to < 0) {
        throw new DocsValidationException('Versions must be >= 0.', 'validation.invalid_version');
    }
    $load = static function (int $v) use ($documentId, $db): array {
        if ($v === 0) {
            return ['title' => '', 'body_md' => ''];
        }
        return docsGetRevision($documentId, $v, $db)
            ?? throw new DocsNotFoundException("Revision $v not found.", 'revision.not_found');
    };
    $a = $load($from);
    $b = $load($to);
    $diff = docsDiffTexts($a['body_md'], $b['body_md'], "v$from", "v$to");
    return [
        'document_id' => $documentId,
        'from_version' => $from,
        'to_version' => $to,
        'from_title' => $a['title'],
        'to_title' => $b['title'],
        'title_changed' => $a['title'] !== $b['title'],
        'stats' => $diff['stats'],
        'ops' => $diff['ops'],
        'unified' => $diff['unified'],
    ];
}

/**
 * Restore an old revision as a NEW version (history is never rewritten). When $expectedVersion is given it is
 * enforced like a normal save (409 with snapshot on mismatch).
 */
function docsRestoreRevision(int $documentId, int $version, int $userId, ?int $expectedVersion = null, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $rev = docsGetRevision($documentId, $version, $db)
        ?? throw new DocsNotFoundException("Revision $version not found.", 'revision.not_found');
    $doc = docsRequireDocument($documentId, true, $db);
    return docsUpdateDocument($documentId, [
        'expected_version' => $expectedVersion ?? $doc['version'],
        'title' => $rev['title'],
        'body_md' => $rev['body_md'],
        'change_summary' => "Restored from version $version",
    ], $userId, $db);
}
