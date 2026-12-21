<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

/** Public read-only share page (/share.php) — VISUAL-SPEC §11.2. */
final class SharePageTest extends TestCase
{
    private const UNAVAILABLE = "This link isn&#039;t available. It may have expired or been turned off.";

    private PDO $db;
    private array $human;
    private array $doc;
    private int $folderId;
    private string $assetDir;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/sharing.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->assetDir = $this->tmpDir . '/assets';
        $GLOBALS['__docs_asset_dir'] = $this->assetDir;
        $this->folderId = docsEnsureUnfiledFolder($this->db)['id'];
        $this->human = docsGetUserById(docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'], $this->db);
        $this->doc = docsCreateDocument(['title' => 'Launch Plan', 'body_md' => "# Intro\n\nHello **world**.", 'folder_id' => $this->folderId], $this->human['id'], $this->db);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->assetDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->assetDir);
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_asset_dir'], $GLOBALS['__docs_rate_limits']);
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function share(?int $docId = null, array $opts = []): string
    {
        return docsEnableShare($this->db, $this->human, $docId ?? $this->doc['id'], $opts)['share_token'];
    }

    private function setBody(string $md, ?int $docId = null): void
    {
        $id = $docId ?? $this->doc['id'];
        docsUpdateDocument($id, ['body_md' => $md, 'expected_version' => docsGetDocument($id, true, $this->db)['version']], $this->human['id'], $this->db);
    }

    private function png(): string
    {
        $im = imagecreatetruecolor(4, 3);
        ob_start();
        imagepng($im);
        return (string)ob_get_clean();
    }

    private function upload(?int $docId = null): array
    {
        $p = $this->tmpDir . '/up-' . bin2hex(random_bytes(4));
        $bytes = $this->png();
        file_put_contents($p, $bytes);
        return docsUploadAttachment($this->db, $this->human, $docId ?? $this->doc['id'], ['tmp_name' => $p, 'name' => 'pic.png', 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]);
    }

    /** @return array{status:int,headers:array<string,string>,body:string,file:?string} */
    private function get(array $query, string $method = 'GET', string $ip = '203.0.113.7'): array
    {
        return docsShareHandleRequest($this->db, $query, $method, $ip);
    }

    private function assertUnavailable(array $res, string $msg = ''): void
    {
        $this->assertSame(404, $res['status'], $msg);
        $this->assertNull($res['file'], $msg);
        $this->assertSame('text/html; charset=utf-8', $res['headers']['Content-Type'], $msg);
        $this->assertSame(docsShareUnavailableHtml(DOCS_SHARE_DEFAULT_ACCENT), $res['body'], $msg);
        $this->assertStringContainsString(self::UNAVAILABLE, $res['body'], $msg);
        $this->assertCommonHeaders($res);
    }

    private function assertCommonHeaders(array $res): void
    {
        $h = $res['headers'];
        $this->assertSame('noindex, nofollow', $h['X-Robots-Tag']);
        $this->assertSame('no-referrer', $h['Referrer-Policy']);
        $this->assertSame('private, no-store', $h['Cache-Control']);
        $this->assertSame('nosniff', $h['X-Content-Type-Options']);
        $this->assertStringContainsString("default-src 'none'", $h['Content-Security-Policy']);
        $this->assertDoesNotMatchRegularExpression('#https?://|\*#', $h['Content-Security-Policy'], 'no third-party origins');
        $this->assertStringNotContainsString("'unsafe-eval'", $h['Content-Security-Policy']);
    }

    // ------------------------------------------------------------ token resolution

