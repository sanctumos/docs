<?php
// Sanctum Docs - rebuild documents_fts from live documents (CLI only, idempotent).
// Usage: php tools/reindex-fts.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/search.php';

try {
    $r = docsReindexAllFts(docsGetDb());
} catch (Throwable $e) {
    fwrite(STDERR, 'Reindex failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Reindexed {$r['documents']} documents: {$r['fts_rows']} FTS rows.\n";
