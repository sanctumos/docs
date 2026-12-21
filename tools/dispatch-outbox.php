<?php
// Sanctum Docs - deliver pending outbox events to webhooks (CLI only, cron-safe via flock).
// Usage: php tools/dispatch-outbox.php [--limit=50]

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once __DIR__ . '/../public/includes/outbox.php';

$limit = 50;
foreach (array_slice($argv ?? [], 1) as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, (int)$m[1]);
    }
}

// A second overlapping run exits quietly instead of double-sending.
$lock = fopen(sys_get_temp_dir() . '/sanctum-docs-dispatch-' . md5(DOCS_DB_PATH) . '.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Another dispatcher is running.\n";
    exit(0);
}

try {
    $r = docsDispatchOutbox(docsGetDb(), null, $limit);
} catch (Throwable $e) {
    fwrite(STDERR, 'Dispatch failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Processed {$r['processed']} events: {$r['delivered']} delivered, {$r['retried']} retrying, {$r['failed']} failed, {$r['skipped']} skipped.\n";
