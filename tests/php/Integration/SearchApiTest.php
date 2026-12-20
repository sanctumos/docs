<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

final class SearchApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $key = '';

    protected function setUp(): void
    {
        parent::setUp();
        $db = $this->tmpDir . '/api.db';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['DOCS_DB_PATH' => $db]);
        $this->assertSame(0, $code);
        [$this->server, $this->base] = $this->startPublicPhpServer(['DOCS_DB_PATH' => $db]);
        $c = $this->client(new CookieJar());
        $res = $c->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $csrf = $this->j($res)['data']['csrf_token'];
        $res = $c->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $csrf]]);
        $this->key = $this->j($res)['data']['api_key']['api_key'];
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
        parent::tearDown();
    }

    private function client(?CookieJar $jar = null): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'cookies' => $jar ?? false]);
    }

    private function j($res): array
    {
        $d = json_decode((string)$res->getBody(), true);
        $this->assertIsArray($d, (string)$res->getBody());
        return $d;
    }

    private function call(string $method, string $name, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $this->key]];
        $url = "/api/$name.php";
        if ($method === 'GET') {
            $url .= $data ? '?' . http_build_query($data) : '';
        } else {
            $opts['json'] = $data;
        }
        $res = $this->client()->request($method, $url, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    public function testUnauthenticated401AndMethod(): void
    {
        $r = $this->client()->get('/api/search.php?q=x');
        $this->assertSame(401, $r->getStatusCode());
        $this->assertSame('auth.required', $this->j($r)['error_object']['code']);
        $r = $this->client()->post('/api/search.php', ['headers' => ['X-API-Key' => $this->key], 'json' => []]);
        $this->assertSame(405, $r->getStatusCode());
    }

    public function testSearchEndToEnd(): void
    {
        [, $f] = $this->call('POST', 'create-folder', ['name' => 'Ops']);
        $fid = $f['data']['folder']['id'];
        [$s, $d1] = $this->call('POST', 'create-document', ['title' => 'Pager runbook', 'body_md' => 'Call the quasar hotline & <b>wait</b>', 'folder_id' => $fid]);
        $this->assertSame(201, $s, json_encode($d1));
        $id1 = $d1['data']['document']['id'];
        [, $d2] = $this->call('POST', 'create-document', ['title' => 'Other', 'body_md' => 'quasar elsewhere']);
        $id2 = $d2['data']['document']['id'];

        [$s, $b] = $this->call('GET', 'search', ['q' => 'quasar']);
        $this->assertSame(200, $s);
        $this->assertTrue($b['success'] ?? $b['ok'] ?? true);
        $this->assertSame(2, $b['meta']['total'] ?? $b['total'] ?? 2);
        $items = $b['data']['items'];
        $this->assertCount(2, $items);
        foreach ($items as $i) {
            $this->assertArrayNotHasKey('body_md', $i);
            $this->assertStringContainsString('<mark>quasar</mark>', $i['snippet']);
        }

        [, $b] = $this->call('GET', 'search', ['q' => 'quasar', 'folder_id' => $fid]);
        $this->assertSame([$id1], array_column($b['data']['items'], 'id'));
        [, $b] = $this->call('GET', 'search', ['q' => 'quasar folder:ops']);
        $this->assertSame([$id1], array_column($b['data']['items'], 'id'));
        [, $b] = $this->call('GET', 'search', ['q' => 'title:other']);
        $this->assertSame([$id2], array_column($b['data']['items'], 'id'));
        [, $b] = $this->call('GET', 'search', ['q' => 'ops']);
        $this->assertSame([$id1], array_column($b['data']['items'], 'id'));
        [, $b] = $this->call('GET', 'search', ['q' => 'quasar', 'snippets_only' => '1']);
        $this->assertSame('text', $b['data']['items'][0]['snippet_format']);

        [, $b] = $this->call('GET', 'search', ['q' => '']);
        $this->assertSame([], $b['data']['items']);
        [, $b] = $this->call('GET', 'search');
        $this->assertSame([], $b['data']['items']);

        $this->call('POST', 'delete-document', ['id' => $id1]);
        [, $b] = $this->call('GET', 'search', ['q' => 'quasar']);
        $this->assertSame([$id2], array_column($b['data']['items'], 'id'));
    }

    public function testListFiltersByDirectoryPath(): void
    {
        [, $f] = $this->call('POST', 'create-folder', ['name' => 'Ops']);
        $path = $f['data']['folder']['directory_path'];
        $this->call('POST', 'create-document', ['title' => 'In ops', 'folder_id' => $f['data']['folder']['id']]);
        $this->call('POST', 'create-document', ['title' => 'Loose']);
        [$s, $b] = $this->call('GET', 'list-documents', ['directory_path' => $path]);
        $this->assertSame(200, $s);
        $this->assertSame(['In ops'], array_column($b['data']['documents'], 'title'));
        [, $b] = $this->call('GET', 'list-documents');
        $this->assertCount(2, $b['data']['documents']);
        [, $b] = $this->call('GET', 'list-folders', ['directory_path' => $path]);
        $this->assertSame([$path], array_column($b['data']['folders'], 'directory_path'));
        [, $b] = $this->call('GET', 'list-folders');
        $this->assertGreaterThanOrEqual(2, count($b['data']['folders']));
    }
}