    public function testLiveTokenRendersCurrentVersion(): void
    {
        $tok = $this->share();
        $res = $this->get(['token' => $tok]);
        $this->assertSame(200, $res['status']);
        $this->assertCommonHeaders($res);
        $html = $res['body'];
        $this->assertStringStartsWith("<!doctype html>\n<html lang=\"en\" data-bs-theme=\"light\" style=\"--share-accent:#0047ff\">\n", $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringContainsString('<h1 class="share-title">Launch Plan</h1>', $html);
        $this->assertMatchesRegularExpression('#<p class="share-updated"><time datetime="[^"]+">Updated [A-Z][a-z]+ \d{1,2}, \d{4}</time></p>#', $html);
        $this->assertStringContainsString('<strong>world</strong>', $html);
        $this->assertStringContainsString('<a class="share-download" href="/share.php?token=' . $tok . '&amp;format=md" download>Download .md</a>', $html);
        $this->assertStringContainsString('<span class="share-credit">Shared with Sanctum Docs</span>', $html);

        // Current version always: edits show immediately; no version numbers.
        $this->setBody("# Intro\n\nSecond draft.");
        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringContainsString('Second draft.', $html);
        $this->assertStringNotContainsString('Hello', $html);
        $this->assertDoesNotMatchRegularExpression('/\bv(ersion)?\s*\d/i', strip_tags($html));

        // HEAD is allowed.
        $this->assertSame(200, $this->get(['token' => $tok], 'HEAD')['status']);
    }

    public function testPageIsNeutralWithoutSkinChromeOrPeople(): void
    {
        require_once __DIR__ . '/../../../public/includes/comments.php';
        docsCreateComment($this->doc['id'], 'SECRET-COMMENT', $this->human['id'], $this->db);
        $tok = $this->share();
        $html = $this->get(['token' => $tok])['body'];
        foreach (['data-skin', 'skin-', 'companion', 'doc-rail', 'doc-drawer', '<nav', '/admin/', 'SECRET-COMMENT', 'alice', 'Agent', 'fonts.googleapis', 'cdn', 'http://', 'https://', '<script>'] as $needle) {
            $this->assertStringNotContainsString($needle, $html, "share page must not contain $needle");
        }
        // Stylesheets: vendored Bootstrap + assets/share.css only (KaTeX only when math is present).
        preg_match_all('#<link rel="stylesheet" href="([^"]+)">#', $html, $m);
        $this->assertSame(['/assets/vendor/bootstrap/5.3.3/bootstrap.min.css', '/assets/share.css?v=' . DOCS_SHARE_ASSET_VERSION], $m[1]);
        $this->assertStringNotContainsString('<script', $html, 'no JS needed without math or diagrams');
    }

    public function testIdenticalNotFoundForEveryUnavailableToken(): void
    {
        $tok = $this->share();
        $this->assertUnavailable($this->get([]), 'missing');
        $this->assertUnavailable($this->get(['token' => '']), 'empty');
        $this->assertUnavailable($this->get(['token' => str_repeat('a', 32)]), 'unknown');
        $this->assertUnavailable($this->get(['token' => 'bad token!']), 'malformed');
        $this->assertUnavailable($this->get(['token' => ['x']]), 'array');
        $this->assertUnavailable($this->get(['token' => strtoupper($tok)]), 'case-changed');
        $this->assertUnavailable($this->get(['token' => $tok, 'format' => 'docx']), 'unknown format');

        // Expired.
        $this->db->prepare('UPDATE documents SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2000-01-01T00:00:00Z', ':id' => $this->doc['id']]);
        $this->assertUnavailable($this->get(['token' => $tok]), 'expired');
        $this->assertUnavailable($this->get(['token' => $tok, 'format' => 'md']), 'expired md');

        // Turned off.
        $tok2 = $this->share();
        $this->assertSame(200, $this->get(['token' => $tok2])['status']);
        $this->assertUnavailable($this->get(['token' => $tok]), 'rotated-away token');
        docsRevokeShare($this->db, $this->human, $this->doc['id']);
        $this->assertUnavailable($this->get(['token' => $tok2]), 'revoked');

        // Trashed.
        $tok3 = $this->share();
        docsTrashDocument($this->doc['id'], $this->db, $this->human['id']);
        $this->assertNull(docsResolveShareToken($this->db, $tok3));
        $this->assertUnavailable($this->get(['token' => $tok3]), 'trashed');
    }

    public function testFutureExpiryStillLive(): void
    {
        $tok = $this->share(null, ['expires_in_hours' => 24]);
        $this->assertSame((int)$this->doc['id'], (int)docsResolveShareToken($this->db, $tok)['id']);
        $this->assertSame(200, $this->get(['token' => $tok])['status']);
    }

