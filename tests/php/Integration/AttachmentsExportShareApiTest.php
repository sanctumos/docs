<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PDO;
use SanctumDocs\Tests\TestCase;
use SanctumDocs\Tests\Unit\AttachmentsExportShareTest;
use Symfony\Component\Process\Process;

final class AttachmentsExportShareApiTest extends TestCase
{
    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $assetDir = '';
    private string $key = '';
    private Client $sess;
    private string $csrf = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dbPath = $this->tmpDir . '/api.db';
        $this->assetDir = $this->tmpDir . '/assets';
        [$code] = $this->runCli(['--username=admin', '--email=admin@example.com', '--password=admin-pass-123'], ['DOCS_DB_PATH' => $this->dbPath]);
        $this->assertSame(0, $code);
        $this->boot([]);
    }

    private function boot(array $env): void
    {
        $this->stop();
        [$this->server, $this->base] = $this->startPublicPhpServer($env + ['DOCS_DB_PATH' => $this->dbPath, 'DOCS_ASSET_STORAGE_DIR' => $this->assetDir]);
        $this->sess = $this->client(new CookieJar());
        $res = $this->sess->post('/api/session-login.php', ['json' => ['username' => 'admin', 'password' => 'admin-pass-123']]);
        $this->csrf = $this->j($res)['data']['csrf_token'];
        if ($this->key === '') {
            $res = $this->sess->post('/api/create-api-key.php', ['json' => ['name' => 'k'], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
            $this->key = $this->j($res)['data']['api_key']['api_key'];
        }
    }

    private function stop(): void
    {
        if ($this->server !== null) {
            $this->server->stop(2, SIGKILL);
            $this->server = null;
        }
    }

    protected function tearDown(): void
    {
        $this->stop();
        foreach (glob($this->assetDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->assetDir);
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

    private function call(string $key, string $method, string $name, array $data = []): array
    {
        $opts = ['headers' => ['X-API-Key' => $key]];
        $url = "/api/$name.php";
        if ($method === 'GET') {
            $url .= $data ? '?' . http_build_query($data) : '';
        } else {
            $opts['json'] = $data;
        }
        $res = $this->client()->request($method, $url, $opts);
        return [$res->getStatusCode(), $this->j($res)];
    }

    private function get(string $key, string $path)
    {
        return $this->client()->get($path, ['headers' => ['X-API-Key' => $key]]);
    }

    private function png(int $w = 5, int $h = 5): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    private function upload(string $key, int $docId, string $bytes, string $name = 'p.png', array $headers = [], ?Client $client = null)
    {
        return ($client ?? $this->client())->post('/api/upload-attachment.php', [
            'headers' => ['X-API-Key' => $key] + $headers,
            'multipart' => [
                ['name' => 'document_id', 'contents' => (string)$docId],
                ['name' => 'file', 'contents' => $bytes, 'filename' => $name, 'headers' => ['Content-Type' => 'text/html']],
            ],
        ]);
    }

    private function agent(string $name, string $level, bool $share = false, ?int $folder = null): array
    {
        [$s, $b] = $this->call($this->key, 'POST', 'create-user', ['username' => $name, 'email' => "$name@example.com", 'password' => 'password-123', 'account_type' => 'agent']);
        $this->assertSame(201, $s, json_encode($b));
        $uid = $b['data']['user']['id'];
        $this->policy($uid, $level, $share, $folder);
        [, $k] = $this->call($this->key, 'POST', 'create-api-key', ['name' => 'ak', 'user_id' => $uid]);
        return [$uid, $k['data']['api_key']['api_key']];
    }

    private function policy(int $uid, string $level, ?bool $share = null, ?int $folder = null): array
    {
        $data = ['agent_user_id' => $uid, 'level' => $level, 'folder_id' => $folder];
        if ($share !== null) {
            $data['allow_public_share'] = $share;
        }
        [$s, $b] = $this->call($this->key, 'POST', 'set-agent-policy', $data);
        $this->assertSame(200, $s, json_encode($b));
        return $b['data']['policy'];
    }

    private function mkDoc(string $body = 'plain body', ?int $folder = null): int
    {
        [$s, $d] = $this->call($this->key, 'POST', 'create-document', ['title' => 'My Doc', 'body_md' => $body] + ($folder ? ['folder_id' => $folder] : []));
        $this->assertSame(201, $s, json_encode($d));
        return $d['data']['document']['id'];
    }

    public function testUnauthenticatedAndCsrfAndMethods(): void
    {
        $c = $this->client();
        foreach (['list-attachments', 'get-asset', 'export-document', 'list-shares'] as $n) {
            $r = $c->get("/api/$n.php?id=1&document_id=1&format=md");
            $this->assertSame(401, $r->getStatusCode(), $n);
        }
        foreach (['upload-attachment', 'delete-attachment', 'share-document', 'revoke-share'] as $n) {
            $this->assertSame(401, $c->post("/api/$n.php", ['json' => []])->getStatusCode(), $n);
        }
        $this->assertSame(405, $c->get('/api/share-document.php', ['headers' => ['X-API-Key' => $this->key]])->getStatusCode());
        $this->assertSame(405, $c->post('/api/export-document.php', ['headers' => ['X-API-Key' => $this->key]])->getStatusCode());

        $id = $this->mkDoc();
        $this->assertSame(403, $this->sess->post('/api/share-document.php', ['json' => ['document_id' => $id]])->getStatusCode());
        $this->assertSame(403, $this->sess->post('/api/revoke-share.php', ['json' => ['document_id' => $id]])->getStatusCode());
        $this->assertSame(403, $this->sess->post('/api/delete-attachment.php', ['json' => ['id' => 1]])->getStatusCode());
        $r = $this->sess->post('/api/upload-attachment.php', ['multipart' => [['name' => 'document_id', 'contents' => (string)$id], ['name' => 'file', 'contents' => $this->png(), 'filename' => 'a.png']]]);
        $this->assertSame(403, $r->getStatusCode());
        $r = $this->upload('', $id, $this->png(), 'a.png', ['X-CSRF-Token' => $this->csrf], $this->sess);
        $this->assertSame(201, $r->getStatusCode(), (string)$r->getBody());
        $aid = $this->j($r)['data']['attachment']['id'];
        $this->assertSame(200, $this->sess->get("/api/get-asset.php?id=$aid")->getStatusCode());
        $r = $this->sess->post('/api/share-document.php', ['json' => ['document_id' => $id], 'headers' => ['X-CSRF-Token' => $this->csrf]]);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame(200, $this->sess->get('/api/export-document.php?format=md&document_id=' . $id)->getStatusCode());
    }

    public function testUploadServeListDeleteAndHeaders(): void
    {
        $id = $this->mkDoc();
        $bytes = $this->png(7, 3);
        $r = $this->upload($this->key, $id, $bytes, 'Diagram.PNG');
        $this->assertSame(201, $r->getStatusCode(), (string)$r->getBody());
        $a = $this->j($r)['data']['attachment'];
        $this->assertSame('image/png', $a['mime_type']);
        $this->assertSame(hash('sha256', $bytes), $a['sha256']);
        $this->assertSame("![Diagram.PNG](/api/get-asset.php?id={$a['id']})", $a['markdown']);
        $this->assertCount(1, glob($this->assetDir . '/*.png'));
        $this->assertSame(0, count(glob($this->assetDir . '/*iagram*') ?: []));

        $g = $this->get($this->key, $a['asset_url']);
        $this->assertSame(200, $g->getStatusCode());
        $this->assertSame($bytes, (string)$g->getBody());
        $this->assertSame('image/png', $g->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $g->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame("default-src 'none'; sandbox", $g->getHeaderLine('Content-Security-Policy'));
        $this->assertStringStartsWith('inline;', $g->getHeaderLine('Content-Disposition'));

        // Any authenticated agent can read it (reader).
        [, $botKey] = $this->agent('reader', 'read_only');
        $this->assertSame(200, $this->get($botKey, $a['asset_url'])->getStatusCode());
        [$s, $l] = $this->call($botKey, 'GET', 'list-attachments', ['document_id' => $id]);
        $this->assertSame(200, $s);
        $this->assertSame([$a['id']], array_column($l['data']['attachments'], 'id'));

        $this->assertSame(404, $this->get($this->key, '/api/get-asset.php?id=99999')->getStatusCode());
        $this->assertSame(404, $this->get($this->key, '/api/get-asset.php')->getStatusCode());
        [$s] = $this->call($this->key, 'GET', 'list-attachments', ['document_id' => 99999]);
        $this->assertSame(404, $s);

        [$s] = $this->call($botKey, 'POST', 'delete-attachment', ['id' => $a['id']]);
        $this->assertSame(403, $s);
        [$s, $d] = $this->call($this->key, 'POST', 'delete-attachment', ['id' => $a['id']]);
        $this->assertSame(200, $s, json_encode($d));
        $this->assertSame([], glob($this->assetDir . '/*'));
        $this->assertSame(404, $this->get($this->key, $a['asset_url'])->getStatusCode());
    }

    public function testRejectsNonImagesOversizeAndMissingFile(): void
    {
        $id = $this->mkDoc();
        foreach (['<script>alert(1)</script>', "%PDF-1.4\n", '<svg xmlns="http://www.w3.org/2000/svg"></svg>'] as $bad) {
            $r = $this->upload($this->key, $id, $bad, 'x.png');
            $this->assertSame(400, $r->getStatusCode());
            $this->assertSame('attachment.invalid_type', $this->j($r)['error_object']['code']);
        }
        $r = $this->client()->post('/api/upload-attachment.php', ['headers' => ['X-API-Key' => $this->key], 'multipart' => [['name' => 'document_id', 'contents' => (string)$id]]]);
        $this->assertSame(400, $r->getStatusCode());
        $this->assertSame('attachment.missing_file', $this->j($r)['error_object']['code']);
        $this->assertSame([], glob($this->assetDir . '/*') ?: []);

        $this->boot(['DOCS_ASSET_MAX_BYTES' => '50']);
        $r = $this->upload($this->key, $id, $this->png(30, 30));
        $this->assertSame(400, $r->getStatusCode());
        $this->assertSame('attachment.too_large', $this->j($r)['error_object']['code']);
    }

    public function testUploadAclAgentsAndFolderOverrides(): void
    {
        $id = $this->mkDoc();
        [$roId, $ro] = $this->agent('ro', 'read_only');
        [$prId, $pr] = $this->agent('pr', 'propose');
        [$fmId, $fm] = $this->agent('fm', 'full_manage');
        $this->assertSame(403, $this->upload($ro, $id, $this->png())->getStatusCode());
        $this->assertSame(403, $this->upload($pr, $id, $this->png())->getStatusCode());
        $r = $this->upload($fm, $id, $this->png());
        $this->assertSame(201, $r->getStatusCode(), (string)$r->getBody());

        [, $f] = $this->call($this->key, 'POST', 'create-folder', ['name' => 'Locked']);
        $folder = $f['data']['folder']['id'];
        $locked = $this->mkDoc('x', $folder);
        $this->policy($fmId, 'read_only', null, $folder);  // deny override
        $this->assertSame(403, $this->upload($fm, $locked, $this->png())->getStatusCode());
        $this->assertSame(201, $this->upload($fm, $id, $this->png())->getStatusCode());
        $this->policy($prId, 'full_manage', null, $folder); // grant override
        $this->assertSame(201, $this->upload($pr, $locked, $this->png())->getStatusCode());
        $this->assertSame(403, $this->upload($pr, $id, $this->png())->getStatusCode());
        $this->assertSame(404, $this->upload($this->key, 99999, $this->png())->getStatusCode());

        [$s] = $this->call($this->key, 'POST', 'delete-document', ['id' => $id]);
        $this->assertSame(200, $s);
        $r = $this->upload($this->key, $id, $this->png());
        $this->assertSame(409, $r->getStatusCode());
        $this->assertSame('document.trashed', $this->j($r)['error_object']['code']);
    }

    public function testExportMarkdownAndDocx(): void
    {
        $body = "# Heading\n\nSome **bold** text.\n\n```mermaid\ngraph TD; A-->B\n```\n\n"
            . 'Euler $e^{i\\pi}=-1$ here.' . "\n\n" . '$$\\sum_i x_i$$' . "\n";
        $id = $this->mkDoc($body);
        $r = $this->get($this->key, "/api/export-document.php?document_id=$id&format=md");
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('text/markdown; charset=utf-8', $r->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="my-doc.md"', $r->getHeaderLine('Content-Disposition'));
        $this->assertSame($body, (string)$r->getBody());

        $att = $this->j($this->upload($this->key, $id, $this->png(10, 10)))['data']['attachment'];
        [$s] = $this->call($this->key, 'POST', 'update-document', ['id' => $id, 'expected_version' => 1, 'body_md' => $body . "\n![pic]({$att['asset_url']})\n"]);
        $this->assertSame(200, $s);
        $r = $this->get($this->key, "/api/export-document.php?document_id=$id&format=docx");
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $r->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="my-doc.docx"', $r->getHeaderLine('Content-Disposition'));
        $files = AttachmentsExportShareTest::unzip((string)$r->getBody());
        $this->assertArrayHasKey('word/document.xml', $files);
        $x = $files['word/document.xml'];
        $this->assertStringContainsString('graph TD; A--&gt;B', $x);
        $this->assertStringContainsString('$e^{i\pi}=-1$', $x);
        $this->assertStringContainsString('$$\sum_i x_i$$', $x);
        $this->assertStringContainsString('<w:drawing>', $x);
        $this->assertArrayHasKey("word/media/image{$att['id']}.png", $files);
        $this->assertNotFalse(simplexml_load_string($x));

        // Readers can export; unknown/invalid/trashed fail cleanly.
        [, $botKey] = $this->agent('reader', 'read_only');
        $this->assertSame(200, $this->get($botKey, "/api/export-document.php?document_id=$id&format=md")->getStatusCode());
        $r = $this->get($this->key, "/api/export-document.php?document_id=$id&format=pdf");
        $this->assertSame(400, $r->getStatusCode());
        $this->assertSame('validation.invalid_format', $this->j($r)['error_object']['code']);
        $this->assertSame(400, $this->get($this->key, "/api/export-document.php?document_id=$id")->getStatusCode());
        $this->assertSame(404, $this->get($this->key, '/api/export-document.php?document_id=99999&format=md')->getStatusCode());
        $this->call($this->key, 'POST', 'delete-document', ['id' => $id]);
        $this->assertSame(409, $this->get($this->key, "/api/export-document.php?document_id=$id&format=docx")->getStatusCode());
    }

    public function testNoImportRouteExists(): void
    {
        foreach (['import-markdown', 'import-document', 'import', 'export-pdf'] as $n) {
            $this->assertSame(404, $this->get($this->key, "/api/$n.php")->getStatusCode(), $n);
        }
        $this->assertSame(404, $this->client()->post('/api/import-markdown.php', ['headers' => ['X-API-Key' => $this->key], 'json' => []])->getStatusCode());
    }

    public function testShareCreateRotateRevokeList(): void
    {
        $id = $this->mkDoc();
        [$s, $a] = $this->call($this->key, 'POST', 'share-document', ['document_id' => $id]);
        $this->assertSame(200, $s, json_encode($a));
        $tok1 = $a['data']['share_token'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $tok1);
        $this->assertSame("/share.php?token=$tok1", $a['data']['share_url']);
        $this->assertNull($a['data']['share_expires_at']);

        [, $b] = $this->call($this->key, 'POST', 'share-document', ['document_id' => $id, 'expires_in_hours' => 24]);
        $tok2 = $b['data']['share_token'];
        $this->assertNotSame($tok1, $tok2);
        $this->assertNotNull($b['data']['share_expires_at']);
        [, $l] = $this->call($this->key, 'GET', 'list-shares');
        $this->assertSame([$tok2], array_column($l['data']['shares'], 'share_token'));
        $this->assertSame(1, $l['meta']['count']);

        $db = new PDO('sqlite:' . $this->dbPath);
        $this->assertSame(0, (int)$db->query("SELECT COUNT(*) FROM documents WHERE share_token = '$tok1'")->fetchColumn());
        $db->exec("UPDATE documents SET share_expires_at = '2001-01-01T00:00:00Z' WHERE id = $id");
        [, $l] = $this->call($this->key, 'GET', 'list-shares');
        $this->assertSame([], $l['data']['shares']);

        [, $c] = $this->call($this->key, 'POST', 'share-document', ['document_id' => $id, 'expires_at' => '2099-01-01T00:00:00Z']);
        $this->assertSame('2099-01-01T00:00:00Z', $c['data']['share_expires_at']);
        [$s, $r] = $this->call($this->key, 'POST', 'revoke-share', ['document_id' => $id]);
        $this->assertSame(200, $s);
        $this->assertTrue($r['data']['revoked']);
        [, $l] = $this->call($this->key, 'GET', 'list-shares');
        $this->assertSame([], $l['data']['shares']);
        $row = $db->query("SELECT share_token, share_expires_at FROM documents WHERE id = $id")->fetch(PDO::FETCH_NUM);
        $this->assertSame([null, null], $row);

        [$s, $e] = $this->call($this->key, 'POST', 'share-document', ['document_id' => $id, 'expires_in_hours' => 0]);
        $this->assertSame(400, $s);
        $this->assertSame(404, $this->call($this->key, 'POST', 'share-document', ['document_id' => 99999])[0]);
        $this->assertSame(404, $this->call($this->key, 'POST', 'revoke-share', ['document_id' => 99999])[0]);
        $this->call($this->key, 'POST', 'delete-document', ['id' => $id]);
        [$s, $e] = $this->call($this->key, 'POST', 'share-document', ['document_id' => $id]);
        $this->assertSame(409, $s);
        $this->assertSame('document.trashed', $e['error_object']['code']);
    }

    public function testAgentShareDeniedByDefaultAllowedAfterPolicy(): void
    {
        $id = $this->mkDoc();
        [$uid, $bot] = $this->agent('sharer', 'full_manage');
        [$s, $e] = $this->call($bot, 'POST', 'share-document', ['document_id' => $id]);
        $this->assertSame(403, $s);
        $this->assertSame('policy.share_denied', $e['error_object']['code']);

        $p = $this->policy($uid, 'full_manage', true);
        $this->assertTrue($p['allow_public_share']);
        $this->assertSame(200, $this->call($bot, 'POST', 'share-document', ['document_id' => $id])[0]);
        // A level-only update keeps the grant.
        $p = $this->policy($uid, 'propose');
        $this->assertTrue($p['allow_public_share']);
        [$s, $g] = $this->call($this->key, 'GET', 'get-agent-policy', ['agent_user_id' => $uid]);
        $this->assertTrue($g['data']['policy']['allow_public_share']);
        $this->assertSame(200, $this->call($bot, 'POST', 'revoke-share', ['document_id' => $id])[0]);
        // read_only never shares, even when the flag is on.
        $this->policy($uid, 'read_only');
        $this->assertSame(403, $this->call($bot, 'POST', 'share-document', ['document_id' => $id])[0]);
        // Folder override with the flag off beats the global grant.
        $this->policy($uid, 'propose', true);
        [, $f] = $this->call($this->key, 'POST', 'create-folder', ['name' => 'NoShare']);
        $folder = $f['data']['folder']['id'];
        $this->policy($uid, 'propose', false, $folder);
        $d2 = $this->mkDoc('x', $folder);
        $this->assertSame(403, $this->call($bot, 'POST', 'share-document', ['document_id' => $d2])[0]);
        $this->assertSame(200, $this->call($bot, 'POST', 'share-document', ['document_id' => $id])[0]);
    }

    public function testPolicyUpsertValidatesNewFields(): void
    {
        [$uid] = $this->agent('pol', 'propose');
        foreach ([['allow_public_share' => 'maybe'], ['max_proposals_per_hour' => 0], ['max_proposals_per_hour' => 'abc'], ['max_proposals_per_hour' => -3]] as $bad) {
            [$s] = $this->call($this->key, 'POST', 'set-agent-policy', ['agent_user_id' => $uid, 'level' => 'propose'] + $bad);
            $this->assertSame(400, $s, json_encode($bad));
        }
        [$s, $b] = $this->call($this->key, 'POST', 'set-agent-policy', ['agent_user_id' => $uid, 'level' => 'propose', 'max_proposals_per_hour' => '7', 'allow_public_share' => 'true']);
        $this->assertSame(200, $s);
        $this->assertSame(7, $b['data']['policy']['max_proposals_per_hour']);
        $this->assertTrue($b['data']['policy']['allow_public_share']);
        [, $b] = $this->call($this->key, 'POST', 'set-agent-policy', ['agent_user_id' => $uid, 'level' => 'full_manage']);
        $this->assertSame(7, $b['data']['policy']['max_proposals_per_hour']);
        $this->assertTrue($b['data']['policy']['allow_public_share']);
    }

    public function testRateLimits429WithRetryAfter(): void
    {
        $this->boot(['DOCS_RATE_LIMIT_UPLOAD' => '2', 'DOCS_RATE_LIMIT_EXPORT' => '2', 'DOCS_RATE_LIMIT_SHARE' => '2']);
        $id = $this->mkDoc();
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(201, $this->upload($this->key, $id, $this->png())->getStatusCode());
        }
        $r = $this->upload($this->key, $id, $this->png());
        $this->assertSame(429, $r->getStatusCode());
        $this->assertSame('rate_limit.exceeded', $this->j($r)['error_object']['code']);
        $this->assertGreaterThan(0, (int)$r->getHeaderLine('Retry-After'));
        $this->assertCount(2, glob($this->assetDir . '/*'));

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(200, $this->get($this->key, "/api/export-document.php?document_id=$id&format=md")->getStatusCode());
        }
        $r = $this->get($this->key, "/api/export-document.php?document_id=$id&format=md");
        $this->assertSame(429, $r->getStatusCode());
        $this->assertNotSame('', $r->getHeaderLine('Retry-After'));

        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(200, $this->call($this->key, 'POST', 'share-document', ['document_id' => $id])[0]);
        }
        $this->assertSame(429, $this->call($this->key, 'POST', 'share-document', ['document_id' => $id])[0]);
        // Limits are per user: another account is unaffected.
        [, $bot] = $this->agent('other', 'full_manage');
        $this->assertSame(201, $this->upload($bot, $id, $this->png())->getStatusCode());
    }
}
