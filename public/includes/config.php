<?php
// Sanctum Docs - configuration and environment helpers.

/** Read an env var; returns $default when unset or empty. */
function docsEnv(string $name, ?string $default = null): ?string
{
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

function docsEnvBool(string $name, bool $default = false): bool
{
    $v = docsEnv($name);
    if ($v === null) {
        return $default;
    }
    return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
}

function docsEnvInt(string $name, int $default): int
{
    $v = docsEnv($name);
    return ($v !== null && preg_match('/^\d+$/', $v) === 1) ? (int)$v : $default;
}

if (!defined('DOCS_APP_VERSION')) {
    define('DOCS_APP_VERSION', '0.1.0');
}
if (!defined('DOCS_ROOT')) {
    define('DOCS_ROOT', dirname(__DIR__, 2));
}
if (!defined('DOCS_DB_PATH')) {
    define('DOCS_DB_PATH', docsEnv('DOCS_DB_PATH', DOCS_ROOT . '/db/docs.db'));
}
if (!defined('DOCS_ASSET_STORAGE_DIR')) {
    define('DOCS_ASSET_STORAGE_DIR', docsEnv('DOCS_ASSET_STORAGE_DIR', DOCS_ROOT . '/public/uploads/doc-assets'));
}
if (!defined('DOCS_ASSET_MAX_BYTES')) {
    define('DOCS_ASSET_MAX_BYTES', docsEnvInt('DOCS_ASSET_MAX_BYTES', 10 * 1024 * 1024));
}
if (!defined('DOCS_COMPANION_ENABLED')) {
    define('DOCS_COMPANION_ENABLED', docsEnvBool('DOCS_COMPANION_ENABLED', false));
}
if (!defined('DOCS_COMPANION_NAME')) {
    define('DOCS_COMPANION_NAME', docsEnv('DOCS_COMPANION_NAME', 'Companion'));
}
if (!defined('DOCS_COMPANION_POLL_KEY')) {
    define('DOCS_COMPANION_POLL_KEY', docsEnv('DOCS_COMPANION_POLL_KEY', ''));
}
if (!defined('DOCS_COMPANION_DB_PATH')) {
    define('DOCS_COMPANION_DB_PATH', docsEnv('DOCS_COMPANION_DB_PATH', DOCS_ROOT . '/db/companion_bridge.db'));
}
if (!defined('DOCS_SESSION_NAME')) {
    define('DOCS_SESSION_NAME', docsEnv('DOCS_SESSION_NAME', 'sanctum_docs_session'));
}
if (!defined('DOCS_MIGRATIONS_DIR')) {
    define('DOCS_MIGRATIONS_DIR', DOCS_ROOT . '/tools/migrations');
}
