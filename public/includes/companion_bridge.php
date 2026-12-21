<?php
// Sanctum Docs - "Ask {companion}" pull bridge (separate SQLite DB). Ported from Sanctum Notes' companion bridge.
//
// The browser (or a user's own companion token) enqueues messages; the companion agent polls
// /companion-bridge/api/v1/poll.php with the dedicated poll key, acks what it picked up and posts replies.
// This code never makes an outbound network call and never calls an LLM.
//
// Secrets: per-user hidden `companion_bridge` API keys live in api_keys (key_kind = 'companion_bridge', hidden from
// list-api-keys.php). api_keys stores only a SHA-256, so the plaintext is kept AES-256-GCM encrypted in the
// companion DB under a key derived from DOCS_COMPANION_POLL_KEY + a per-install secret; it is only ever returned
// by the poll-key-authenticated poll endpoint - never in HTML, session JSON or the user's key listing.
//
// Context (VISUAL-SPEC §2.3): exactly page, doc_id, doc_version, folder_path, mode, focused_proposal_id. Document
// content never travels; the companion fetches by doc_id under its own agent account and policy.

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/api_auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/documents.php';

const DOCS_COMPANION_MAX_BODY = 16384;        // bytes, user messages
const DOCS_COMPANION_MAX_REPLY = 65536;       // bytes, companion replies
const DOCS_COMPANION_MAX_TITLE = 200;
const DOCS_COMPANION_RATE_MAX = 30;           // user messages ...
const DOCS_COMPANION_RATE_WINDOW = 60;        // ... per this many seconds

/** Carries an HTTP status for the bridge endpoints (413 / 429 / 503). */
class DocsCompanionException extends DocsDomainException
{
    public function __construct(string $errorCode, string $message, public int $status)
    {
        parent::__construct($message, $errorCode);
    }
}

/** Endpoint catch block: bridge statuses first, then the shared Docs mapping. */
function docsCompanionApiHandleException(Throwable $e): void
{
    if ($e instanceof DocsCompanionException) {
        docsApiError($e->errorCode, $e->getMessage(), $e->status);
    }
    docsApiHandleException($e);
}

// ------------------------------------------------------------ config

function docsCompanionDbPath(): string
{
    return docsEnv('DOCS_COMPANION_DB_PATH', DOCS_COMPANION_DB_PATH) ?? DOCS_COMPANION_DB_PATH;
}

/** Dedicated poll key: env/constant DOCS_COMPANION_POLL_KEY, else app_settings.companion_poll_key. */
function docsCompanionPollKey(?PDO $db = null): ?string
{
    $env = trim((string)docsEnv('DOCS_COMPANION_POLL_KEY', DOCS_COMPANION_POLL_KEY));
    if ($env !== '') {
        return $env;
    }
    $stored = docsGetSetting('companion_poll_key', null, $db);
    return $stored !== null && trim($stored) !== '' ? trim($stored) : null;
}

// ------------------------------------------------------------ companion DB

function docsCompanionEnsureSchema(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS companion_threads (
            id TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_threads_user ON companion_threads(user_id, updated_at);
        CREATE TABLE IF NOT EXISTS companion_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            thread_id TEXT NOT NULL REFERENCES companion_threads(id) ON DELETE CASCADE,
            user_id INTEGER NOT NULL,
            direction TEXT NOT NULL CHECK (direction IN ('in','out')),
            body TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','acked','replied','delivered')),
            metadata_json TEXT DEFAULT NULL,
            in_reply_to_id INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL,
            acked_at TEXT DEFAULT NULL,
            replied_at TEXT DEFAULT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_thread ON companion_messages(thread_id, id);
        CREATE INDEX IF NOT EXISTS idx_companion_msgs_pending ON companion_messages(direction, status, id);
        CREATE TABLE IF NOT EXISTS companion_cursors (
            consumer TEXT NOT NULL,
            cursor_name TEXT NOT NULL,
            last_id INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL,
            PRIMARY KEY (consumer, cursor_name)
        );
        CREATE TABLE IF NOT EXISTS companion_tokens (
            user_id INTEGER PRIMARY KEY,
            api_key_id INTEGER NOT NULL,
            token_ciphertext TEXT NOT NULL,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS companion_rate (
            bucket TEXT PRIMARY KEY,
            window_start INTEGER NOT NULL,
            hits INTEGER NOT NULL
        );"
    );
}

/** Open (and idempotently migrate) a companion bridge DB: WAL, FKs on, busy timeout. */
function docsCompanionOpenDb(string $path): PDO
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    docsCompanionEnsureSchema($db);
    return $db;
}

