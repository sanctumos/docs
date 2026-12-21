<?php
// Sanctum Docs - HTML download route for View `⋯` (VISUAL-SPEC §1, §5.9):
//   /admin/export.php?doc={id}&format=md|docx
// Session auth (unauthenticated → login), the same export helpers and hourly limit as /api/export-document.php.
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/workspace.php';

$user = docsRequirePage();
$res = docsAdminExportResponse(docsGetDb(), $user, $_GET);
docsPageStatus($res['status']);
if (!docsTestMode() && !headers_sent()) {
    header_remove('Content-Type');
    foreach ($res['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }
}
$GLOBALS['__docs_export_headers'] = $res['headers'];
echo $res['body'];
