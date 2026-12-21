<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

/** P5-4: HTTP roundtrip of /companion-bridge/api/v1/*.php and the /admin/companion.php page (php -S). */
final class CompanionBridgeApiTest extends TestCase
{
    private const POLL = 'poll-key-for-tests';

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private PDO $db;
    private array $admin;
    private array $doc;
    private string $stdKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/skin.php';
        require_once __DIR__ . '/../../../public/includes/documents.php';
        $this->dbPath = $this->tmpDir . '/api.db';
        $this->db = docsOpenDb($this->dbPath);
        docsEnsureUnfiledFolder($this->db);
        $this->admin = docsCreateUser(['username' => 'admin', 'email' => 'admin@example.com', 'password' => 'password-123', 'role' => 'admin'], $this->db);
        docsCreateUser(['username' => 'alice', 'email' => 'alice@example.com', 'password' => 'password-123'], $this->db);
        docsCreateUser(['username' => 'robot', 'email' => 'robot@example.com', 'account_type' => 'agent'], $this->db);
        $this->doc = docsCreateDocument(['title' => 'Admin plan', 'body_md' => 'CONFIDENTIAL BODY'], $this->admin['id'], $this->db);
        $this->stdKey = docsCreateApiKey($this->admin['id'], 'admin', [], 'standard', $this->db)['api_key'];
        $this->boot(['DOCS_COMPANION_ENABLED' => '1', 'DOCS_COMPANION_POLL_KEY' => self::POLL, 'DOCS_COMPANION_NAME' => 'Zephyr']);
    }

    protected function tearDown(): void
    {
        $this->server?->stop(2, SIGKILL);
        foreach (['', '-wal', '-shm'] as $sfx) {
            @unlink($this->tmpDir . '/companion_bridge.db' . $sfx);
            @unlink($this->dbPath . $sfx);
        }
        parent::tearDown();
    }

    private function boot(array $env): void
    {
        $this->server?->stop(2, SIGKILL);
        [$this->server, $this->base] = $this->startPublicPhpServer($env + [
            'DOCS_DB_PATH' => $this->dbPath,
            'DOCS_COMPANION_DB_PATH' => $this->tmpDir . '/companion_bridge.db',
        ]);
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false, 'cookies' => $jar ?? false]);
    }

    /** @return array{0:Client,1:string} cookie client + CSRF token */
    private function login(string $user, string $pass = 'password-123'): array
    {
        $c = $this->client(new CookieJar());
        $r = $c->post('/api/session-login.php', ['json' => ['username' => $user, 'password' => $pass]]);
        $this->assertSame(200, $r->getStatusCode());
        return [$c, json_decode((string)$r->getBody(), true)['data']['csrf_token']];
    }

    /** @return array{0:int,1:array,2:array<string,string>} */
    private function call(Client $c, string $method, string $ep, array $opts = []): array
    {
        $res = $c->request($method, "/companion-bridge/api/v1/$ep.php", $opts);
        return [$res->getStatusCode(), json_decode((string)$res->getBody(), true) ?? [], array_map(fn($v) => $v[0], $res->getHeaders())];
    }

    private function poller(): array
    {
        return ['headers' => ['Authorization' => 'Bearer ' . self::POLL]];
    }

    public function testHealthIsPublicWithSecurityHeaders(): void
    {
        [$s, $b, $h] = $this->call($this->client(), 'GET', 'health');
        $this->assertSame(200, $s);
        $this->assertSame('ok', $b['status']);
        $this->assertTrue($b['enabled']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options'] ?? null);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'health')[0]);
    }

    public function testFullRoundTripWithDocContextHiddenKeysAndThreadIsolation(): void
    {
        [$admin, $csrf] = $this->login('admin');
        $hdr = ['X-CSRF-Token' => $csrf];

        $this->assertSame(401, $this->call($this->client(), 'GET', 'threads')[0]);
        $this->assertSame(403, $this->call($admin, 'POST', 'threads', ['json' => []])[0], 'missing CSRF');
        $this->assertSame(401, $this->call($admin, 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer nope']])[0], 'bad bearer never falls back to the session');
        $this->assertSame(403, $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $this->stdKey]])[0], 'standard key refused');

        [$s, $b] = $this->call($admin, 'POST', 'threads', ['json' => ['title' => 'Plans'], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $thread = $b['data']['thread']['id'];

        [$s, $b] = $this->call($admin, 'POST', 'messages', ['json' => [
            'thread_id' => $thread, 'body' => 'Tighten the intro',
            'context' => ['page' => 'doc', 'doc_id' => $this->doc['id'], 'doc_version' => 77, 'mode' => 'write', 'body_md' => 'CONFIDENTIAL BODY'],
        ], 'headers' => $hdr]);
        $this->assertSame(201, $s);
        $msgId = $b['data']['message']['id'];
        $this->assertSame('Admin plan', $b['data']['message']['doc']['title']);

        $this->assertSame(413, $this->call($admin, 'POST', 'messages', ['json' => ['body' => str_repeat('a', 16385)], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'POST', 'messages', ['json' => ['body' => ' '], 'headers' => $hdr])[0]);
        $this->assertSame(400, $this->call($admin, 'GET', 'messages')[0], 'thread_id required');

        // Poller: the §2.3 context only, plus a per-user hidden key; humans cannot poll.
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll')[0]);
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer wrong']])[0]);
        $this->assertSame(401, $this->call($admin, 'GET', 'poll')[0], 'a session is not a poll credential');
        [$s, $b] = $this->call($this->client(), 'GET', 'poll', $this->poller() + ['query' => ['since_id' => 0, 'limit' => 10]]);
        $this->assertSame(200, $s);
        $item = $b['data']['messages'][0];
        $this->assertSame($msgId, $item['message_id']);
        $this->assertSame(['page', 'doc_id', 'doc_version', 'folder_path', 'mode', 'focused_proposal_id'], array_keys($item['context']));
        $this->assertSame($this->doc['id'], $item['context']['doc_id']);
        $this->assertSame((int)$this->doc['version'], $item['context']['doc_version']);
        $this->assertStringNotContainsString('CONFIDENTIAL BODY', json_encode($item), 'document content never rides in the handoff');
        $userToken = $item['api_key'];
        $this->assertMatchesRegularExpression('/^doc_[0-9a-f]{48}$/', $userToken);

        // The hidden key never shows in the user's key list; it works as that user's companion token only.
        $list = (string)$this->client()->get('/api/list-api-keys.php', ['headers' => ['X-API-Key' => $this->stdKey]])->getBody();
        $this->assertStringNotContainsString($userToken, $list);
        $this->assertStringNotContainsString('companion_bridge', $list);
        $this->assertStringNotContainsString('Zephyr bridge', $list);
        [$s, $b] = $this->call($this->client(), 'GET', 'threads', ['headers' => ['Authorization' => 'Bearer ' . $userToken]]);
        $this->assertSame(200, $s);
        $this->assertSame([$thread], array_column($b['data']['threads'], 'id'));
        $this->assertSame(403, $this->call($this->client(), 'GET', 'poll', ['headers' => ['Authorization' => 'Bearer ' . $userToken]])[0], 'user token cannot poll');

        // Ack then no redelivery.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]])[0]);
        $this->assertSame(400, $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => []]] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'ack', ['json' => ['ids' => [$msgId]]] + $this->poller());
        $this->assertSame([200, 1], [$s, $b['data']['acked']]);
        $this->assertSame([], $this->call($this->client(), 'GET', 'poll', $this->poller())[1]['data']['messages']);

        // Reply (with the proposal the companion filed under its own agent account), then the browser sees it.
        $this->assertSame(401, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => $thread, 'body' => 'x']])[0]);
        $this->assertSame(404, $this->call($this->client(), 'POST', 'reply', ['json' => ['thread_id' => 'nope', 'body' => 'x']] + $this->poller())[0]);
        [$s, $b] = $this->call($this->client(), 'POST', 'reply', ['json' => [
            'thread_id' => $thread, 'body' => '**Done**', 'in_reply_to_id' => $msgId, 'metadata' => ['proposal_id' => 9],
        ]] + $this->poller());
        $this->assertSame(201, $s);
        $this->assertSame('out', $b['data']['message']['direction']);
        [$s, $b] = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread, 'after_id' => $msgId]]);
        $this->assertSame(200, $s);
        $this->assertSame(['**Done**'], array_column($b['data']['messages'], 'body'));
        $this->assertSame(['id' => 9], $b['data']['messages'][0]['proposal']);
        $all = $this->call($admin, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[1]['data']['messages'];
        $this->assertSame('replied', $all[0]['status']);
        $this->assertStringNotContainsString($userToken, json_encode($all), 'browser projections carry no key');

        // Another user cannot read or write admin's thread.
        [$alice, $aCsrf] = $this->login('alice');
        $this->assertSame(404, $this->call($alice, 'GET', 'messages', ['query' => ['thread_id' => $thread]])[0]);
        $this->assertSame(404, $this->call($alice, 'POST', 'messages', ['json' => ['thread_id' => $thread, 'body' => 'hi'], 'headers' => ['X-CSRF-Token' => $aCsrf]])[0]);
        $this->assertSame([], $this->call($alice, 'GET', 'threads')[1]['data']['threads']);

        // Methods.
        $this->assertSame(405, $this->call($admin, 'DELETE', 'threads', ['headers' => $hdr])[0]);
        $this->assertSame(405, $this->call($this->client(), 'POST', 'poll', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'ack', $this->poller())[0]);
        $this->assertSame(405, $this->call($this->client(), 'GET', 'reply', $this->poller())[0]);
    }

    public function testBrowserNeverReceivesKeyPlaintext(): void
    {
        [$admin, $csrf] = $this->login('admin');
        $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'hi'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $token = $this->call($this->client(), 'GET', 'poll', $this->poller())[1]['data']['messages'][0]['api_key'];
        foreach (['/admin/companion.php', '/admin/index.php', '/admin/settings.php', '/admin/doc.php?id=' . $this->doc['id']] as $path) {
            $body = (string)$admin->get($path)->getBody();
            $this->assertStringNotContainsString($token, $body, $path);
            $this->assertStringNotContainsString(self::POLL, $body, $path);
        }
        $me = (string)$admin->get('/api/session-me.php')->getBody();
        $this->assertStringNotContainsString($token, $me);
        $keys = (string)$admin->get('/api/list-api-keys.php', ['headers' => ['X-API-Key' => $this->stdKey]])->getBody();
        $this->assertStringNotContainsString($token, $keys);
    }

    public function testCompanionPageDrawerBubbleAndAssets(): void
    {
        $this->assertSame('/admin/login.php', parse_url($this->client()->get('/admin/companion.php')->getHeaderLine('Location'), PHP_URL_PATH));

        [$admin] = $this->login('admin');
        $res = $admin->get('/admin/companion.php');
        $html = (string)$res->getBody();
        $this->assertSame(200, $res->getStatusCode());
        $this->assertStringContainsString('<title>Ask Zephyr · Docs</title>', $html);
        $this->assertStringContainsString('data-companion-mount', $html);
        $this->assertStringContainsString('data-companion-name="Zephyr"', $html);
        $this->assertStringContainsString('/assets/js/companion.js', $html);
        $this->assertStringContainsString('/assets/vendor/sanctum-companion-shell/css/companion.css', $html);
        $this->assertStringNotContainsString('doc-companion-bubble', $html);
        $this->assertStringNotContainsString('id="doc-bottom-bar"', $html);
        $this->assertSame(1, substr_count($html, 'data-companion-mount'), 'only the page chat mounts here, not the drawer');

        // Expand hand-off: the validated context lands in <main>, exactly the locked keys.
        $ctx = rawurlencode(json_encode(['page' => 'doc', 'doc_id' => $this->doc['id'], 'evil' => 'x', 'body_md' => 'LEAK']));
        $html = (string)$admin->get('/admin/companion.php?ctx=' . $ctx)->getBody();
        $this->assertSame(1, preg_match("/data-companion-context='([^']*)'/", $html, $m));
        $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertSame(['page', 'doc_id', 'doc_version', 'folder_path', 'mode', 'focused_proposal_id'], array_keys($decoded));
        $this->assertSame('companion', $decoded['page']);
        $this->assertStringNotContainsString('LEAK', $html);

        // Any other admin page: bubble labelled from config, drawer companion panel mounts the chat, boot script.
        $page = (string)$admin->get('/admin/settings.php')->getBody();
        $this->assertStringContainsString('class="doc-companion-bubble"', $page);
        $this->assertStringContainsString('aria-label="Ask Zephyr"', $page);
        $this->assertStringContainsString('data-tab="companion"', $page);
        $this->assertStringContainsString('data-companion-mount data-companion-mode="drawer"', $page);
        $this->assertStringContainsString('/assets/js/companion.js', $page);
        $this->assertStringNotContainsString('Companion is off', $page);

        foreach (['/assets/js/companion.js', '/assets/vendor/sanctum-companion-shell/css/companion.css',
                     '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js'] as $path) {
            $r = $this->client()->get($path);
            $this->assertSame(200, $r->getStatusCode(), $path);
            $this->assertDoesNotMatchRegularExpression('#https?://(?!www\.w3\.org)#', (string)$r->getBody(), $path);
        }
    }

    public function testDisabledCompanionIsANoOpAndEndpointsFailClosed(): void
    {
        $this->boot(['DOCS_COMPANION_ENABLED' => '0', 'DOCS_COMPANION_POLL_KEY' => self::POLL]);
        [$admin, $csrf] = $this->login('admin');
        $this->assertSame(503, $this->call($admin, 'GET', 'threads')[0]);
        $this->assertSame(503, $this->call($admin, 'POST', 'messages', ['json' => ['body' => 'x'], 'headers' => ['X-CSRF-Token' => $csrf]])[0]);
        $this->assertSame(503, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
        $this->assertFalse($this->call($this->client(), 'GET', 'health')[1]['enabled']);

        $this->assertSame(404, $admin->get('/admin/companion.php')->getStatusCode());
        $page = (string)$admin->get('/admin/settings.php')->getBody();
        $this->assertStringNotContainsString('doc-companion-bubble', $page);
        $this->assertStringNotContainsString('companion.js', $page);
        $this->assertStringNotContainsString('data-companion-mount', $page);
        $this->assertStringContainsString('Companion is off.', $page);
        $this->assertStringContainsString('aria-disabled="true"', $page);
    }

    public function testWithoutPollKeyThePollPathStaysClosed(): void
    {
        $this->boot(['DOCS_COMPANION_ENABLED' => '1']);
        $this->assertSame(401, $this->call($this->client(), 'GET', 'poll', $this->poller())[0]);
    }
}