function docsCompanionDb(): PDO
{
    if (isset($GLOBALS['__docs_companion_db']) && $GLOBALS['__docs_companion_db'] instanceof PDO) {
        return $GLOBALS['__docs_companion_db'];
    }
    return $GLOBALS['__docs_companion_db'] = docsCompanionOpenDb(docsCompanionDbPath());
}

function docsCompanionResetDb(): void
{
    unset($GLOBALS['__docs_companion_db']);
}

// ------------------------------------------------------------ per-user hidden bridge key

function docsCompanionTokenSecret(?PDO $docsDb = null): string
{
    $secret = docsGetSetting('companion_bridge_secret', null, $docsDb);
    if ($secret === null || $secret === '') {
        $secret = bin2hex(random_bytes(32));
        docsSetSetting('companion_bridge_secret', $secret, $docsDb);
    }
    return hash('sha256', (string)docsCompanionPollKey($docsDb) . '|' . $secret, true);
}

function docsCompanionEncrypt(string $plain, string $key): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . (string)$ct);
}

function docsCompanionDecrypt(string $blob, string $key): ?string
{
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? null : $plain;
}

/**
 * The user's hidden companion bridge key in plaintext (created or rotated on demand). Only for the
 * poll-key-authenticated poll endpoint; never put it in a page or a user-facing listing.
 */
function docsCompanionUserToken(int $userId, ?PDO $docsDb = null, ?PDO $cdb = null): string
{
    $docsDb = $docsDb ?? docsGetDb();
    $cdb = $cdb ?? docsCompanionDb();
    $secret = docsCompanionTokenSecret($docsDb);
    $stmt = $cdb->prepare('SELECT token_ciphertext FROM companion_tokens WHERE user_id = :u');
    $stmt->execute([':u' => $userId]);
    $blob = $stmt->fetchColumn();
    if (is_string($blob)) {
        $plain = docsCompanionDecrypt($blob, $secret);
        if ($plain !== null) {
            $live = $docsDb->prepare(
                "SELECT 1 FROM api_keys WHERE key_hash = :h AND user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL"
            );
            $live->execute([':h' => hash('sha256', $plain), ':u' => $userId]);
            if ($live->fetchColumn() !== false) {
                return $plain;
            }
        }
    }
    // Missing, undecryptable (poll key rotated) or revoked: rotate.
    $docsDb->prepare("UPDATE api_keys SET revoked_at = :t WHERE user_id = :u AND key_kind = 'companion_bridge' AND revoked_at IS NULL")
        ->execute([':t' => docsUtcNow(), ':u' => $userId]);
    $key = docsCreateApiKey($userId, docsCompanionName() . ' bridge', [], 'companion_bridge', $docsDb);
    $cdb->prepare(
        'INSERT INTO companion_tokens (user_id, api_key_id, token_ciphertext, created_at) VALUES (:u, :k, :c, :t)
         ON CONFLICT(user_id) DO UPDATE SET api_key_id = excluded.api_key_id, token_ciphertext = excluded.token_ciphertext, created_at = excluded.created_at'
    )->execute([':u' => $userId, ':k' => $key['id'], ':c' => docsCompanionEncrypt($key['api_key'], $secret), ':t' => docsUtcNow()]);
    return $key['api_key'];
}

// ------------------------------------------------------------ auth (fail closed)

function docsCompanionBearer(): ?string
{
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if ($h === '') {
        return null;
    }
    return preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $h, $m) === 1 ? $m[1] : '';
}

function docsCompanionRequireEnabled(): void
{
    if (!docsCompanionEnabled()) {
        docsApiError('companion.disabled', 'The companion is not enabled.', 503);
    }
}

/**
 * Human session (CSRF on writes) or that human's own `companion_bridge` Bearer token.
 * A Bearer header that is present but invalid never falls back to the session. Standard keys are refused.
 *
 * @return array<string,mixed> user + auth_method
 */