    // ------------------------------------------------------------ raw download

    public function testFormatMdDownloadsCurrentBody(): void
    {
        $md = "# Intro\n\n<script>alert(1)</script>\n\n- a\n";
        $this->setBody($md);
        $tok = $this->share();
        $res = $this->get(['token' => $tok, 'format' => 'MD']);
        $this->assertSame(200, $res['status']);
        $this->assertCommonHeaders($res);
        $this->assertSame('text/markdown; charset=utf-8', $res['headers']['Content-Type']);
        $this->assertSame('attachment; filename="launch-plan.md"', $res['headers']['Content-Disposition']);
        $this->assertSame($md, $res['body']);
        $this->assertSame((string)strlen($md), $res['headers']['Content-Length']);
        $this->assertNull($res['file']);
    }

    public function testFileNameFallbacks(): void
    {
        $this->assertSame('document.md', docsShareFileName(['slug' => '']));
        $this->assertSame('document.md', docsShareFileName(['slug' => '///']));
        $this->assertSame('a-b.md', docsShareFileName(['slug' => 'a b']));
    }

    // ------------------------------------------------------------ assets

    public function testReferencedAssetServedOnlyWhenBodyReferencesIt(): void
    {
        $a = $this->upload();
        $b = $this->upload();
        $this->setBody("# Pics\n\n![one](/api/get-asset.php?id={$a['id']})\n");
        $tok = $this->share();

        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringContainsString('<img src="/share.php?token=' . $tok . '&amp;asset=' . $a['id'] . '" alt="one"', $html);
        $this->assertStringNotContainsString('get-asset', $html);

        $res = $this->get(['token' => $tok, 'asset' => (string)$a['id']]);
        $this->assertSame(200, $res['status']);
        $this->assertSame('image/png', $res['headers']['Content-Type']);
        $this->assertSame("default-src 'none'; sandbox", $res['headers']['Content-Security-Policy']);
        $this->assertSame('private, no-store', $res['headers']['Cache-Control']);
        $this->assertSame('noindex, nofollow', $res['headers']['X-Robots-Tag']);
        $this->assertSame('no-referrer', $res['headers']['Referrer-Policy']);
        $this->assertSame('inline; filename="pic.png"', $res['headers']['Content-Disposition']);
        $this->assertSame($this->png(), file_get_contents((string)$res['file']));
        $this->assertSame((string)filesize((string)$res['file']), $res['headers']['Content-Length']);

        // Same document, but the current body does not reference it.
        $this->assertUnavailable($this->get(['token' => $tok, 'asset' => (string)$b['id']]), 'unreferenced');
        // Malformed / missing ids.
        foreach (['', '0', '-1', 'abc', '1e3', '999999'] as $bad) {
            $this->assertUnavailable($this->get(['token' => $tok, 'asset' => $bad]), "asset=$bad");
        }
        $this->assertUnavailable($this->get(['token' => $tok, 'asset' => ['1']]), 'array asset');
        // A bad token never serves the asset.
        $this->assertUnavailable($this->get(['token' => str_repeat('b', 32), 'asset' => (string)$a['id']]), 'bad token asset');

        // Reference removed from the current body -> no longer served.
        $this->setBody('# Pics');
        $this->assertUnavailable($this->get(['token' => $tok, 'asset' => (string)$a['id']]), 'reference removed');

        // Share-form references also count.
        $this->setBody("![x](/share.php?token=whatever&asset={$b['id']})");
        $this->assertSame(200, $this->get(['token' => $tok, 'asset' => (string)$b['id']])['status']);
    }

    public function testOtherDocumentsAttachmentsNeverLeak(): void
    {
        $other = docsCreateDocument(['title' => 'Private', 'body_md' => 'x', 'folder_id' => $this->folderId], $this->human['id'], $this->db);
        $foreign = $this->upload($other['id']);
        // The shared body names the other document's attachment: still denied.
        $this->setBody("![steal](/api/get-asset.php?id={$foreign['id']})");
        $tok = $this->share();
        $this->assertUnavailable($this->get(['token' => $tok, 'asset' => (string)$foreign['id']]), 'foreign attachment');
    }

