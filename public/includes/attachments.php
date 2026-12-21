<?php
// Sanctum Docs - document attachments: images only, safe local upload, listing, authenticated download, delete.

require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/audit.php';

/** Detected MIME => stored extension. */
const DOCS_ATTACHMENT_MIME_EXT = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];

/** Storage dir; $GLOBALS['__docs_asset_dir'] overrides (tests). */
function docsAssetDir(): string
{
    return rtrim((string)($GLOBALS['__docs_asset_dir'] ?? DOCS_ASSET_STORAGE_DIR), '/');
}

function docsAssetMaxBytes(): int
{
    return (int)($GLOBALS['__docs_asset_max_bytes'] ?? DOCS_ASSET_MAX_BYTES);
}

function docsEnsureAssetDir(): string
{
    $dir = docsAssetDir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create asset directory.');
    }
    return $dir;
}

/** Display-only file name: no path parts / control chars. Never used for storage paths. */
function docsSanitizeFileName(string $name, string $fallback = 'image'): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = preg_replace('/[\x00-\x1f\x7f"<>|?*:]+/u', '', $name) ?? '';
    $name = trim($name, " .\t");
    if (mb_strlen($name) > 150) {
        $name = mb_substr($name, 0, 150);
    }
    return $name === '' ? $fallback : $name;
}

/** @return array<string,mixed> */
function docsShapeAttachment(array $r): array
{
    $id = (int)$r['id'];
    $url = '/api/get-asset.php?id=' . $id;
    $name = (string)$r['file_name'];
    return [
        'id' => $id,
        'document_id' => (int)$r['document_id'],
        'uploaded_by_user_id' => (int)$r['uploaded_by_user_id'],
        'file_name' => $name,
        'mime_type' => $r['mime_type'],
        'size_bytes' => (int)$r['size_bytes'],
        'sha256' => $r['sha256'],
        'created_at' => $r['created_at'],
        'asset_url' => $url,
        'markdown' => '![' . str_replace(['[', ']'], '', $name) . '](' . $url . ')',
    ];
}

/** MIME from file bytes; only the four image types pass and the bytes must parse as an image. */
function docsDetectImageMime(string $path): string
{
    $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!isset(DOCS_ATTACHMENT_MIME_EXT[$mime])) {
        throw new DocsValidationException('Only PNG, JPEG, GIF and WebP images are allowed.', 'attachment.invalid_type');
    }
    $info = @getimagesize($path);
    if ($info === false || ($info['mime'] ?? '') !== $mime) {
        throw new DocsValidationException('File content is not a valid image.', 'attachment.invalid_type');
    }
    return $mime;
}