function docsCompanionRequireUser(bool $write, ?PDO $docsDb = null): array
{
    docsCompanionRequireEnabled();
    $bearer = docsCompanionBearer();
    if ($bearer !== null) {
        $user = docsResolveApiKey($bearer, $docsDb);
        if ($user === null) {
            docsApiError('auth.invalid_api_key', 'Invalid or revoked token.', 401);
        }
        if (($user['api_key_kind'] ?? '') !== 'companion_bridge' || ($user['account_type'] ?? '') !== 'human') {
            docsApiError('auth.forbidden', 'A companion bridge token for a human account is required.', 403);
        }
        $user['auth_method'] = 'companion_token';
        return $user;
    }
    $user = docsCurrentUser($docsDb);
    if ($user === null) {
        docsApiError('auth.required', 'Authentication required.', 401);
    }
    docsRequireHuman($user);
    if ($write) {
        docsRequireCsrf();
    }
    $user['auth_method'] = 'session';
    return $user;
}

/**
 * The companion agent: the dedicated poll key, or an agent account's own `companion_bridge` key.
 *
 * @return array{kind:string,consumer:string}
 */
function docsCompanionRequirePoller(?PDO $docsDb = null): array
{
    docsCompanionRequireEnabled();
    $bearer = docsCompanionBearer();
    if ($bearer === null || $bearer === '') {
        docsApiError('auth.required', 'Bearer poll key required.', 401);
    }
    $poll = docsCompanionPollKey($docsDb);
    if ($poll !== null && hash_equals($poll, $bearer)) {
        return ['kind' => 'poll_key', 'consumer' => 'poll_key'];
    }
    $agent = docsResolveApiKey($bearer, $docsDb);
    if ($agent === null) {
        docsApiError('auth.invalid_api_key', 'Invalid poll key.', 401);
    }
    if (($agent['api_key_kind'] ?? '') !== 'companion_bridge' || ($agent['account_type'] ?? '') !== 'agent') {
        docsApiError('auth.forbidden', 'Only the companion agent may poll.', 403);
    }
    return ['kind' => 'agent_key', 'consumer' => 'agent:' . (int)$agent['id']];
}

// ------------------------------------------------------------ rate limit

function docsCompanionRateLimit(string $bucket, int $max, int $windowSeconds, PDO $cdb, ?int $now = null): void
{
    $now = $now ?? time();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $cdb->prepare('SELECT window_start, hits FROM companion_rate WHERE bucket = :b');
        $stmt->execute([':b' => $bucket]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $now - (int)$row['window_start'] >= $windowSeconds) {
            $cdb->prepare('INSERT OR REPLACE INTO companion_rate (bucket, window_start, hits) VALUES (:b, :w, 1)')
                ->execute([':b' => $bucket, ':w' => $now]);
            $cdb->exec('COMMIT');
            return;
        }
        if ((int)$row['hits'] >= $max) {
            $cdb->exec('COMMIT');
            throw new DocsCompanionException('companion.rate_limited', 'Too many messages. Please slow down.', 429);
        }
        $cdb->prepare('UPDATE companion_rate SET hits = hits + 1 WHERE bucket = :b')->execute([':b' => $bucket]);
        $cdb->exec('COMMIT');
    } catch (DocsCompanionException $e) {
        throw $e;
    } catch (Throwable $e) {
        $cdb->exec('ROLLBACK');
        throw $e;
    }
}

// ------------------------------------------------------------ context handoff

/**
 * Whitelist the page context to exactly the §2.3 keys. `doc_id` is kept only when a live (non-trashed) document
 * exists; `doc_version` then comes from the DB, not the client. Returns the six keys plus the server-derived
 * `doc_title` (never document content).
 *
 * @param array<string,mixed> $ctx
 * @return array{context:array<string,mixed>,doc_title:?string}
 */
function docsCompanionNormalizeContext(array $ctx, ?PDO $docsDb = null): array
{
    $out = docsCompanionContext($ctx);
    $title = null;
    if ($out['doc_id'] !== null) {
        $doc = docsGetDocument($out['doc_id'], false, $docsDb);
        if ($doc === null) {
            // Unknown or trashed: dropped, existence is never revealed.
            $out['doc_id'] = null;
            $out['doc_version'] = null;
        } else {
            $out['doc_version'] = (int)$doc['version'];
            $title = mb_substr((string)$doc['title'], 0, DOCS_COMPANION_MAX_TITLE);
        }
    } else {
        $out['doc_version'] = null;
    }
    return ['context' => $out, 'doc_title' => $title];
}