    public function testMissingStoredFileIs404(): void
    {
        $a = $this->upload();
        $this->setBody("![one](/api/get-asset.php?id={$a['id']})");
        $tok = $this->share();
        foreach (glob($this->assetDir . '/*') ?: [] as $f) {
            unlink($f);
        }
        $this->assertUnavailable($this->get(['token' => $tok, 'asset' => (string)$a['id']]));
    }

    public function testReferencedAttachmentIdParsing(): void
    {
        $md = "![a](/api/get-asset.php?id=3) ![b](/api/get-asset.php?id=3) [c](/api/get-asset.php?id=12#x)\n"
            . "![d](/share.php?token=abc_DEF-1&asset=7) ![e](/share.php?token=t&amp;asset=8) /api/get-asset.php?id=0";
        $this->assertSame([3, 7, 8, 12], docsShareReferencedAttachmentIds($md));
        $this->assertSame([], docsShareReferencedAttachmentIds('no refs /api/get-asset.php?id=x'));
    }

    // ------------------------------------------------------------ rendering

    public function testXssIsEscaped(): void
    {
        $this->db->prepare('UPDATE documents SET title = :t WHERE id = :id')->execute([':t' => '<script>alert("t")</script>', ':id' => $this->doc['id']]);
        $this->setBody(implode("\n\n", [
            '<script>alert(1)</script>',
            '[click](javascript:alert(2))',
            '<img src=x onerror="alert(3)">',
            '<a href="javascript:alert(4)">raw</a>',
            '![i](javascript:alert(5))',
            '[e](&#106;avascript:alert(6))',
            '## <iframe src="//evil"></iframe>',
            "```mermaid\ngraph TD; A[\"<img src=x onerror=alert(7)>\"]\n```",
            '$\\href{javascript:alert(8)}{x}$',
        ]));
        $tok = $this->share();
        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringContainsString('<title>&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt;</title>', $html);
        $this->assertStringContainsString('<h1 class="share-title">&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt;</h1>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=&quot;alert(3)&quot;&gt;', $html);
        $this->assertStringContainsString('&lt;iframe', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertDoesNotMatchRegularExpression('/<[a-z]+[^>]*\son[a-z]+=/i', $html, 'no inline event handlers');
        $this->assertDoesNotMatchRegularExpression('/(href|src)="\s*javascript:/i', $html, 'no javascript: URLs');
        $this->assertStringContainsString('click', $html);
    }

    public function testContentsAppearsOnlyWithThreeOrMoreHeadings(): void
    {
        $tok = $this->share();
        $this->setBody("# One\n\n## Two\n");
        $this->assertStringNotContainsString('<details', $this->get(['token' => $tok])['body']);

        $this->setBody("## One\n\n### Two & more\n\n## Three\n\ntext");
        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringContainsString('<details class="share-toc"><summary>Contents</summary><ol>', $html);
        $this->assertStringContainsString('<li class="share-toc-l1"><a href="#one">One</a></li>', $html);
        $this->assertStringContainsString('<li class="share-toc-l2"><a href="#two-more">Two &amp; more</a></li>', $html);
        $this->assertStringContainsString('<h3 id="two-more">', $html);
        // Order: title, Updated, Contents, document, footer.
        $positions = array_map(static fn(string $n): int => (int)strpos($html, $n), ['share-title', 'share-updated', 'share-toc', 'share-prose', 'share-footer']);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    public function testMermaidAndMathLoadVendoredAssetsAndKeepSource(): void
    {
        $this->setBody("Inline \$E=mc^2\$ math.\n\n\$\$\n\\int_0^1 x\\,dx\n\$\$\n\n```mermaid\ngraph TD; A-->B\n```\n");
        $tok = $this->share();
        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringContainsString('<span class="doc-math">E=mc^2</span>', $html);
        $this->assertStringContainsString('<div class="doc-math-display">\int_0^1 x\,dx</div>', $html);
        $this->assertStringContainsString('<div class="doc-mermaid" data-diagram="mermaid"><pre class="doc-mermaid-src"><code>graph TD; A--&gt;B</code></pre></div>', $html);
        $this->assertStringContainsString('<link rel="stylesheet" href="/assets/vendor/katex/0.19.1/katex.min.css">', $html);
        $this->assertStringContainsString('<script src="/assets/vendor/katex/0.19.1/katex.min.js" defer></script>', $html);
        $this->assertStringContainsString('<script src="/assets/vendor/mermaid/13.0.0/mermaid.min.js" defer></script>', $html);
        $this->assertStringContainsString('<script src="/assets/js/share.js?v=' . DOCS_SHARE_ASSET_VERSION . '" defer></script>', $html);
        // Every script / stylesheet is same-origin and present on disk.
        preg_match_all('#(?:src|href)="(/assets/[^"?]+)#', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $path) {
            $this->assertFileExists(__DIR__ . '/../../../public' . $path);
        }
        // Mermaid alone (no math) skips KaTeX.
        $this->setBody("```mermaid\ngraph TD; A-->B\n```");
        $html = $this->get(['token' => $tok])['body'];
        $this->assertStringNotContainsString('katex', $html);
        $this->assertStringContainsString('mermaid.min.js', $html);
    }

    public function testVendoredFilesAndStylesheetContract(): void
    {
        $pub = __DIR__ . '/../../../public';
        foreach (DOCS_SHARE_VENDOR as $path) {
            $this->assertFileExists($pub . $path);
        }
        $katexCss = (string)file_get_contents($pub . DOCS_SHARE_VENDOR['katex_css']);
        preg_match_all('#url\((fonts/[^)]+\.woff2)\)#', $katexCss, $m);
        $this->assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $font) {
            $this->assertFileExists($pub . '/assets/vendor/katex/0.19.1/' . $font);
        }
        $css = (string)file_get_contents($pub . '/assets/share.css');
        foreach ([
            '--share-accent: #0047ff', '--share-bg: #f6f7f9', '--share-surface: #ffffff', '--share-text: #111418',
            '--share-muted: #5b6470', '--share-border: #e3e6ea', '--share-code-bg: #f3f4f6', '--share-radius: 12px',
            'max-width: 72ch', 'padding: var(--share-pad)', '--share-pad: clamp(20px, 5vw, 56px)',
            'font-size: 1.0625rem', 'line-height: 1.7', '@media print', 'margin: 2cm', 'font-size: 11pt', 'line-height: 1.5',
            'a[href^="http"]::after', '.share-prose .doc-mermaid,', '.share-prose .katex-display {', 'break-inside: avoid',
        ] as $needle) {
            $this->assertStringContainsString($needle, $css, $needle);
        }
        $this->assertDoesNotMatchRegularExpression('#@import|@font-face|https?://#', $css, 'no web fonts or remote CSS');
        $js = (string)file_get_contents($pub . '/assets/js/share.js');
        $this->assertStringContainsString("theme: 'neutral', securityLevel: 'strict'", $js);
        $this->assertStringContainsString("'Diagram error: '", $js);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js);
    }

