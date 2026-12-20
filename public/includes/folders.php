<?php
// Sanctum Docs - nested folders (explicit rows) and shared domain exceptions.

require_once __DIR__ . '/database.php';

class DocsDomainException extends RuntimeException
{
    public function __construct(string $message, public string $errorCode = 'request.invalid', public array $details = [])
    {
        parent::__construct($message);
    }
}

class DocsValidationException extends DocsDomainException
{
    public function __construct(string $message, string $errorCode = 'validation.invalid', array $details = [])
    {
        parent::__construct($message, $errorCode, $details);
    }
}

class DocsNotFoundException extends DocsDomainException
{
    public function __construct(string $message, string $errorCode = 'not_found')
    {
        parent::__construct($message, $errorCode);
    }
}

class DocsForbiddenException extends DocsDomainException
{
    public function __construct(string $message, string $errorCode = 'auth.forbidden')
    {
        parent::__construct($message, $errorCode);
    }
}

/** 409. $extra is merged into the JSON envelope (e.g. the live document snapshot). */
class DocsConflictException extends DocsDomainException
{
    public function __construct(string $message, string $errorCode = 'conflict', public array $extra = [], array $details = [])
    {
        parent::__construct($message, $errorCode, $details);
    }
}

const DOCS_MAX_NAME_LENGTH = 200;

/** Lowercase kebab slug from free text; 'untitled' when nothing usable remains. */
function docsSlugify(string $text): string
{
    $s = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-'));
    $s = trim(substr($s, 0, 80), '-');
    return $s === '' ? 'untitled' : $s;
}

function docsValidateSlug(string $slug): string
{
    $slug = strtolower(trim($slug));
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) || strlen($slug) > 80) {
        throw new DocsValidationException('Slug must be lowercase letters, digits and single hyphens (max 80).', 'validation.invalid_slug');
    }
    return $slug;
}

/** @param array<string,mixed> $r */
function docsShapeFolder(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id'],
        'slug' => $r['slug'],
        'name' => $r['name'],
        'directory_path' => $r['directory_path'],
        'sort_order' => (int)$r['sort_order'],
        'is_unfiled' => $r['parent_id'] === null && $r['slug'] === 'unfiled',
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'],
    ];
}

