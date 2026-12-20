<?php
require_once __DIR__ . '/../includes/search.php';
docsSendSecurityHeaders(true);

try {
    docsRequireMethod('GET');
    $user = docsRequireApiAuth();
    $db = docsGetDb();
    $opts = array_intersect_key($_GET, array_flip(['folder_id', 'folder', 'title', 'limit', 'offset', 'snippets_only']));
    $opts = array_filter($opts, static fn($v): bool => is_string($v));
    if (isset($opts['snippets_only'])) {
        $opts['snippets_only'] = filter_var($opts['snippets_only'], FILTER_VALIDATE_BOOLEAN);
    }
    // Agents may search under every policy level (missing policy = propose); no snippets-only policy exists.
    $q = $_GET['q'] ?? '';
    $result = docsSearchDocuments($db, is_string($q) ? $q : '', $opts);
    docsApiSuccess(['items' => $result['items'], 'results' => $result['items']], [
        'total' => $result['total'],
        'count' => count($result['items']),
        'query' => $result['query'],
        'filters' => $result['filters'],
    ]);
} catch (Throwable $e) {
    docsApiHandleException($e);
}