    // ------------------------------------------------------------ accent

    public function testAccentFromSettingsValidatedForContrast(): void
    {
        $tok = $this->share();
        docsSetSetting('share_accent', '#1A5C2E', $this->db);
        $this->assertStringContainsString('style="--share-accent:#1a5c2e"', $this->get(['token' => $tok])['body']);
        docsSetSetting('share_accent', '#ffcc00', $this->db); // 1.6:1 on white
        $this->assertStringContainsString('style="--share-accent:#0047ff"', $this->get(['token' => $tok])['body']);
        docsSetSetting('share_accent', 'red;background:url(x)', $this->db);
        $this->assertSame('#0047ff', docsShareAccent($this->db));
        docsSetSetting('share_accent', '#000', $this->db);
        $this->assertSame('#000000', docsShareAccent($this->db));
        // The 404 page uses the same accent for every case, so bodies stay identical.
        $a = $this->get(['token' => str_repeat('c', 32)])['body'];
        $this->assertStringContainsString('--share-accent:#000000', $a);

        $this->assertEqualsWithDelta(21.0, docsContrastRatio('#000000', '#ffffff'), 0.01);
        $this->assertEqualsWithDelta(1.0, docsContrastRatio('#777777', '#777777'), 0.0001);
        $this->assertGreaterThanOrEqual(4.5, docsContrastRatio('#0047ff', '#ffffff'));
        $this->assertNull(docsNormalizeShareAccent(null));
        $this->assertNull(docsNormalizeShareAccent('#12345'));
        $this->assertNull(docsNormalizeShareAccent('#767676ff'));
        $this->assertSame('#767676', docsNormalizeShareAccent(' #767676 ')); // 4.54:1
        $this->assertNull(docsNormalizeShareAccent('#777777')); // 4.48:1

        $bare = new PDO('sqlite::memory:');
        $bare->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->assertSame('#0047ff', docsShareAccent($bare), 'settings failure falls back to default');
    }

