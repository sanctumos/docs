<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Integration;

use GuzzleHttp\Client;
use PDO;
use Psr\Http\Message\ResponseInterface;
use SanctumDocs\Tests\TestCase;
use Symfony\Component\Process\Process;

/** /share.php over real HTTP (php -S): headers, identical 404s, raw download, scoped assets, rate limit. */
final class SharePageHttpTest extends TestCase
{
    private const UNAVAILABLE = "This link isn&#039;t available. It may have expired or been turned off.";

    private ?Process $server = null;
    private string $base = '';
    private string $dbPath = '';
    private string $assetDir = '';
    private PDO $db;
    private array $human;
    private int $folderId;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/sharing.php';
        $this->dbPath = $this->tmpDir . '/share.db';
        $this->assetDir = $this->tmpDir . '/assets';
        $GLOBALS['__docs_asset_dir'] = $this->assetDir;
        $this->db = docsOpenDb($this->dbPath);
        $this->folderId = docsEnsureUnfiledFolder($this->db)['id'];
        $this->human = docsGetUserById(docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'], $this->db);
        $this->boot([]);
    }

    private function boot(array $env): void
    {
        $this->stop();
        [$this->server, $this->base] = $this->startPublicPhpServer($env + ['DOCS_DB_PATH' => $this->dbPath, 'DOCS_ASSET_STORAGE_DIR' => $this->assetDir]);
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
        unset($GLOBALS['__docs_asset_dir']);
        foreach (glob($this->assetDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->assetDir);
        foreach (['-wal', '-shm'] as $sfx) {
            @unlink($this->dbPath . $sfx);
        }
        parent::tearDown();
    }

    private function http(): Client
    {
        return new Client(['base_uri' => $this->base, 'http_errors' => false, 'timeout' => 10, 'allow_redirects' => false]);
    }

    private function get(string $path): ResponseInterface
    {
        return $this->http()->get($path);
    }

    private function doc(string $title, string $body): array
    {
        return docsCreateDocument(['title' => $title, 'body_md' => $body, 'folder_id' => $this->folderId], $this->human['id'], $this->db);
    }

    private function share(int $docId): string
    {
        return docsEnableShare($this->db, $this->human, $docId)['share_token'];
    }

    private function upload(int $docId): array
    {
        $im = imagecreatetruecolor(8, 6);
        ob_start();
        imagepng($im);
        $bytes = (string)ob_get_clean();
        $p = $this->tmpDir . '/up-' . bin2hex(random_bytes(4));
        file_put_contents($p, $bytes);
        return docsUploadAttachment($this->db, $this->human, $docId, ['tmp_name' => $p, 'name' => 'chart.png', 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]);
    }

    private function assertShareHeaders(ResponseInterface $r): void
    {
        $this->assertSame('noindex, nofollow', $r->getHeaderLine('X-Robots-Tag'));
        $this->assertSame('no-referrer', $r->getHeaderLine('Referrer-Policy'));
        $this->assertSame('private, no-store', $r->getHeaderLine('Cache-Control'));
        $this->assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        $csp = $r->getHeaderLine('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertDoesNotMatchRegularExpression('#https?://|\*#', $csp);
    }

    public function testLiveSharePageOverHttp(): void
    {
        $doc = $this->doc('Field Guide', "# Overview\n\n- one\n- two\n\nInline \$a^2+b^2\$.\n\n```mermaid\ngraph TD; A-->B\n```\n");
        $tok = $this->share($doc['id']);
        $r = $this->get('/share.php?token=' . $tok);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $r->getHeaderLine('Content-Type'));
        $this->assertShareHeaders($r);
        $html = (string)$r->getBody();
        $this->assertStringContainsString('<html lang="en" data-bs-theme="light" style="--share-accent:#0047ff">', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringContainsString('<h1 class="share-title">Field Guide</h1>', $html);
        $this->assertStringContainsString('Download .md', $html);
        $this->assertStringContainsString('Shared with Sanctum Docs', $html);
        $this->assertStringNotContainsString('data-skin', $html);
        $this->assertStringNotContainsString('/admin/', $html);

        // Every referenced same-origin asset is served by the docroot.
        preg_match_all('#(?:src|href)="(/assets/[^"]+)"#', $html, $m);
        $this->assertCount(6, $m[1]); // bootstrap, share.css, katex css, katex js, mermaid js, share.js
        foreach ($m[1] as $path) {
            $this->assertSame(200, $this->get($path)->getStatusCode(), $path);
        }
        $this->assertStringContainsString('/assets/js/share.js', $html);
        $this->assertSame(200, $this->get('/assets/js/share.js?v=1')->getStatusCode());
        $this->assertSame(200, $this->get('/assets/vendor/katex/0.19.1/fonts/KaTeX_Main-Regular.woff2')->getStatusCode());

        // HEAD works; POST does not.
        $this->assertSame(200, $this->http()->head('/share.php?token=' . $tok)->getStatusCode());
        $post = $this->http()->post('/share.php?token=' . $tok);
        $this->assertSame(405, $post->getStatusCode());
        $this->assertShareHeaders($post);
    }

    public function testIdenticalNotFoundAcrossUnknownExpiredRevokedTrashed(): void
    {
        $expired = $this->doc('Expired', 'x');
        $tokExpired = $this->share($expired['id']);
        $this->db->prepare('UPDATE documents SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2001-01-01T00:00:00Z', ':id' => $expired['id']]);
        $revoked = $this->doc('Revoked', 'x');
        $tokRevoked = $this->share($revoked['id']);
        docsRevokeShare($this->db, $this->human, $revoked['id']);
        $trashed = $this->doc('Trashed', 'x');
        $tokTrashed = $this->share($trashed['id']);
        docsTrashDocument($trashed['id'], $this->db, $this->human['id']);

        $bodies = [];
        foreach (['unknown' => str_repeat('f', 32), 'malformed' => '<x>', 'expired' => $tokExpired, 'revoked' => $tokRevoked, 'trashed' => $tokTrashed] as $case => $tok) {
            $r = $this->get('/share.php?token=' . rawurlencode($tok));
            $this->assertSame(404, $r->getStatusCode(), $case);
            $this->assertShareHeaders($r);
            $bodies[$case] = (string)$r->getBody();
            $this->assertStringContainsString(self::UNAVAILABLE, $bodies[$case]);
            $md = $this->get('/share.php?token=' . rawurlencode($tok) . '&format=md');
            $this->assertSame(404, $md->getStatusCode(), "$case md");
            $this->assertSame($bodies[$case], (string)$md->getBody());
        }
        $this->assertCount(1, array_unique($bodies), 'all unavailable bodies identical');
        $this->assertSame(404, $this->get('/share.php')->getStatusCode());
        $this->assertSame($bodies['unknown'], (string)$this->get('/share.php')->getBody());
    }

    public function testRawMarkdownDownload(): void
    {
        $md = "# Notes\n\n<script>alert(1)</script>\n\nÜnïcode ✓\n";
        $doc = $this->doc('Release Notes', $md);
        $tok = $this->share($doc['id']);
        $r = $this->get('/share.php?token=' . $tok . '&format=md');
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('text/markdown; charset=utf-8', $r->getHeaderLine('Content-Type'));
        $this->assertSame('attachment; filename="release-notes.md"', $r->getHeaderLine('Content-Disposition'));
        $this->assertShareHeaders($r);
        $this->assertSame($md, (string)$r->getBody());
    }

    public function testAssetsScopedToReferencedAttachments(): void
    {
        $doc = $this->doc('Pics', 'x');
        $ref = $this->upload($doc['id']);
        $unref = $this->upload($doc['id']);
        $other = $this->doc('Other', 'y');
        $foreign = $this->upload($other['id']);
        docsUpdateDocument($doc['id'], [
            'body_md' => "![chart](/api/get-asset.php?id={$ref['id']})\n\n![steal](/api/get-asset.php?id={$foreign['id']})",
            'expected_version' => 1,
        ], $this->human['id'], $this->db);
        $tok = $this->share($doc['id']);

        $html = (string)$this->get('/share.php?token=' . $tok)->getBody();
        $this->assertStringContainsString('src="/share.php?token=' . $tok . '&amp;asset=' . $ref['id'] . '"', $html);

        $r = $this->get("/share.php?token=$tok&asset={$ref['id']}");
        $this->assertSame(200, $r->getStatusCode());
        $this->assertSame('image/png', $r->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith("\x89PNG", (string)$r->getBody());
        $this->assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('private, no-store', $r->getHeaderLine('Cache-Control'));
        $this->assertSame('noindex, nofollow', $r->getHeaderLine('X-Robots-Tag'));

        $notFound = (string)$this->get('/share.php?token=' . str_repeat('e', 32))->getBody();
        foreach ([$unref['id'], $foreign['id'], 999] as $id) {
            $d = $this->get("/share.php?token=$tok&asset=$id");
            $this->assertSame(404, $d->getStatusCode(), "asset $id");
            $this->assertSame($notFound, (string)$d->getBody());
        }
        $this->assertSame(404, $this->get('/share.php?token=' . str_repeat('e', 32) . "&asset={$ref['id']}")->getStatusCode());

        // get-asset stays authenticated-only, token or not.
        $this->assertSame(401, $this->get("/api/get-asset.php?id={$ref['id']}")->getStatusCode());
        $this->assertSame(401, $this->get("/api/get-asset.php?id={$ref['id']}&token=$tok")->getStatusCode());
    }

    public function testAnonymousRateLimitReturns429(): void
    {
        $doc = $this->doc('Limited', 'x');
        $tok = $this->share($doc['id']);
        $this->boot(['DOCS_RATE_LIMIT_SHARE_HTML' => '3', 'DOCS_RATE_LIMIT_SHARE_ASSET' => '2']);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $this->get('/share.php?token=' . $tok)->getStatusCode());
        }
        $r = $this->get('/share.php?token=' . $tok);
        $this->assertSame(429, $r->getStatusCode());
        $this->assertGreaterThanOrEqual(1, (int)$r->getHeaderLine('Retry-After'));
        $this->assertShareHeaders($r);
        // Asset bucket is separate.
        $this->assertSame(404, $this->get("/share.php?token=$tok&asset=1")->getStatusCode());
        $this->assertSame(404, $this->get("/share.php?token=$tok&asset=1")->getStatusCode());
        $this->assertSame(429, $this->get("/share.php?token=$tok&asset=1")->getStatusCode());
    }
}