/** Document row for a mutation: 404 unknown, 409 trashed, 403 without canonical write on its folder. */
function docsRequireWritableDocument(array $actor, int $documentId, PDO $db): array
{
    $row = docsFetchDocumentRow($documentId, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    if ($row['trashed_at'] !== null) {
        throw new DocsConflictException('Document is in the trash.', 'document.trashed');
    }
    docsRequireCanonicalWriteIn($actor, [(int)$row['folder_id']], $db);
    return $row;
}

/**
 * Store an uploaded image. $fileInfo mirrors a $_FILES entry: tmp_name, name, size, error.
 *
 * @return array<string,mixed>
 */
function docsUploadAttachment(PDO $db, array $actor, int $documentId, array $fileInfo): array
{
    docsRequireWritableDocument($actor, $documentId, $db);
    $err = (int)($fileInfo['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new DocsValidationException('File exceeds the maximum upload size.', 'attachment.too_large');
    }
    $tmp = (string)($fileInfo['tmp_name'] ?? '');
    if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_file($tmp)) {
        throw new DocsValidationException('No file was uploaded.', 'attachment.missing_file');
    }
    $size = filesize($tmp);
    if ($size === false || $size === 0) {
        throw new DocsValidationException('Uploaded file is empty.', 'attachment.empty');
    }
    if ($size > docsAssetMaxBytes()) {
        throw new DocsValidationException('File exceeds the maximum upload size.', 'attachment.too_large');
    }
    $mime = docsDetectImageMime($tmp);
    $ext = DOCS_ATTACHMENT_MIME_EXT[$mime];
    $display = docsSanitizeFileName((string)($fileInfo['name'] ?? ''));
    $have = strtolower(pathinfo($display, PATHINFO_EXTENSION));
    if ($have !== $ext && !($ext === 'jpg' && $have === 'jpeg')) {
        $display .= '.' . $ext; // the shown name always agrees with the verified type
    }
    $sha = hash_file('sha256', $tmp);
    $dir = docsEnsureAssetDir();
    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    if (!copy($tmp, $dir . '/' . $stored)) {
        throw new RuntimeException('Cannot store uploaded file.');
    }
    @chmod($dir . '/' . $stored, 0644);
    try {
        $db->prepare(
            'INSERT INTO document_attachments (document_id, uploaded_by_user_id, file_name, stored_name, mime_type, size_bytes, sha256, created_at)
             VALUES (:d, :u, :f, :s, :m, :z, :h, :t)'
        )->execute([':d' => $documentId, ':u' => (int)$actor['id'], ':f' => $display, ':s' => $stored, ':m' => $mime, ':z' => $size, ':h' => $sha, ':t' => docsUtcNow()]);
    } catch (Throwable $e) {
        @unlink($dir . '/' . $stored);
        throw $e;
    }
    $id = (int)$db->lastInsertId();
    docsAuditLog((int)$actor['id'], 'attachment.upload', 'document_attachment', $id, ['document_id' => $documentId, 'mime_type' => $mime, 'size_bytes' => $size], null, $db);
    return docsShapeAttachment(docsFetchAttachmentRow($id, $db) ?? []);
}

/** @return array<string,mixed>|null raw row */
function docsFetchAttachmentRow(int $id, PDO $db): ?array
{
    $stmt = $db->prepare('SELECT * FROM document_attachments WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

/** @return list<array<string,mixed>> any authenticated reader; trashed documents still list. */
function docsListAttachments(PDO $db, int $documentId): array
{
    if (docsFetchDocumentRow($documentId, $db) === null) {
        throw new DocsNotFoundException('Document not found.', 'document.not_found');
    }
    $stmt = $db->prepare('SELECT * FROM document_attachments WHERE document_id = :d ORDER BY id');
    $stmt->execute([':d' => $documentId]);
    return array_map('docsShapeAttachment', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Attachment for an authenticated download: shaped fields + absolute `path`. 404 when the row, its document
 * or the stored file is missing.
 *
 * @return array<string,mixed>
 */
function docsGetAttachmentForDownload(PDO $db, int $attachmentId): array
{
    $row = docsFetchAttachmentRow($attachmentId, $db);
    if ($row === null || docsFetchDocumentRow((int)$row['document_id'], $db) === null) {
        throw new DocsNotFoundException('Attachment not found.', 'attachment.not_found');
    }
    $path = docsAssetDir() . '/' . basename((string)$row['stored_name']);
    if (!is_file($path)) {
        throw new DocsNotFoundException('Attachment not found.', 'attachment.not_found');
    }
    return docsShapeAttachment($row) + ['path' => $path];
}

/** @return array{id:int,deleted:bool} */
function docsDeleteAttachment(PDO $db, array $actor, int $attachmentId): array
{
    $row = docsFetchAttachmentRow($attachmentId, $db);
    if ($row === null) {
        throw new DocsNotFoundException('Attachment not found.', 'attachment.not_found');
    }
    docsRequireCanonicalWriteIn($actor, [docsDocumentFolderId((int)$row['document_id'], $db)], $db);
    $db->prepare('DELETE FROM document_attachments WHERE id = :id')->execute([':id' => $attachmentId]);
    @unlink(docsAssetDir() . '/' . basename((string)$row['stored_name']));
    docsAuditLog((int)$actor['id'], 'attachment.delete', 'document_attachment', $attachmentId, ['document_id' => (int)$row['document_id']], null, $db);
    return ['id' => $attachmentId, 'deleted' => true];
}