function docsGetFolder(int $id, ?PDO $db = null): ?array
{
    $db = $db ?? docsGetDb();
    $stmt = $db->prepare('SELECT * FROM folders WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : docsShapeFolder($row);
}

function docsRequireFolder(int $id, ?PDO $db = null): array
{
    return docsGetFolder($id, $db) ?? throw new DocsNotFoundException('Folder not found.', 'folder.not_found');
}

function docsGetUnfiledFolder(?PDO $db = null): ?array
{
    $db = $db ?? docsGetDb();
    $row = $db->query("SELECT * FROM folders WHERE parent_id IS NULL AND slug = 'unfiled' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : docsShapeFolder($row);
}

/** Idempotently ensure the top-level Unfiled folder (slug=unfiled, path=/unfiled). */
function docsEnsureUnfiledFolder(?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $unfiled = docsGetUnfiledFolder($db);
    if ($unfiled !== null) {
        return $unfiled;
    }
    $now = docsUtcNow();
    $db->prepare("INSERT INTO folders (parent_id, slug, name, directory_path, sort_order, created_at, updated_at)
                  VALUES (NULL, 'unfiled', 'Unfiled', '/unfiled', 0, :t, :t)")->execute([':t' => $now]);
    return docsRequireFolder((int)$db->lastInsertId(), $db);
}

function docsFolderChildPath(array $parent, string $slug): string
{
    return rtrim($parent['directory_path'], '/') . '/' . $slug;
}

function docsCleanName(mixed $v): string
{
    $name = trim((string)$v);
    if ($name === '' || mb_strlen($name) > DOCS_MAX_NAME_LENGTH) {
        throw new DocsValidationException('name is required (max ' . DOCS_MAX_NAME_LENGTH . ' characters).', 'validation.invalid_name');
    }
    return $name;
}

function docsFolderSiblingExists(?int $parentId, string $slug, ?int $exceptId, PDO $db): bool
{
    $stmt = $db->prepare('SELECT 1 FROM folders WHERE COALESCE(parent_id, 0) = CAST(:p AS INTEGER) AND slug = :s AND id != CAST(:x AS INTEGER)');
    $stmt->execute([':p' => $parentId ?? 0, ':s' => $slug, ':x' => $exceptId ?? 0]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Create a folder. Fields: name (required), slug (default from name), parent_id (omit or null for a top-level
 * folder; the Docs home is that top-level list, not a synthetic root row), sort_order.
 */
function docsCreateFolder(array $data, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $name = docsCleanName($data['name'] ?? '');
    $slug = docsValidateSlug((string)(($data['slug'] ?? '') !== '' ? $data['slug'] : docsSlugify($name)));
    $parent = null;
    if (isset($data['parent_id']) && $data['parent_id'] !== '' && $data['parent_id'] !== null) {
        $parent = docsRequireFolder((int)$data['parent_id'], $db);
    }
    $parentId = $parent['id'] ?? null;
    if (docsFolderSiblingExists($parentId, $slug, null, $db)) {
        throw new DocsConflictException('A folder with this slug already exists here.', 'folder.exists');
    }
    $path = $parent === null ? '/' . $slug : docsFolderChildPath($parent, $slug);
    $now = docsUtcNow();
    $db->prepare(
        'INSERT INTO folders (parent_id, slug, name, directory_path, sort_order, created_at, updated_at)
         VALUES (:p, :s, :n, :d, :o, :t, :t)'
    )->execute([':p' => $parentId, ':s' => $slug, ':n' => $name, ':d' => $path, ':o' => (int)($data['sort_order'] ?? 0), ':t' => $now]);
    return docsRequireFolder((int)$db->lastInsertId(), $db);
}

/** All folder ids in the subtree rooted at $id (including $id). @return list<int> */
function docsFolderSubtreeIds(int $id, PDO $db): array
{
    $ids = [$id];
    $queue = [$id];
    $stmt = $db->prepare('SELECT id FROM folders WHERE parent_id = :p');
    while ($queue) {
        $stmt->execute([':p' => array_shift($queue)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cid) {
            $ids[] = (int)$cid;
            $queue[] = (int)$cid;
        }
    }
    return $ids;
}

/** Update name / slug / parent_id / sort_order. Moves and renames rewrite descendant paths and search paths. */
function docsUpdateFolder(int $id, array $fields, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $folder = docsRequireFolder($id, $db);
    $isUnfiled = $folder['is_unfiled'];
    $name = array_key_exists('name', $fields) ? docsCleanName($fields['name']) : $folder['name'];
    $slug = array_key_exists('slug', $fields) ? docsValidateSlug((string)$fields['slug']) : $folder['slug'];
    $parentId = $folder['parent_id'];
    if (array_key_exists('parent_id', $fields)) {
        $parentId = ($fields['parent_id'] === null || $fields['parent_id'] === '') ? null : (int)$fields['parent_id'];
    }
    $sort = array_key_exists('sort_order', $fields) ? (int)$fields['sort_order'] : $folder['sort_order'];
    if ($isUnfiled && ($slug !== $folder['slug'] || $parentId !== $folder['parent_id'])) {
        throw new DocsValidationException('The Unfiled folder cannot be reslugged or moved.', 'folder.unfiled_immutable');
    }
    $oldPath = $folder['directory_path'];
    $newPath = $oldPath;
    if (!$isUnfiled && ($slug !== $folder['slug'] || $parentId !== $folder['parent_id'])) {
        $parent = $parentId === null ? null : docsRequireFolder($parentId, $db);
        if ($parent !== null && in_array($parent['id'], docsFolderSubtreeIds($id, $db), true)) {
            throw new DocsValidationException('A folder cannot be moved into itself or its descendants.', 'folder.cycle');
        }
        if (docsFolderSiblingExists($parentId, $slug, $id, $db)) {
            throw new DocsConflictException('A folder with this slug already exists here.', 'folder.exists');
        }
        $newPath = $parent === null ? '/' . $slug : docsFolderChildPath($parent, $slug);
    }
    $now = docsUtcNow();
    $db->beginTransaction();
    try {
        if ($newPath !== $oldPath) {
            $ids = docsFolderSubtreeIds($id, $db);
            $upd = $db->prepare('UPDATE folders SET directory_path = :d, updated_at = :t WHERE id = :id');
            $sel = $db->prepare('SELECT directory_path FROM folders WHERE id = :id');
            foreach ($ids as $fid) {
                $sel->execute([':id' => $fid]);
                $p = (string)$sel->fetchColumn();
                $upd->execute([':d' => $newPath . substr($p, strlen($oldPath)), ':t' => $now, ':id' => $fid]);
            }
        }
        $db->prepare('UPDATE folders SET name = :n, slug = :s, parent_id = :p, sort_order = :o, updated_at = :t WHERE id = :id')
            ->execute([':n' => $name, ':s' => $slug, ':p' => $parentId, ':o' => $sort, ':t' => $now, ':id' => $id]);
        if ($newPath !== $oldPath) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $docs = $db->prepare("SELECT d.id, f.directory_path FROM documents d JOIN folders f ON f.id = d.folder_id
                                  WHERE d.trashed_at IS NULL AND d.folder_id IN ($marks)");
            $docs->execute($ids);
            $ftsUpd = $db->prepare('UPDATE documents_fts SET folder_path = :p WHERE document_id = :d');
            foreach ($docs->fetchAll(PDO::FETCH_ASSOC) as $d) {
                $ftsUpd->execute([':p' => $d['directory_path'], ':d' => $d['id']]);
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return docsRequireFolder($id, $db);
}

/**
 * All folders ordered by path, with child_count and live document_count.
 *
 * @return list<array<string,mixed>>
 */
function docsListFolders(?int $parentId = null, bool $all = true, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $sql = 'SELECT f.*,
              (SELECT COUNT(*) FROM folders c WHERE c.parent_id = f.id) AS child_count,
              (SELECT COUNT(*) FROM documents d WHERE d.folder_id = f.id AND d.trashed_at IS NULL) AS document_count
            FROM folders f';
    $params = [];
    if (!$all) {
        $sql .= ' WHERE COALESCE(f.parent_id, 0) = CAST(:p AS INTEGER)';
        $params[':p'] = (int)($parentId ?? 0);
    }
    $stmt = $db->prepare($sql . ' ORDER BY f.sort_order, f.directory_path');
    $stmt->execute($params);
    return array_map(static fn(array $r): array => docsShapeFolder($r) + [
        'child_count' => (int)$r['child_count'],
        'document_count' => (int)$r['document_count'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** Delete only when no child folders and no documents exist (trashed included). Unfiled cannot be deleted. */
function docsDeleteFolder(int $id, ?PDO $db = null): array
{
    $db = $db ?? docsGetDb();
    $folder = docsRequireFolder($id, $db);
    if ($folder['is_unfiled']) {
        throw new DocsValidationException('The Unfiled folder cannot be deleted.', 'folder.unfiled_immutable');
    }
    $c = $db->prepare('SELECT COUNT(*) FROM folders WHERE parent_id = :id');
    $c->execute([':id' => $id]);
    $d = $db->prepare('SELECT COUNT(*) FROM documents WHERE folder_id = :id');
    $d->execute([':id' => $id]);
    if ((int)$c->fetchColumn() > 0 || (int)$d->fetchColumn() > 0) {
        throw new DocsConflictException('Folder is not empty (child folders or documents, including trash).', 'folder.not_empty');
    }
    $db->prepare('DELETE FROM folders WHERE id = :id')->execute([':id' => $id]);
    return $folder;
}