// ------------------------------------------------------------ threads + messages

function docsCompanionThreadOwnedBy(string $threadId, int $userId, PDO $cdb): bool
{
    $stmt = $cdb->prepare('SELECT 1 FROM companion_threads WHERE id = :t AND user_id = :u');
    $stmt->execute([':t' => $threadId, ':u' => $userId]);
    return $stmt->fetchColumn() !== false;
}

/** @return array<string,mixed> */
function docsCompanionCreateThread(int $userId, string $title = '', ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    $now = docsUtcNow();
    $id = bin2hex(random_bytes(16));
    $title = mb_substr(trim($title), 0, DOCS_COMPANION_MAX_TITLE);
    $cdb->prepare('INSERT INTO companion_threads (id, user_id, title, created_at, updated_at) VALUES (:i, :u, :ti, :n, :n)')
        ->execute([':i' => $id, ':u' => $userId, ':ti' => $title, ':n' => $now]);
    return ['id' => $id, 'title' => $title, 'created_at' => $now, 'updated_at' => $now];
}

/** The user's own threads, most recently active first. @return list<array<string,mixed>> */
function docsCompanionListThreads(int $userId, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    $stmt = $cdb->prepare(
        'SELECT t.id, t.title, t.created_at, t.updated_at,
                (SELECT COUNT(*) FROM companion_messages m WHERE m.thread_id = t.id) AS message_count
         FROM companion_threads t WHERE t.user_id = :u ORDER BY t.updated_at DESC, t.rowid DESC'
    );
    $stmt->execute([':u' => $userId]);
    return array_map(static fn(array $r): array => [
        'id' => (string)$r['id'], 'title' => (string)$r['title'], 'message_count' => (int)$r['message_count'],
        'created_at' => (string)$r['created_at'], 'updated_at' => (string)$r['updated_at'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Browser-safe projection: a document chip (id + title), and for companion replies the proposal it sent
 * (`proposal_id` from the reply metadata, rendered as "± Patch sent to Proposals → Review"). Never keys.
 */
function docsCompanionFormatMessage(array $r): array
{
    $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
    $meta = is_array($meta) ? $meta : [];
    $ctx = is_array($meta['context'] ?? null) ? $meta['context'] : null;
    $pid = $meta['proposal_id'] ?? null;
    return [
        'id' => (int)$r['id'],
        'thread_id' => (string)$r['thread_id'],
        'direction' => (string)$r['direction'],
        'body' => (string)$r['body'],
        'status' => (string)$r['status'],
        'in_reply_to_id' => $r['in_reply_to_id'] !== null ? (int)$r['in_reply_to_id'] : null,
        'doc' => $ctx !== null && ($ctx['doc_id'] ?? null) !== null
            ? ['id' => (int)$ctx['doc_id'], 'title' => (string)($meta['doc_title'] ?? '')] : null,
        'proposal' => (is_int($pid) && $pid > 0) || (is_string($pid) && ctype_digit($pid) && (int)$pid > 0)
            ? ['id' => (int)$pid] : null,
        'created_at' => (string)$r['created_at'],
    ];
}

function docsCompanionValidateBody(mixed $body, int $maxBytes, string $label): string
{
    if (!is_string($body) || trim($body) === '') {
        throw new DocsValidationException($label . ' body is required.', 'companion.body_required');
    }
    $body = trim($body);
    if (strlen($body) > $maxBytes) {
        throw new DocsCompanionException('companion.message_too_long', $label . ' is too long (max ' . intdiv($maxBytes, 1024) . ' KB).', 413);
    }
    return $body;
}

/**
 * Queue a user message for the companion. Without $threadId the user's latest thread is reused (or created).
 *
 * @param array<string,mixed> $context
 * @return array{thread_id:string,message:array<string,mixed>}
 */
function docsCompanionSendMessage(array $user, mixed $body, array $context = [], ?string $threadId = null, ?PDO $docsDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    $body = docsCompanionValidateBody($body, DOCS_COMPANION_MAX_BODY, 'Message');
    $userId = (int)$user['id'];
    if ($threadId !== null && $threadId !== '') {
        if (!docsCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
            throw new DocsNotFoundException('Thread not found.', 'companion.thread_not_found');
        }
    } else {
        $threads = docsCompanionListThreads($userId, $cdb);
        $threadId = $threads !== [] ? $threads[0]['id'] : docsCompanionCreateThread($userId, '', $cdb)['id'];
    }
    docsCompanionRateLimit('send:' . $userId, DOCS_COMPANION_RATE_MAX, DOCS_COMPANION_RATE_WINDOW, $cdb);
    $norm = docsCompanionNormalizeContext($context, $docsDb);
    $meta = ['context' => $norm['context'], 'doc_title' => $norm['doc_title']];
    $now = docsUtcNow();
    $cdb->prepare(
        "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, created_at)
         VALUES (:t, :u, 'in', :b, 'pending', :m, :n)"
    )->execute([':t' => $threadId, ':u' => $userId, ':b' => $body, ':m' => json_encode($meta, JSON_UNESCAPED_UNICODE), ':n' => $now]);
    $id = (int)$cdb->lastInsertId();
    $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
    $row = $cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
    return ['thread_id' => $threadId, 'message' => docsCompanionFormatMessage($row)];
}

/**
 * Messages of one of the user's own threads, oldest first. Someone else's thread is a 404 (no existence leak).
 *
 * @return list<array<string,mixed>>
 */
function docsCompanionListMessages(int $userId, string $threadId, int $afterId = 0, int $limit = 100, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    if (!docsCompanionThreadOwnedBy($threadId, $userId, $cdb)) {
        throw new DocsNotFoundException('Thread not found.', 'companion.thread_not_found');
    }
    $stmt = $cdb->prepare('SELECT * FROM companion_messages WHERE thread_id = :t AND id > :a ORDER BY id ASC LIMIT :l');
    $stmt->bindValue(':t', $threadId);
    $stmt->bindValue(':a', max(0, $afterId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(500, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    return array_map('docsCompanionFormatMessage', $stmt->fetchAll(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ companion (agent) side

function docsCompanionSetCursor(PDO $cdb, string $consumer, string $name, int $lastId): void
{
    $cdb->prepare(
        'INSERT INTO companion_cursors (consumer, cursor_name, last_id, updated_at) VALUES (:c, :n, :l, :t)
         ON CONFLICT(consumer, cursor_name) DO UPDATE SET last_id = MAX(last_id, excluded.last_id), updated_at = excluded.updated_at'
    )->execute([':c' => $consumer, ':n' => $name, ':l' => $lastId, ':t' => docsUtcNow()]);
}

function docsCompanionGetCursor(PDO $cdb, string $consumer, string $name): int
{
    $stmt = $cdb->prepare('SELECT last_id FROM companion_cursors WHERE consumer = :c AND cursor_name = :n');
    $stmt->execute([':c' => $consumer, ':n' => $name]);
    return (int)$stmt->fetchColumn();
}

/**
 * Un-acked inbound messages with id > $sinceId, oldest first (at-least-once: they repeat until acked).
 * Each item carries the §2.3 context and the user's hidden bridge key - poller-authenticated callers only.
 *
 * @return array{messages:list<array<string,mixed>>,next_since_id:int}
 */
function docsCompanionPoll(int $sinceId = 0, int $limit = 20, string $consumer = 'poll_key', ?PDO $docsDb = null, ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    $stmt = $cdb->prepare("SELECT * FROM companion_messages WHERE direction = 'in' AND status = 'pending' AND id > :s ORDER BY id ASC LIMIT :l");
    $stmt->bindValue(':s', max(0, $sinceId), PDO::PARAM_INT);
    $stmt->bindValue(':l', max(1, min(100, $limit)), PDO::PARAM_INT);
    $stmt->execute();
    $out = [];
    $next = max(0, $sinceId);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $next = max($next, (int)$r['id']);
        $user = docsGetUserById((int)$r['user_id'], $docsDb);
        if ($user === null || !$user['is_active']) {
            continue;
        }
        $meta = $r['metadata_json'] !== null ? json_decode((string)$r['metadata_json'], true) : null;
        $meta = is_array($meta) ? $meta : [];
        $out[] = [
            'message_id' => (int)$r['id'],
            'thread_id' => (string)$r['thread_id'],
            'user_id' => (int)$r['user_id'],
            'username' => (string)$user['username'],
            'timezone' => (string)($user['timezone'] ?? 'UTC'),
            'body' => (string)$r['body'],
            'context' => is_array($meta['context'] ?? null) ? $meta['context'] : null,
            'doc_title' => $meta['doc_title'] ?? null,
            'created_at' => (string)$r['created_at'],
            'api_key' => docsCompanionUserToken((int)$r['user_id'], $docsDb, $cdb),
        ];
    }
    docsCompanionSetCursor($cdb, $consumer, 'polled', $next);
    return ['messages' => $out, 'next_since_id' => $next];
}

/**
 * Mark polled inbound messages as acked (they stop being redelivered). Returns how many changed.
 *
 * @param list<mixed> $ids
 */
function docsCompanionAck(array $ids, string $consumer = 'poll_key', ?PDO $cdb = null): int
{
    $cdb = $cdb ?? docsCompanionDb();
    $clean = array_values(array_unique(array_filter(
        array_map(static fn($v): int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : 0, $ids),
        static fn(int $v): bool => $v > 0
    )));
    if ($clean === [] || count($clean) > 500) {
        throw new DocsValidationException('ids must be 1-500 positive message ids.', 'companion.invalid_ids');
    }
    $now = docsUtcNow();
    $upd = $cdb->prepare("UPDATE companion_messages SET status = 'acked', acked_at = :n WHERE id = :i AND direction = 'in' AND status = 'pending'");
    $count = 0;
    $top = 0;
    foreach ($clean as $id) {
        $upd->execute([':n' => $now, ':i' => $id]);
        if ($upd->rowCount() > 0) {
            $count++;
            $top = max($top, $id);
        }
    }
    docsCompanionSetCursor($cdb, $consumer, 'acked', $top);
    return $count;
}

/**
 * Post the companion's reply into a thread (any thread - the poller is trusted) and mark the inbound message replied.
 * Without $inReplyToId the oldest still-open inbound message of the thread is answered. `metadata.proposal_id`
 * (a proposal the companion filed under its own agent account) surfaces as "± Patch sent to Proposals → Review".
 *
 * @param array<string,mixed> $metadata
 * @return array<string,mixed> browser-safe message
 */
function docsCompanionReply(string $threadId, mixed $body, ?int $inReplyToId = null, array $metadata = [], ?PDO $cdb = null): array
{
    $cdb = $cdb ?? docsCompanionDb();
    $body = docsCompanionValidateBody($body, DOCS_COMPANION_MAX_REPLY, 'Reply');
    $stmt = $cdb->prepare('SELECT user_id FROM companion_threads WHERE id = :t');
    $stmt->execute([':t' => $threadId]);
    $userId = $stmt->fetchColumn();
    if ($userId === false) {
        throw new DocsNotFoundException('Thread not found.', 'companion.thread_not_found');
    }
    if ($inReplyToId === null) {
        $q = $cdb->prepare("SELECT id FROM companion_messages WHERE thread_id = :t AND direction = 'in' AND status IN ('pending','acked') ORDER BY id ASC LIMIT 1");
        $q->execute([':t' => $threadId]);
        $found = $q->fetchColumn();
        $inReplyToId = $found === false ? null : (int)$found;
    } else {
        $q = $cdb->prepare("SELECT 1 FROM companion_messages WHERE id = :i AND thread_id = :t AND direction = 'in'");
        $q->execute([':i' => $inReplyToId, ':t' => $threadId]);
        if ($q->fetchColumn() === false) {
            throw new DocsNotFoundException('Inbound message not found in this thread.', 'companion.message_not_found');
        }
    }
    $now = docsUtcNow();
    $cdb->exec('BEGIN IMMEDIATE');
    try {
        $cdb->prepare(
            "INSERT INTO companion_messages (thread_id, user_id, direction, body, status, metadata_json, in_reply_to_id, created_at)
             VALUES (:t, :u, 'out', :b, 'delivered', :m, :r, :n)"
        )->execute([
            ':t' => $threadId, ':u' => (int)$userId, ':b' => $body,
            ':m' => $metadata === [] ? null : json_encode($metadata, JSON_UNESCAPED_UNICODE), ':r' => $inReplyToId, ':n' => $now,
        ]);
        $id = (int)$cdb->lastInsertId();
        if ($inReplyToId !== null) {
            $cdb->prepare("UPDATE companion_messages SET status = 'replied', replied_at = :n, acked_at = COALESCE(acked_at, :n) WHERE id = :i")
                ->execute([':n' => $now, ':i' => $inReplyToId]);
        }
        $cdb->prepare('UPDATE companion_threads SET updated_at = :n WHERE id = :t')->execute([':n' => $now, ':t' => $threadId]);
        $cdb->exec('COMMIT');
    } catch (Throwable $e) {
        $cdb->exec('ROLLBACK');
        throw $e;
    }
    return docsCompanionFormatMessage($cdb->query('SELECT * FROM companion_messages WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC));
}

// ------------------------------------------------------------ endpoint handlers (thin files call these)

function docsCompanionApiHealth(): void
{
    docsRequireMethod('GET');
    $ok = true;
    try {
        docsCompanionDb()->query('SELECT 1 FROM companion_threads LIMIT 1');
    } catch (Throwable) {
        $ok = false;
    }
    docsJsonResponse([
        'success' => $ok, 'status' => $ok ? 'ok' : 'error', 'app' => 'sanctum-docs-companion-bridge',
        'enabled' => docsCompanionEnabled(), 'db_ok' => $ok, 'time_utc' => docsUtcNow(),
    ], $ok ? 200 : 503);
}

function docsCompanionApiThreads(): void
{
    docsRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = docsCompanionRequireUser($write);
    if ($write) {
        $in = docsRequestInput();
        docsApiSuccess(['thread' => docsCompanionCreateThread((int)$user['id'], (string)($in['title'] ?? ''))], [], 201);
    }
    docsApiSuccess(['threads' => docsCompanionListThreads((int)$user['id'])]);
}

function docsCompanionApiMessages(): void
{
    docsRequireMethod('GET', 'POST');
    $write = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
    $user = docsCompanionRequireUser($write);
    if ($write) {
        $in = docsRequestInput();
        $ctx = $in['context'] ?? [];
        $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : null;
        docsApiSuccess(docsCompanionSendMessage($user, $in['body'] ?? $in['message'] ?? null, is_array($ctx) ? $ctx : [], $thread), [], 201);
    }
    $thread = (string)($_GET['thread_id'] ?? '');
    if ($thread === '') {
        docsApiError('companion.thread_required', 'thread_id is required.', 400);
    }
    $messages = docsCompanionListMessages((int)$user['id'], $thread, (int)($_GET['after_id'] ?? 0), (int)($_GET['limit'] ?? 100));
    docsApiSuccess(['thread_id' => $thread, 'messages' => $messages]);
}

function docsCompanionApiPoll(): void
{
    docsRequireMethod('GET');
    $poller = docsCompanionRequirePoller();
    $limit = (int)($_GET['limit'] ?? 20);
    docsApiSuccess(docsCompanionPoll((int)($_GET['since_id'] ?? 0), $limit > 0 ? $limit : 20, $poller['consumer']));
}

function docsCompanionApiAck(): void
{
    docsRequireMethod('POST');
    $poller = docsCompanionRequirePoller();
    $in = docsRequestInput();
    $ids = $in['ids'] ?? $in['message_ids'] ?? null;
    docsApiSuccess(['acked' => docsCompanionAck(is_array($ids) ? $ids : [], $poller['consumer'])]);
}

function docsCompanionApiReply(): void
{
    docsRequireMethod('POST');
    docsCompanionRequirePoller();
    $in = docsRequestInput();
    $thread = isset($in['thread_id']) && is_string($in['thread_id']) ? $in['thread_id'] : '';
    $replyTo = $in['in_reply_to_id'] ?? null;
    $meta = $in['metadata'] ?? [];
    docsApiSuccess(['message' => docsCompanionReply(
        $thread,
        $in['body'] ?? null,
        is_int($replyTo) || (is_string($replyTo) && ctype_digit($replyTo)) ? (int)$replyTo : null,
        is_array($meta) ? $meta : []
    )], [], 201);
}