    // ------------------------------------------------------------ errors, limits, methods

    public function testRateLimitsPerIpReturn429WithRetryAfter(): void
    {
        $tok = $this->share();
        $GLOBALS['__docs_rate_limits'] = ['share_html' => 2, 'share_asset' => 1];
        $this->assertSame(200, $this->get(['token' => $tok])['status']);
        $this->assertSame(404, $this->get(['token' => 'nope-nope-nope-nope'])['status']);
        $res = $this->get(['token' => $tok]);
        $this->assertSame(429, $res['status']);
        $this->assertGreaterThanOrEqual(1, (int)$res['headers']['Retry-After']);
        $this->assertLessThanOrEqual(60, (int)$res['headers']['Retry-After']);
        $this->assertStringContainsString('Too many requests', $res['body']);
        $this->assertCommonHeaders($res);
        // Separate IP, separate bucket.
        $this->assertSame(200, $this->get(['token' => $tok], 'GET', '198.51.100.1')['status']);
        // Assets have their own bucket.
        $this->assertSame(404, $this->get(['token' => $tok, 'asset' => '1'])['status']);
        $this->assertSame(429, $this->get(['token' => $tok, 'asset' => '1'])['status']);
        // Empty IP still gets a bucket.
        $this->assertSame(200, $this->get(['token' => $tok], 'GET', '')['status']);

        $this->assertSame(DOCS_SHARE_HTML_RATE, 120);
        $this->assertSame(DOCS_SHARE_ASSET_RATE, 300);
    }

    public function testMethodAndOutageResponses(): void
    {
        $tok = $this->share();
        $res = $this->get(['token' => $tok], 'POST');
        $this->assertSame(405, $res['status']);
        $this->assertSame('GET, HEAD', $res['headers']['Allow']);
        $this->assertCommonHeaders($res);

        $res = docsShareHandleRequest(null, ['token' => $tok], 'GET', '1.2.3.4');
        $this->assertSame(503, $res['status']);
        $this->assertStringContainsString('Temporarily unavailable', $res['body']);
        $this->assertCommonHeaders($res);

        $bare = new PDO('sqlite::memory:'); // no schema: token lookup throws
        $bare->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $res = docsShareHandleRequest($bare, ['token' => $tok], 'GET', '1.2.3.4');
        $this->assertSame(503, $res['status']);
    }

    public function testHelpers(): void
    {
        $this->assertSame('', docsShareHumanDate(null));
        $this->assertSame('', docsShareHumanDate(' '));
        $this->assertSame('', docsShareHumanDate('not a date at all'));
        $this->assertSame('December 18, 2026', docsShareHumanDate('2026-12-18T23:59:00Z'));
        $this->assertFalse(docsShareTokenLooksValid('short'));
        $this->assertTrue(docsShareTokenLooksValid(bin2hex(random_bytes(16))));

        // Untitled doc and unparsable updated_at.
        $row = ['id' => 1, 'title' => '  ', 'body_md' => '', 'updated_at' => 'garbage', 'slug' => 'x'];
        $html = docsSharePageHtml($row, 'tok_tok_tok_tok_tok', DOCS_SHARE_DEFAULT_ACCENT);
        $this->assertStringContainsString('<h1 class="share-title">Untitled</h1>', $html);
        $this->assertStringNotContainsString('share-updated', $html);
    }
}
