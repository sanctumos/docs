<?php
// Sanctum Docs - public, neutral, read-only share page. Contract: docs/VISUAL-SPEC.md §11.2.
//
//   GET /share.php?token=<token>              current version, rendered (never the admin skin)
//   GET /share.php?token=<token>&format=md    raw Markdown download (current body_md)
//   GET /share.php?token=<token>&asset=<id>   image bytes, only for attachments the current body references
//
// Unknown, malformed, expired, turned-off and trashed tokens (and unreferenced assets) all get the same 404.
// All logic lives in docsShareHandleRequest() (public/includes/sharing.php); this file only emits it.

declare(strict_types=1);

require_once __DIR__ . '/includes/sharing.php';

try {
    $db = docsGetDb();
} catch (Throwable) {
    $db = null;
}

$res = docsShareHandleRequest(
    $db,
    $_GET,
    (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    (string)($_SERVER['REMOTE_ADDR'] ?? '')
);

http_response_code($res['status']);
foreach ($res['headers'] as $name => $value) {
    header($name . ': ' . $value);
}
if ($res['file'] !== null) {
    readfile($res['file']);
} else {
    echo $res['body'];
}
