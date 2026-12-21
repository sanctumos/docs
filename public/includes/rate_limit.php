<?php
// Sanctum Docs - SQLite sliding-window rate limiter (table `rate_limits`, one row per accepted hit).

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/documents.php';
require_once __DIR__ . '/proposals.php';

/** 429 with Retry-After. */
class DocsRateLimitExceededException extends DocsRateLimitedException
{
    public function __construct(public int $retryAfter, public int $resetAt)
    {
        parent::__construct('Too many requests. Please try again later.', 'rate_limit.exceeded');
    }
}

function docsEnsureRateLimitTable(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT, bucket_key TEXT NOT NULL, hit_at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_rate_limits_bucket_hit ON rate_limits(bucket_key, hit_at)');
}

/**
 * Per-hour cap for a named bucket. $GLOBALS['__docs_rate_limits'][$name] or env DOCS_RATE_LIMIT_<NAME>
 * override the default (test hook).
 */
function docsRateLimitMax(string $name, int $default): int
{
    $g = $GLOBALS['__docs_rate_limits'][$name] ?? null;
    if (is_int($g) && $g >= 1) {
        return $g;
    }
    return max(1, docsEnvInt('DOCS_RATE_LIMIT_' . strtoupper($name), $default));
}

/**
 * Consume one hit from $bucketKey if fewer than $maxHits were accepted in the last $windowSeconds.
 * Denied hits are not recorded.
 *
 * @return array{allowed:bool,limit:int,remaining:int,retry_after:int,reset_at:int}
 */
function docsCheckRateLimit(PDO $db, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    if ($bucketKey === '' || $maxHits < 1 || $windowSeconds < 1) {
        throw new InvalidArgumentException('Invalid rate limit parameters.');
    }
    docsEnsureRateLimitTable($db);
    $now = $nowTs ?? time();
    $own = !$db->inTransaction();
    if ($own) {
        $db->exec('BEGIN IMMEDIATE');
    }
    try {
        $db->prepare('DELETE FROM rate_limits WHERE bucket_key = :k AND hit_at <= :cut')
            ->execute([':k' => $bucketKey, ':cut' => $now - $windowSeconds]);
        $db->prepare('DELETE FROM rate_limits WHERE hit_at <= :cut')->execute([':cut' => $now - 86400]);
        $stmt = $db->prepare('SELECT COUNT(*), MIN(hit_at) FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => $bucketKey]);
        [$count, $oldest] = array_values($stmt->fetch(PDO::FETCH_NUM));
        $count = (int)$count;
        $allowed = $count < $maxHits;
        if ($allowed) {
            $db->prepare('INSERT INTO rate_limits (bucket_key, hit_at) VALUES (:k, :t)')->execute([':k' => $bucketKey, ':t' => $now]);
            $oldest = $oldest === null ? $now : (int)$oldest;
            $count++;
        }
        if ($own) {
            $db->exec('COMMIT');
        }
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) {
            $db->exec('ROLLBACK');
        }
        throw $e;
    }
    $resetAt = (int)$oldest + $windowSeconds;
    return [
        'allowed' => $allowed,
        'limit' => $maxHits,
        'remaining' => max(0, $maxHits - $count),
        'retry_after' => $allowed ? 0 : max(1, $resetAt - $now),
        'reset_at' => $resetAt,
    ];
}

/** Like docsCheckRateLimit() but throws DocsRateLimitExceededException (429 + Retry-After) when denied. */
function docsRequireRateLimit(PDO $db, string $bucketKey, int $maxHits, int $windowSeconds, ?int $nowTs = null): array
{
    $r = docsCheckRateLimit($db, $bucketKey, $maxHits, $windowSeconds, $nowTs);
    if (!$r['allowed']) {
        throw new DocsRateLimitExceededException($r['retry_after'], $r['reset_at']);
    }
    return $r;
}

/** Hourly per-user bucket, e.g. docsRequireUserHourlyLimit($db, 'upload', $uid, 60). */
function docsRequireUserHourlyLimit(PDO $db, string $name, int $userId, int $default): void
{
    docsRequireRateLimit($db, $name . ':' . $userId, docsRateLimitMax($name, $default), 3600);
}

/** docsApiHandleException() plus 429 + Retry-After support. */
function docsApiHandleExceptionRl(Throwable $e): void
{
    if ($e instanceof DocsRateLimitExceededException) {
        docsJsonResponse([
            'success' => false,
            'error' => $e->getMessage(),
            'error_object' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'details' => ['retry_after' => $e->retryAfter, 'reset_at' => $e->resetAt]],
        ], 429, ['Retry-After' => (string)$e->retryAfter]);
    }
    docsProposalApiHandleException($e);
}
