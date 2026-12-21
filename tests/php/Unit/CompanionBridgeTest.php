<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use DocsApiResponse;
use DocsCompanionException;
use PDO;
use SanctumDocs\Tests\TestCase;

/** P5-4: companion bridge DB, threads, §2.3 context handoff, poll/ack/reply, hidden keys and fail-closed auth. */
final class CompanionBridgeTest extends TestCase
{
    private PDO $db;
    private PDO $cdb;
    private array $alice;
    private array $bob;
    private array $bot;
    private array $doc;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        $GLOBALS['__docs_companion_enabled'] = true;
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET = $_POST = $_SESSION = [];
        putenv('DOCS_COMPANION_DB_PATH=' . $this->tmpDir . '/companion_bridge.db');
        putenv('DOCS_COMPANION_POLL_KEY=poll-secret-123');
        require_once __DIR__ . '/../../../public/includes/companion_bridge.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->cdb = docsCompanionDb();
        $this->alice = docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db);
        $this->bob = docsCreateUser(['username' => 'bob', 'email' => 'b@example.com', 'password' => 'password-123'], $this->db);
        $this->bot = docsCreateUser(['username' => 'bot', 'email' => 'bot@example.com', 'account_type' => 'agent'], $this->db);
        $this->doc = docsCreateDocument(['title' => 'Runbook', 'body_md' => 'SECRET BODY TEXT'], $this->alice['id'], $this->db);
    }

    protected function tearDown(): void
    {
        docsCompanionResetDb();
        putenv('DOCS_COMPANION_DB_PATH');
        putenv('DOCS_COMPANION_POLL_KEY');
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_companion_enabled'], $GLOBALS['__docs_raw_body'], $GLOBALS['__docs_db']);
        $_SERVER = $_GET = $_SESSION = [];
        foreach (glob($this->tmpDir . '/companion_bridge.db*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function capture(callable $fn): DocsApiResponse
    {
        try {
            try {
                $fn();
            } catch (DocsApiResponse $r) {
                return $r;
            } catch (\Throwable $e) {
                docsCompanionApiHandleException($e);
            }
        } catch (DocsApiResponse $r) {
            return $r;
        }
        $this->fail('expected an API response');
    }

    private function asSession(array $user, string $method = 'GET', bool $csrf = true): void
    {
        $_SESSION = ['docs_user_id' => $user['id']];
        $_SERVER = ['REQUEST_METHOD' => $method];
        if ($csrf) {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = docsCsrfToken();
        }
    }

    private function asBearer(string $token, string $method = 'GET'): void
    {
        $_SESSION = [];
        $_SERVER = ['REQUEST_METHOD' => $method, 'HTTP_AUTHORIZATION' => 'Bearer ' . $token];
    }

    private function json(array $body): void
    {
        $GLOBALS['__docs_raw_body'] = json_encode($body);
    }

    // ------------------------------------------------------------ DB + config

    public function testDbBootstrapIsWalAndIdempotent(): void
    {
        $path = $this->tmpDir . '/boot.db';
        $db = docsCompanionOpenDb($path);
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $db->prepare("INSERT INTO companion_threads (id, user_id, created_at, updated_at) VALUES ('t', 1, 'n', 'n')")->execute();
        $again = docsCompanionOpenDb($path);
        $this->assertSame(1, (int)$again->query('SELECT COUNT(*) FROM companion_threads')->fetchColumn());
        $tables = $again->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['companion_threads', 'companion_messages', 'companion_cursors', 'companion_tokens', 'companion_rate'] as $t) {
            $this->assertContains($t, $tables);
        }
        $nested = docsCompanionOpenDb($this->tmpDir . '/sub/dir/n.db');
        $this->assertInstanceOf(PDO::class, $nested);
        foreach (glob($this->tmpDir . '/sub/dir/n.db*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tmpDir . '/sub/dir');
        @rmdir($this->tmpDir . '/sub');
        foreach (glob($this->tmpDir . '/boot.db*') ?: [] as $f) {
            @unlink($f);
        }
        $this->assertSame($this->cdb, docsCompanionDb(), 'cached');
        $this->assertSame($this->tmpDir . '/companion_bridge.db', docsCompanionDbPath());
        putenv('DOCS_COMPANION_DB_PATH');
        $this->assertStringEndsWith('/db/companion_bridge.db', docsCompanionDbPath());
    }

    public function testPollKeySources(): void
    {
        $this->assertSame('poll-secret-123', docsCompanionPollKey($this->db));
        putenv('DOCS_COMPANION_POLL_KEY');
        $this->assertNull(docsCompanionPollKey($this->db));
        docsSetSetting('companion_poll_key', ' stored-key ', $this->db);
        $this->assertSame('stored-key', docsCompanionPollKey($this->db));
    }

    // ------------------------------------------------------------ threads + isolation

    public function testThreadIsolationAcrossUsers(): void
    {
        $a = docsCompanionSendMessage($this->alice, 'hello from alice');
        $b = docsCompanionSendMessage($this->bob, 'hello from bob');
        $this->assertNotSame($a['thread_id'], $b['thread_id']);
        $this->assertCount(1, docsCompanionListThreads($this->alice['id']));
        $this->assertSame(1, docsCompanionListThreads($this->bob['id'])[0]['message_count']);
        foreach ([fn() => docsCompanionListMessages($this->bob['id'], $a['thread_id']),
                     fn() => docsCompanionSendMessage($this->bob, 'sneak', [], $a['thread_id'])] as $fn) {
            try {
                $fn();
                $this->fail('cross-user thread access must fail');
            } catch (\DocsNotFoundException $e) {
                $this->assertSame('companion.thread_not_found', $e->errorCode);
            }
        }
        $this->assertCount(1, docsCompanionListMessages($this->alice['id'], $a['thread_id']));
    }

    public function testCreateThreadAndReuseLatest(): void
    {
        $t1 = docsCompanionCreateThread($this->alice['id'], '  Planning  ');
        $this->assertSame('Planning', $t1['title']);
        $this->assertSame($t1['id'], docsCompanionSendMessage($this->alice, 'one')['thread_id'], 'reuses the latest thread');
        $t2 = docsCompanionCreateThread($this->alice['id']);
        $this->assertSame($t2['id'], docsCompanionSendMessage($this->alice, 'two')['thread_id']);
        $this->assertCount(2, docsCompanionListThreads($this->alice['id']));
    }

    // ------------------------------------------------------------ §2.3 context

    public function testContextKeysAreExactlyTheLockedSix(): void
    {
        $r = docsCompanionSendMessage($this->alice, '  What is this?  ', [
            'page' => 'doc', 'doc_id' => (string)$this->doc['id'], 'doc_version' => 99, 'folder_path' => '/Unfiled', 'mode' => 'write',
            'focused_proposal_id' => 7, 'body_md' => 'LEAK', 'selection_text' => 'LEAK2', 'junk' => 'x',
        ], null, $this->db);
        $this->assertSame('What is this?', $r['message']['body']);
        $this->assertSame('pending', $r['message']['status']);
        $this->assertSame(['id' => $this->doc['id'], 'title' => 'Runbook'], $r['message']['doc'], 'title comes from the DB');
        $this->assertArrayNotHasKey('metadata_json', $r['message']);

        $raw = json_decode((string)$this->cdb->query('SELECT metadata_json FROM companion_messages')->fetchColumn(), true);
        $keys = ['page', 'doc_id', 'doc_version', 'folder_path', 'mode', 'focused_proposal_id'];
        $this->assertSame($keys, array_keys($raw['context']));
        $this->assertSame((int)$this->doc['version'], $raw['context']['doc_version'], 'version comes from the DB, not the client');
        $this->assertSame('write', $raw['context']['mode']);
        $this->assertSame(7, $raw['context']['focused_proposal_id']);
        $this->assertStringNotContainsString('SECRET BODY TEXT', (string)json_encode($raw));
        $this->assertStringNotContainsString('LEAK', (string)json_encode($raw), 'no content rides in the context');
    }

    public function testContextDropsUnknownTrashedAndInvalidDocs(): void
    {
        foreach ([0, -3, 'abc', '1e3', 999999, null, [1]] as $bad) {
            $c = docsCompanionNormalizeContext(['doc_id' => $bad, 'doc_version' => 4], $this->db);
            $this->assertNull($c['context']['doc_id']);
            $this->assertNull($c['context']['doc_version']);
            $this->assertNull($c['doc_title']);
        }
        docsTrashDocument($this->doc['id'], $this->db);
        $this->assertNull(docsCompanionNormalizeContext(['doc_id' => $this->doc['id']], $this->db)['context']['doc_id'], 'trashed is dropped');
        $this->assertNull(docsCompanionNormalizeContext(['page' => 'graph'], $this->db)['context']['page']);
        $this->assertNull(docsCompanionNormalizeContext(['mode' => 'bogus'], $this->db)['context']['mode']);
    }

    // ------------------------------------------------------------ validation + rate limit

    public function testMessageValidationAndLengthCap(): void
    {
        foreach ([null, '', '   ', 12, ['x']] as $bad) {
            try {
                docsCompanionSendMessage($this->alice, $bad);
                $this->fail('empty body must be rejected');
            } catch (\DocsValidationException $e) {
                $this->assertSame('companion.body_required', $e->errorCode);
            }
        }
        $max = docsCompanionSendMessage($this->alice, str_repeat('a', 16384));
        $this->assertSame(16384, strlen($max['message']['body']));
        try {
            docsCompanionSendMessage($this->alice, str_repeat('a', 16385));
            $this->fail('over 16 KB must be rejected');
        } catch (DocsCompanionException $e) {
            $this->assertSame(413, $e->status);
            $this->assertSame('companion.message_too_long', $e->errorCode);
        }
        $this->expectException(DocsCompanionException::class);
        docsCompanionSendMessage($this->alice, str_repeat('é', 8200));
    }

    public function testRateLimit(): void
    {
        docsCompanionRateLimit('x', 2, 60, $this->cdb, 1000);
        docsCompanionRateLimit('x', 2, 60, $this->cdb, 1001);
        try {
            docsCompanionRateLimit('x', 2, 60, $this->cdb, 1002);
            $this->fail('third hit in the window is limited');
        } catch (DocsCompanionException $e) {
            $this->assertSame(429, $e->status);
        }
        docsCompanionRateLimit('x', 2, 60, $this->cdb, 1061);
        docsCompanionRateLimit('y', 2, 60, $this->cdb, 1002);
        for ($i = 0; $i < DOCS_COMPANION_RATE_MAX; $i++) {
            docsCompanionSendMessage($this->alice, "m$i");
        }
        $this->expectException(DocsCompanionException::class);
        docsCompanionSendMessage($this->alice, 'one too many');
    }

    public function testRateLimitRollsBackOnDbError(): void
    {
        $broken = new PDO('sqlite::memory:');
        $broken->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->expectException(\PDOException::class);
        docsCompanionRateLimit('x', 2, 60, $broken);
    }

    // ------------------------------------------------------------ poll / ack / reply lifecycle

    public function testPollAckReplyLifecycle(): void
    {
        $m1 = docsCompanionSendMessage($this->alice, 'first', ['page' => 'doc', 'doc_id' => $this->doc['id']]);
        $m2 = docsCompanionSendMessage($this->bob, 'second');
        $t1 = $m1['thread_id'];

        $p = docsCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([$m1['message']['id'], $m2['message']['id']], array_column($p['messages'], 'message_id'));
        $first = $p['messages'][0];
        $this->assertSame('alice', $first['username']);
        $this->assertSame($this->doc['id'], $first['context']['doc_id']);
        $this->assertSame('Runbook', $first['doc_title']);
        $this->assertSame(6, count($first['context']));
        $this->assertMatchesRegularExpression(DOCS_API_KEY_PATTERN, $first['api_key']);
        $this->assertSame($m2['message']['id'], $p['next_since_id']);
        $this->assertSame($p['next_since_id'], docsCompanionGetCursor($this->cdb, 'poll_key', 'polled'));

        // At-least-once: redelivered until acked; since_id and limit filter.
        $this->assertCount(2, docsCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, docsCompanionPoll($m1['message']['id'], 20, 'poll_key', $this->db)['messages']);
        $this->assertCount(1, docsCompanionPoll(0, 1, 'poll_key', $this->db)['messages']);

        $this->assertSame(1, docsCompanionAck([$m1['message']['id'], 9999, 'x', -1, $m1['message']['id']]));
        $this->assertSame(0, docsCompanionAck([(string)$m1['message']['id']]), 'second ack is a no-op');
        $this->assertSame([$m2['message']['id']], array_column(docsCompanionPoll(0, 20, 'poll_key', $this->db)['messages'], 'message_id'));
        $this->assertSame($m1['message']['id'], docsCompanionGetCursor($this->cdb, 'poll_key', 'acked'));
        $this->assertSame(0, docsCompanionGetCursor($this->cdb, 'nobody', 'acked'));

        // Reply without in_reply_to answers the oldest open (here: acked) inbound message; a filed proposal surfaces.
        $reply = docsCompanionReply($t1, 'Here is the answer', null, ['proposal_id' => 12]);
        $this->assertSame('out', $reply['direction']);
        $this->assertSame('delivered', $reply['status']);
        $this->assertSame($m1['message']['id'], $reply['in_reply_to_id']);
        $this->assertSame(['id' => 12], $reply['proposal']);
        $this->assertSame('replied', docsCompanionListMessages($this->alice['id'], $t1)[0]['status']);
        $this->assertCount(2, docsCompanionListMessages($this->alice['id'], $t1));
        $this->assertCount(1, docsCompanionListMessages($this->alice['id'], $t1, $m1['message']['id']));

        // Replying straight to a pending message also closes it.
        $r2 = docsCompanionReply($m2['thread_id'], 'reply to bob', $m2['message']['id']);
        $this->assertSame($m2['message']['id'], $r2['in_reply_to_id']);
        $this->assertNull($r2['proposal']);
        $this->assertSame([], docsCompanionPoll(0, 20, 'poll_key', $this->db)['messages']);
        $row = $this->cdb->query('SELECT acked_at, replied_at FROM companion_messages WHERE id = ' . $m2['message']['id'])->fetch(PDO::FETCH_ASSOC);
        $this->assertNotNull($row['acked_at']);
        $this->assertNotNull($row['replied_at']);

        // A reply with nothing open is standalone; a bogus proposal_id is ignored.
        $loose = docsCompanionReply($t1, 'unprompted', null, ['proposal_id' => 'abc']);
        $this->assertNull($loose['in_reply_to_id']);
        $this->assertNull($loose['proposal']);
        $this->assertSame(['id' => 5], docsCompanionReply($t1, 'str id', null, ['proposal_id' => '5'])['proposal']);
    }

    public function testReplyAndAckValidation(): void
    {
        $m = docsCompanionSendMessage($this->alice, 'q');
        $other = docsCompanionSendMessage($this->bob, 'q2');
        foreach ([fn() => docsCompanionReply('nope', 'x'),
                     fn() => docsCompanionReply($m['thread_id'], 'x', $other['message']['id'])] as $fn) {
            try {
                $fn();
                $this->fail('expected not found');
            } catch (\DocsNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            docsCompanionReply($m['thread_id'], str_repeat('a', DOCS_COMPANION_MAX_REPLY + 1));
            $this->fail('too long');
        } catch (DocsCompanionException $e) {
            $this->assertSame(413, $e->status);
        }
        foreach ([[], [0, 'abc'], range(1, 501)] as $bad) {
            try {
                docsCompanionAck($bad);
                $this->fail('invalid ids');
            } catch (\DocsValidationException $e) {
                $this->assertSame('companion.invalid_ids', $e->errorCode);
            }
        }
        $this->expectException(\DocsValidationException::class);
        docsCompanionReply($m['thread_id'], '   ');
    }

    public function testReplyRollsBackOnFailure(): void
    {
        $m = docsCompanionSendMessage($this->alice, 'q');
        $this->cdb->exec("CREATE TRIGGER boom BEFORE INSERT ON companion_messages WHEN NEW.direction = 'out' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        try {
            docsCompanionReply($m['thread_id'], 'x');
            $this->fail('trigger should abort');
        } catch (\PDOException) {
            $this->assertFalse($this->cdb->inTransaction());
        }
    }

    public function testPollSkipsInactiveUsers(): void
    {
        docsCompanionSendMessage($this->bob, 'hi');
        $this->db->exec("UPDATE users SET status = 'disabled' WHERE username = 'bob'");
        $p = docsCompanionPoll(0, 20, 'poll_key', $this->db);
        $this->assertSame([], $p['messages']);
        $this->assertGreaterThan(0, $p['next_since_id'], 'cursor still advances past skipped rows');
    }

    // ------------------------------------------------------------ hidden companion_bridge keys

    public function testHiddenBridgeKeyIsolationAndStability(): void
    {
        $token = docsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertSame($token, docsCompanionUserToken($this->alice['id'], $this->db), 'stable across calls');
        $this->assertNotSame($token, docsCompanionUserToken($this->bob['id'], $this->db));

        $this->assertSame([], docsListApiKeys($this->alice['id'], false, $this->db));
        $all = docsListApiKeys($this->alice['id'], true, $this->db);
        $this->assertCount(1, $all);
        $this->assertSame('companion_bridge', $all[0]['key_kind']);
        $this->assertSame('Companion bridge', $all[0]['name']);
        $this->assertStringNotContainsString($token, json_encode($all));

        $this->assertStringNotContainsString($token, json_encode($this->db->query('SELECT * FROM api_keys')->fetchAll(PDO::FETCH_ASSOC)));
        $cipher = (string)$this->cdb->query('SELECT token_ciphertext FROM companion_tokens WHERE user_id = ' . $this->alice['id'])->fetchColumn();
        $this->assertStringNotContainsString($token, $cipher);
        $this->assertSame($this->alice['id'], docsResolveApiKey($token, $this->db)['id']);
    }

    public function testBridgeKeyRotatesWhenRevokedOrSecretRotated(): void
    {
        $t1 = docsCompanionUserToken($this->alice['id'], $this->db);
        docsRevokeApiKey(docsResolveApiKey($t1, $this->db)['api_key_id'], $this->alice['id'], $this->db);
        $t2 = docsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t1, $t2);
        $this->assertNull(docsResolveApiKey($t1, $this->db));
        $this->assertNotNull(docsResolveApiKey($t2, $this->db));

        putenv('DOCS_COMPANION_POLL_KEY=rotated-poll-key');
        $t3 = docsCompanionUserToken($this->alice['id'], $this->db);
        $this->assertNotSame($t2, $t3, 'undecryptable ciphertext forces a rotation');
        $this->assertNull(docsResolveApiKey($t2, $this->db));

        $this->assertNull(docsCompanionDecrypt('not base64!!', str_repeat('k', 32)));
        $this->assertNull(docsCompanionDecrypt(base64_encode('short'), str_repeat('k', 32)));
        $enc = docsCompanionEncrypt('hello', str_repeat('k', 32));
        $this->assertSame('hello', docsCompanionDecrypt($enc, str_repeat('k', 32)));
        $this->assertNull(docsCompanionDecrypt($enc, str_repeat('z', 32)));
    }

    public function testBridgeKeyNameFollowsConfiguredName(): void
    {
        $GLOBALS['__docs_companion_name'] = 'Zephyr';
        try {
            docsCompanionUserToken($this->alice['id'], $this->db);
            $this->assertSame('Zephyr bridge', docsListApiKeys($this->alice['id'], true, $this->db)[0]['name']);
        } finally {
            unset($GLOBALS['__docs_companion_name']);
        }
    }

    // ------------------------------------------------------------ fail-closed auth

    public function testRequireUserFailsClosed(): void
    {
        $this->asSession($this->alice);
        $this->assertSame('alice', docsCompanionRequireUser(false)['username']);
        $this->assertSame('session', docsCompanionRequireUser(false)['auth_method']);

        $_SESSION = [];
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequireUser(false))->status);

        $this->asSession($this->alice, 'POST', false);
        $r = $this->capture(fn() => docsCompanionRequireUser(true));
        $this->assertSame(403, $r->status);
        $this->assertSame('auth.csrf_invalid', $r->body['error_object']['code']);
        $this->asSession($this->alice, 'POST');
        $this->assertSame('alice', docsCompanionRequireUser(true)['username']);

        $this->asSession($this->bot);
        $this->assertSame(403, $this->capture(fn() => docsCompanionRequireUser(false))->status, 'agent session');

        $this->asSession($this->alice);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer doc_' . str_repeat('0', 48);
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequireUser(false))->status, 'bad bearer never falls back');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic abc';
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequireUser(false))->status);

        $std = docsCreateApiKey($this->alice['id'], 'std', [], 'standard', $this->db)['api_key'];
        $this->asBearer($std);
        $this->assertSame(403, $this->capture(fn() => docsCompanionRequireUser(false))->status, 'standard key refused');
        $this->asBearer(docsCompanionUserToken($this->alice['id'], $this->db));
        $u = docsCompanionRequireUser(true);
        $this->assertSame('alice', $u['username']);
        $this->assertSame('companion_token', $u['auth_method']);

        $this->asBearer(docsCreateApiKey($this->bot['id'], 'b', [], 'companion_bridge', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => docsCompanionRequireUser(false))->status, 'agent key is not a user token');

        $GLOBALS['__docs_companion_enabled'] = false;
        $this->asSession($this->alice);
        $this->assertSame(503, $this->capture(fn() => docsCompanionRequireUser(false))->status);
    }

    public function testRequirePollerFailsClosed(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status, 'no header');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ';
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status);
        $this->asBearer('wrong-key');
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status);

        $this->asBearer('poll-secret-123');
        $this->assertSame(['kind' => 'poll_key', 'consumer' => 'poll_key'], docsCompanionRequirePoller($this->db));

        $this->asBearer(docsCompanionUserToken($this->alice['id'], $this->db));
        $this->assertSame(403, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status, 'humans never poll');
        $this->asBearer(docsCreateApiKey($this->bot['id'], 'std', [], 'standard', $this->db)['api_key']);
        $this->assertSame(403, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status);

        $agent = docsCreateApiKey($this->bot['id'], 'bridge', [], 'companion_bridge', $this->db);
        $this->asBearer($agent['api_key']);
        $this->assertSame(['kind' => 'agent_key', 'consumer' => 'agent:' . $this->bot['id']], docsCompanionRequirePoller($this->db));

        putenv('DOCS_COMPANION_POLL_KEY');
        $this->asBearer('poll-secret-123');
        $this->assertSame(401, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status, 'no poll key configured: closed');

        $GLOBALS['__docs_companion_enabled'] = false;
        $this->asBearer($agent['api_key']);
        $this->assertSame(503, $this->capture(fn() => docsCompanionRequirePoller($this->db))->status);
    }

    // ------------------------------------------------------------ endpoint handlers (envelope)

    public function testApiHandlersRoundTrip(): void
    {
        $r = $this->capture(fn() => docsCompanionApiHealth());
        $this->assertSame(200, $r->status);
        $this->assertSame('ok', $r->body['status']);
        $this->assertTrue($r->body['enabled']);

        $this->asSession($this->alice, 'POST');
        $this->json(['title' => 'Chat']);
        $r = $this->capture(fn() => docsCompanionApiThreads());
        $this->assertSame(201, $r->status);
        $threadId = $r->body['data']['thread']['id'];

        $this->asSession($this->alice, 'POST');
        $this->json(['body' => 'hi', 'thread_id' => $threadId, 'context' => ['page' => 'doc', 'doc_id' => $this->doc['id']]]);
        $r = $this->capture(fn() => docsCompanionApiMessages());
        $this->assertSame(201, $r->status);
        $this->assertSame($threadId, $r->body['data']['thread_id']);
        $msgId = $r->body['data']['message']['id'];

        $this->asSession($this->alice);
        $_GET = ['thread_id' => $threadId, 'after_id' => '0'];
        $this->assertCount(1, $this->capture(fn() => docsCompanionApiMessages())->body['data']['messages']);
        $_GET = [];
        $this->assertSame(400, $this->capture(fn() => docsCompanionApiMessages())->status);
        $this->assertCount(1, $this->capture(fn() => docsCompanionApiThreads())->body['data']['threads']);

        $this->asBearer(docsCompanionUserToken($this->alice['id'], $this->db), 'POST');
        $this->json(['message' => 'via token', 'context' => 'oops']);
        $this->assertSame(201, $this->capture(fn() => docsCompanionApiMessages())->status);

        $this->asBearer('poll-secret-123');
        $_GET = ['since_id' => '0', 'limit' => '0'];
        $this->assertCount(2, $this->capture(fn() => docsCompanionApiPoll())->body['data']['messages']);

        $this->asBearer('poll-secret-123', 'POST');
        $this->json(['ids' => [$msgId]]);
        $this->assertSame(1, $this->capture(fn() => docsCompanionApiAck())->body['data']['acked']);
        $this->json(['message_ids' => 'nope']);
        $this->assertSame(400, $this->capture(fn() => docsCompanionApiAck())->status);

        $this->json(['thread_id' => $threadId, 'body' => 'answer', 'in_reply_to_id' => (string)$msgId, 'metadata' => ['proposal_id' => 3]]);
        $r = $this->capture(fn() => docsCompanionApiReply());
        $this->assertSame(201, $r->status);
        $this->assertSame($msgId, $r->body['data']['message']['in_reply_to_id']);
        $this->assertSame(['id' => 3], $r->body['data']['message']['proposal']);
        $this->json(['thread_id' => $threadId, 'body' => 'free', 'in_reply_to_id' => 'x', 'metadata' => 'bad']);
        $this->assertSame(201, $this->capture(fn() => docsCompanionApiReply())->status);
        $this->json(['body' => 'no thread']);
        $this->assertSame(404, $this->capture(fn() => docsCompanionApiReply())->status);

        $this->asBearer('poll-secret-123', 'POST');
        $this->assertSame(405, $this->capture(fn() => docsCompanionApiPoll())->status);
        $this->assertSame(405, $this->capture(fn() => docsCompanionApiHealth())->status);
    }

    public function testHealthReportsBrokenDb(): void
    {
        $GLOBALS['__docs_companion_db'] = new PDO('sqlite::memory:');
        $r = $this->capture(fn() => docsCompanionApiHealth());
        $this->assertSame(503, $r->status);
        $this->assertSame('error', $r->body['status']);
    }
}
