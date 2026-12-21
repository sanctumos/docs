<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class AttachmentsExportShareTest extends TestCase
{
    private PDO $db;
    private array $human;
    private array $agent;
    private array $doc;
    private int $folderId;
    private string $assetDir;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['__docs_test_mode'] = true;
        require_once __DIR__ . '/../../../public/includes/export.php';
        require_once __DIR__ . '/../../../public/includes/sharing.php';
        require_once __DIR__ . '/../../../public/includes/rate_limit.php';
        $this->db = $this->memDb();
        $GLOBALS['__docs_db'] = $this->db;
        $this->assetDir = $this->tmpDir . '/assets';
        $GLOBALS['__docs_asset_dir'] = $this->assetDir;
        $this->folderId = docsEnsureUnfiledFolder($this->db)['id'];
        $this->human = docsGetUserById(docsCreateUser(['username' => 'alice', 'email' => 'a@example.com', 'password' => 'password-123'], $this->db)['id'], $this->db);
        $this->agent = docsGetUserById(docsCreateUser(['username' => 'bot', 'email' => 'b@example.com', 'password' => 'password-123', 'account_type' => 'agent'], $this->db)['id'], $this->db);
        $this->doc = docsCreateDocument(['title' => 'Plan', 'body_md' => 'hello', 'folder_id' => $this->folderId], $this->human['id'], $this->db);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->assetDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->assetDir);
        unset($GLOBALS['__docs_test_mode'], $GLOBALS['__docs_asset_dir'], $GLOBALS['__docs_asset_max_bytes'], $GLOBALS['__docs_rate_limits']);
        parent::tearDown();
    }

    // ------------------------------------------------------------ helpers

    private function img(string $type = 'png', int $w = 4, int $h = 3): string
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        match ($type) {
            'png' => imagepng($im),
            'jpeg' => imagejpeg($im),
            'gif' => imagegif($im),
            'webp' => imagewebp($im),
        };
        return (string)ob_get_clean();
    }

    /** @return array<string,mixed> $_FILES-style entry */
    private function file(string $bytes, string $name = 'pic.png'): array
    {
        $p = $this->tmpDir . '/up-' . bin2hex(random_bytes(4));
        file_put_contents($p, $bytes);
        return ['tmp_name' => $p, 'name' => $name, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK];
    }

    private function upload(?array $actor = null, ?string $bytes = null, string $name = 'pic.png', ?int $docId = null): array
    {
        return docsUploadAttachment($this->db, $actor ?? $this->human, $docId ?? $this->doc['id'], $this->file($bytes ?? $this->img(), $name));
    }

    private function agentPolicy(string $level, ?int $folder = null, ?bool $share = null): void
    {
        docsSetAgentPolicy($this->agent['id'], $folder, $level, $this->db, $share);
    }

    /** @return array<string,string> */
    public static function unzip(string $zip): array
    {
        $out = [];
        $eocd = strrpos($zip, "PK\x05\x06");
        $e = unpack('vcount/Vsize/Voffset', substr($zip, $eocd + 10, 10));
        $p = $e['offset'];
        for ($i = 0; $i < $e['count']; $i++) {
            $h = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/velen/vclen/vdisk/viattr/Veattr/Voff', substr($zip, $p, 46));
            $name = substr($zip, $p + 46, $h['nlen']);
            $l = unpack('vnlen/velen', substr($zip, $h['off'] + 26, 4));
            $data = substr($zip, $h['off'] + 30 + $l['nlen'] + $l['elen'], $h['csize']);
            $data = $h['method'] === 8 ? gzinflate($data) : $data;
            if (crc32($data) !== $h['crc']) {
                throw new \RuntimeException('crc mismatch ' . $name);
            }
            $out[$name] = $data;
            $p += 46 + $h['nlen'] + $h['elen'] + $h['clen'];
        }
        return $out;
    }

    private function docx(string $md, ?int $docId = null): array
    {
        docsUpdateDocument($this->doc['id'], ['body_md' => $md, 'expected_version' => docsGetDocument($this->doc['id'], false, $this->db)['version']], $this->human['id'], $this->db);
        $files = self::unzip(docsExportDocument($this->db, $docId ?? $this->doc['id'], 'docx')['body']);
        $this->assertArrayHasKey('word/document.xml', $files);
        $xml = simplexml_load_string($files['word/document.xml']);
        $this->assertNotFalse($xml, 'document.xml must be well-formed');
        return $files;
    }

    // ------------------------------------------------------------ attachments

    public function testUploadPngStoresBytesAndShapes(): void
    {
        $bytes = $this->img();
        $a = $this->upload(null, $bytes, '../evil/My "Pic".png');
        $this->assertSame('image/png', $a['mime_type']);
        $this->assertSame(strlen($bytes), $a['size_bytes']);
        $this->assertSame(hash('sha256', $bytes), $a['sha256']);
        $this->assertSame('/api/get-asset.php?id=' . $a['id'], $a['asset_url']);
        $this->assertSame('![My Pic.png](/api/get-asset.php?id=' . $a['id'] . ')', $a['markdown']);
        $dl = docsGetAttachmentForDownload($this->db, $a['id']);
        $this->assertSame($bytes, file_get_contents($dl['path']));
        $this->assertStringStartsWith($this->assetDir, $dl['path']);
        $this->assertStringNotContainsString('evil', $dl['path']);
        $this->assertSame([$a['id']], array_column(docsListAttachments($this->db, $this->doc['id']), 'id'));
    }

    public function testAllFourImageTypesAndExtensionFix(): void
    {
        foreach (['png' => 'image/png', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'] as $t => $mime) {
            $a = $this->upload(null, $this->img($t), 'x.' . $t);
            $this->assertSame($mime, $a['mime_type']);
        }
        $this->assertSame('x.jpeg', $this->upload(null, $this->img('jpeg'), 'x.jpeg')['file_name']);
        $this->assertSame('photo.txt.png', $this->upload(null, $this->img(), 'photo.txt')['file_name']);
        $this->assertSame('image.png', $this->upload(null, $this->img(), '')['file_name']);
        $this->assertSame(150, mb_strlen(docsSanitizeFileName(str_repeat('a', 300))));
    }

    public function testRejectsNonImagesAndMismatchedBytes(): void
    {
        foreach (['<?php echo 1;', '<svg xmlns="http://www.w3.org/2000/svg"/>', "%PDF-1.4\n", "# md\n"] as $bad) {
            try {
                $this->upload(null, $bad, 'x.png');
                $this->fail('accepted ' . $bad);
            } catch (\DocsValidationException $e) {
                $this->assertSame('attachment.invalid_type', $e->errorCode);
            }
        }
        // PNG signature with garbage body: finfo says png but it does not parse as an image.
        $this->expectException(\DocsValidationException::class);
        $this->upload(null, "\x89PNG\r\n\x1a\n" . str_repeat("\0", 32), 'x.png');
    }

    public function testRejectsMissingEmptyAndOversizeFiles(): void
    {
        $cases = [
            ['error' => UPLOAD_ERR_NO_FILE, 'tmp_name' => '', 'name' => 'a.png'],
            ['error' => UPLOAD_ERR_INI_SIZE, 'tmp_name' => '', 'name' => 'a.png'],
            ['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->tmpDir . '/missing', 'name' => 'a.png'],
        ];
        $codes = [];
        foreach ($cases as $c) {
            try {
                docsUploadAttachment($this->db, $this->human, $this->doc['id'], $c);
            } catch (\DocsValidationException $e) {
                $codes[] = $e->errorCode;
            }
        }
        $this->assertSame(['attachment.missing_file', 'attachment.too_large', 'attachment.missing_file'], $codes);
        try {
            docsUploadAttachment($this->db, $this->human, $this->doc['id'], $this->file('', 'e.png'));
            $this->fail();
        } catch (\DocsValidationException $e) {
            $this->assertSame('attachment.empty', $e->errorCode);
        }
        $GLOBALS['__docs_asset_max_bytes'] = 10;
        try {
            $this->upload();
            $this->fail();
        } catch (\DocsValidationException $e) {
            $this->assertSame('attachment.too_large', $e->errorCode);
        }
        $this->assertSame(10, docsAssetMaxBytes());
    }

    public function testUploadAclAndDocumentStates(): void
    {
        foreach (['read_only', 'propose'] as $level) {
            $this->agentPolicy($level);
            try {
                $this->upload($this->agent);
                $this->fail($level);
            } catch (\DocsForbiddenException $e) {
                $this->assertSame('policy.write_denied', $e->errorCode);
            }
        }
        $this->agentPolicy('full_manage');
        $this->assertSame('image/png', $this->upload($this->agent)['mime_type']);

        // Folder override beats global in both directions.
        $f = docsCreateFolder(['name' => 'Locked', 'parent_id' => null], $this->db);
        $d2 = docsCreateDocument(['title' => 'In locked', 'body_md' => 'x', 'folder_id' => $f['id']], $this->human['id'], $this->db);
        $this->agentPolicy('propose', $f['id']);
        try {
            $this->upload($this->agent, null, 'a.png', $d2['id']);
            $this->fail();
        } catch (\DocsForbiddenException) {
            $this->assertTrue(true);
        }
        $this->agentPolicy('read_only');
        $this->agentPolicy('full_manage', $f['id']);
        $this->assertSame($d2['id'], $this->upload($this->agent, null, 'a.png', $d2['id'])['document_id']);

        try {
            $this->upload(null, null, 'a.png', 9999);
            $this->fail();
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('document.not_found', $e->errorCode);
        }
        docsTrashDocument($this->doc['id'], $this->db);
        try {
            $this->upload();
            $this->fail();
        } catch (\DocsConflictException $e) {
            $this->assertSame('document.trashed', $e->errorCode);
        }
        $this->assertCount(1, docsListAttachments($this->db, $this->doc['id'])); // trashed documents still list
        $this->expectException(\DocsNotFoundException::class);
        docsListAttachments($this->db, 9999);
    }

    public function testDeleteRemovesRowAndFileAndChecksAcl(): void
    {
        $a = $this->upload();
        $path = docsGetAttachmentForDownload($this->db, $a['id'])['path'];
        $this->agentPolicy('propose');
        try {
            docsDeleteAttachment($this->db, $this->agent, $a['id']);
            $this->fail();
        } catch (\DocsForbiddenException) {
            $this->assertFileExists($path);
        }
        $this->assertSame(['id' => $a['id'], 'deleted' => true], docsDeleteAttachment($this->db, $this->human, $a['id']));
        $this->assertFileDoesNotExist($path);
        $this->assertNull(docsFetchAttachmentRow($a['id'], $this->db));
        try {
            docsDeleteAttachment($this->db, $this->human, $a['id']);
            $this->fail();
        } catch (\DocsNotFoundException $e) {
            $this->assertSame('attachment.not_found', $e->errorCode);
        }
    }

    public function testDownloadNotFoundCases(): void
    {
        $a = $this->upload();
        unlink(docsGetAttachmentForDownload($this->db, $a['id'])['path']);
        foreach ([$a['id'], 12345, 0] as $id) {
            try {
                docsGetAttachmentForDownload($this->db, $id);
                $this->fail();
            } catch (\DocsNotFoundException $e) {
                $this->assertSame('attachment.not_found', $e->errorCode);
            }
        }
    }

    public function testEnsureAssetDirCreatesAndFailsClearly(): void
    {
        $this->assertSame($this->assetDir, docsEnsureAssetDir());
        $this->assertDirectoryExists($this->assetDir);
        $GLOBALS['__docs_asset_dir'] = $this->tmpDir . '/afile';
        file_put_contents($this->tmpDir . '/afile', 'x');
        $this->expectException(\RuntimeException::class);
        @docsEnsureAssetDir();
    }

    // ------------------------------------------------------------ export md

    public function testExportMarkdownIsSavedBody(): void
    {
        docsUpdateDocument($this->doc['id'], ['body_md' => "# T\n\n```mermaid\ngraph TD\n```\n", 'expected_version' => 1], $this->human['id'], $this->db);
        $out = docsExportDocument($this->db, $this->doc['id'], 'md');
        $this->assertSame("# T\n\n```mermaid\ngraph TD\n```\n", $out['body']);
        $this->assertSame('text/markdown; charset=utf-8', $out['content_type']);
        $this->assertSame('plan.md', $out['filename']);
    }

    public function testExportRejectsBadFormatTrashedAndUnknown(): void
    {
        foreach (['pdf', 'html', '', 'MD'] as $f) {
            try {
                docsExportDocument($this->db, $this->doc['id'], $f);
                $this->fail($f);
            } catch (\DocsValidationException $e) {
                $this->assertSame('validation.invalid_format', $e->errorCode);
            }
        }
        try {
            docsExportDocument($this->db, 9999, 'md');
            $this->fail();
        } catch (\DocsNotFoundException) {
            $this->assertTrue(true);
        }
        docsTrashDocument($this->doc['id'], $this->db);
        $this->expectException(\DocsConflictException::class);
        docsExportDocument($this->db, $this->doc['id'], 'docx');
    }

    // ------------------------------------------------------------ export docx

    public function testDocxIsZipWithExpectedParts(): void
    {
        $out = docsExportDocument($this->db, $this->doc['id'], 'docx');
        $this->assertSame('plan.docx', $out['filename']);
        $this->assertSame(DOCS_DOCX_MIME, $out['content_type']);
        $this->assertStringStartsWith('PK', $out['body']);
        $files = self::unzip($out['body']);
        foreach (['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/styles.xml', 'word/numbering.xml', 'word/_rels/document.xml.rels', 'docProps/core.xml'] as $p) {
            $this->assertArrayHasKey($p, $files);
            $this->assertNotFalse(simplexml_load_string($files[$p]), $p);
        }
        $this->assertStringContainsString('<dc:title>Plan</dc:title>', $files['docProps/core.xml']);
    }

    public function testDocxEmptyBody(): void
    {
        $files = $this->docx('');
        $this->assertStringContainsString('<w:p>', $files['word/document.xml']);
    }

    public function testDocxConvertsRichMarkdown(): void
    {
        $md = <<<'MD'
# Title

Para with **bold**, *italic*, ~~gone~~, `code` and a [link](https://example.com/a?b=1&c=2) plus <https://auto.example>.
Second line & <tag>.

## Lists

- one
  - nested
- [x] done
- [ ] todo

3. three
4. four

> quoted
> text

---

| A | B |
|:--|--:|
| 1 | **2** |

```php
echo "hi";

```

Setext
======

```mermaid
graph TD; A-->B
```

Inline $x^2$ math

$$
\int_0^1 x dx
$$

$$E=mc^2$$

![ext](https://example.com/i.png)
MD;
        $files = $this->docx($md);
        $x = $files['word/document.xml'];
        $this->assertStringContainsString('w:val="Heading1"', $x);
        $this->assertStringContainsString('w:val="Heading2"', $x);
        $this->assertStringContainsString('<w:b/>', $x);
        $this->assertStringContainsString('<w:i/>', $x);
        $this->assertStringContainsString('<w:strike/>', $x);
        $this->assertStringContainsString('Consolas', $x);
        $this->assertStringContainsString('<w:hyperlink', $x);
        $this->assertStringContainsString('<w:tbl>', $x);
        $this->assertStringContainsString('<w:jc w:val="right"/>', $x);
        $this->assertStringNotContainsString("\n", strip_tags(str_replace('</w:p>', '', explode('<w:body>', $x)[1])));
        $this->assertStringContainsString('☑ ', $x);
        $this->assertStringContainsString('☐ ', $x);
        $this->assertStringContainsString('echo &quot;hi&quot;;', $x);
        $this->assertStringContainsString('graph TD; A--&gt;B', $x);
        $this->assertStringContainsString('$x^2$', $x);
        $this->assertStringContainsString('$$\int_0^1 x dx$$', $x);
        $this->assertStringContainsString('$$E=mc^2$$', $x);
        $this->assertStringContainsString('[image: ext]', $x);
        $this->assertStringContainsString('<w:numPr>', $x);
        $this->assertStringContainsString('w:left w:val="single"', $x);
        $this->assertStringContainsString('w:bottom w:val="single"', $x);
        $this->assertStringContainsString('https://example.com/a?b=1&amp;c=2', $files['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('TargetMode="External"', $files['word/_rels/document.xml.rels']);
        $this->assertStringContainsString('<w:startOverride w:val="3"/>', $files['word/numbering.xml']);
        $this->assertStringNotContainsString('<script', $x);
    }

    public function testDocxEmptyMermaidAndRelativeLinkAndStrayHtml(): void
    {
        $x = $this->docx("```mermaid\n```\n\n[rel](/foo) [mail](mailto:a@b.co)\n\n1) first\n")['word/document.xml'];
        $this->assertStringContainsString('(empty diagram)', $x);
        $this->assertStringContainsString('rel', $x);
        $this->assertSame(1, substr_count($x, '<w:hyperlink'));
    }

    public function testDocxEmbedsOwnImagesAndPlaceholdersOthers(): void
    {
        $png = $this->upload(null, $this->img('png', 40, 30));
        $webp = $this->upload(null, $this->img('webp', 8, 8), 'w.webp');
        $jpg = $this->upload(null, $this->img('jpeg', 2000, 1000), 'big.jpg');
        $other = docsCreateDocument(['title' => 'Other', 'body_md' => 'x', 'folder_id' => $this->folderId], $this->human['id'], $this->db);
        $foreign = $this->upload(null, null, 'f.png', $other['id']);
        $gone = $this->upload(null, null, 'gone.png');
        unlink(docsGetAttachmentForDownload($this->db, $gone['id'])['path']);
        $md = "![a]({$png['asset_url']}) ![a2]({$png['asset_url']}) ![w]({$webp['asset_url']}) ![big]({$jpg['asset_url']})\n\n"
            . "![foreign]({$foreign['asset_url']}) ![gone]({$gone['asset_url']}) ![none](/api/get-asset.php?id=99999)";
        $files = $this->docx($md);
        $x = $files['word/document.xml'];
        $this->assertSame(4, substr_count($x, '<w:drawing>'));
        $this->assertArrayHasKey('word/media/image' . $png['id'] . '.png', $files);
        $this->assertArrayHasKey('word/media/image' . $webp['id'] . '.png', $files);
        $this->assertArrayHasKey('word/media/image' . $jpg['id'] . '.jpg', $files);
        $this->assertArrayNotHasKey('word/media/image' . $foreign['id'] . '.png', $files);
        $this->assertSame(3, substr_count($x, '[image: '));
        $this->assertStringContainsString('cx="5486400" cy="2743200"', $x); // 2000x1000 scaled to 6in wide
        $this->assertSame('PNG', substr($files['word/media/image' . $png['id'] . '.png'], 1, 3));
        $this->assertStringContainsString('image/png', $files['[Content_Types].xml']);
    }

    public function testZipBuilderStoresSmallAndDeflatesLarge(): void
    {
        $zip = docsZipBuild(['a.txt' => 'tiny', 'b.txt' => str_repeat('abc', 500), 'c.bin' => random_bytes(100)]);
        $f = self::unzip($zip);
        $this->assertSame('tiny', $f['a.txt']);
        $this->assertSame(str_repeat('abc', 500), $f['b.txt']);
        $this->assertSame(100, strlen($f['c.bin']));
        $this->assertLessThan(1500, strlen($zip) - 100 - 4 - 200);
        $this->assertSame('a&amp;b', docsXml("a&b\x01"));
    }

    // ------------------------------------------------------------ sharing

    public function testShareCreateRotateRevoke(): void
    {
        $s = docsEnableShare($this->db, $this->human, $this->doc['id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $s['share_token']);
        $this->assertSame('/share.php?token=' . $s['share_token'], $s['share_url']);
        $this->assertNull($s['share_expires_at']);
        $this->assertSame('Plan', $s['title']);

        $r = docsEnableShare($this->db, $this->human, $this->doc['id'], ['expires_in_hours' => 2]);
        $this->assertNotSame($s['share_token'], $r['share_token']);
        $this->assertNotNull($r['share_expires_at']);
        $this->assertSame(1, (int)$this->db->query("SELECT COUNT(*) FROM documents WHERE share_token = '{$r['share_token']}'")->fetchColumn());
        $this->assertSame(0, (int)$this->db->query("SELECT COUNT(*) FROM documents WHERE share_token = '{$s['share_token']}'")->fetchColumn());
        $this->assertSame([$this->doc['id']], array_column(docsListShares($this->db), 'document_id'));
        $audit = $this->db->query("SELECT details_json FROM audit_logs WHERE action = 'document.share_enable' ORDER BY id DESC")->fetchColumn();
        $this->assertStringNotContainsString($r['share_token'], (string)$audit);

        $this->assertSame(['document_id' => $this->doc['id'], 'revoked' => true], docsRevokeShare($this->db, $this->human, $this->doc['id']));
        $this->assertSame([], docsListShares($this->db));
        $this->assertFalse(docsRevokeShare($this->db, $this->human, $this->doc['id'])['revoked']);
    }

    public function testShareExpiryValidationAndInactiveListing(): void
    {
        $iso = docsEnableShare($this->db, $this->human, $this->doc['id'], ['expires_at' => '2099-01-01T00:00:00+02:00']);
        $this->assertSame('2098-12-31T22:00:00Z', $iso['share_expires_at']);
        foreach ([['expires_at' => 'garbage'], ['expires_at' => '2000-01-01T00:00:00Z'], ['expires_in_hours' => 0], ['expires_in_hours' => 8761], ['expires_in_hours' => 'x'], ['expires_in_hours' => 1.5]] as $o) {
            try {
                docsEnableShare($this->db, $this->human, $this->doc['id'], $o);
                $this->fail(json_encode($o));
            } catch (\DocsValidationException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(8760, (int)round((strtotime(docsEnableShare($this->db, $this->human, $this->doc['id'], ['expires_in_hours' => '8760'])['share_expires_at']) - time()) / 3600));
        // Expired / trashed shares are not listed.
        $this->db->prepare('UPDATE documents SET share_expires_at = :e WHERE id = :id')->execute([':e' => '2001-01-01T00:00:00Z', ':id' => $this->doc['id']]);
        $this->assertSame([], docsListShares($this->db));
        $this->db->prepare('UPDATE documents SET share_expires_at = NULL WHERE id = :id')->execute([':id' => $this->doc['id']]);
        $this->assertCount(1, docsListShares($this->db));
        docsTrashDocument($this->doc['id'], $this->db);
        $this->assertSame([], docsListShares($this->db));
        $this->expectException(\DocsValidationException::class);
        docsNormalizeUtc(['x'], 'expires_at');
    }

    public function testShareStatesAndAgentAcl(): void
    {
        try {
            docsEnableShare($this->db, $this->human, 9999);
            $this->fail();
        } catch (\DocsNotFoundException) {
            $this->assertTrue(true);
        }
        // Missing policy and default flag: denied.
        $this->assertFalse(docsCanShare($this->agent, $this->folderId, $this->db));
        $this->agentPolicy('full_manage');
        try {
            docsEnableShare($this->db, $this->agent, $this->doc['id']);
            $this->fail();
        } catch (\DocsForbiddenException $e) {
            $this->assertSame('policy.share_denied', $e->errorCode);
        }
        $this->agentPolicy('full_manage', null, true);
        $this->assertNotEmpty(docsEnableShare($this->db, $this->agent, $this->doc['id'])['share_token']);
        // Level-only update must not reset the flag.
        $this->agentPolicy('propose');
        $this->assertTrue(docsCanShare($this->agent, $this->folderId, $this->db));
        $this->agentPolicy('read_only');
        $this->assertFalse(docsCanShare($this->agent, $this->folderId, $this->db));
        try {
            docsRevokeShare($this->db, $this->agent, $this->doc['id']);
            $this->fail();
        } catch (\DocsForbiddenException) {
            $this->assertTrue(true);
        }
        // Folder override (flag 0) beats a global grant.
        $this->agentPolicy('propose');
        $this->agentPolicy('full_manage', $this->folderId, false);
        $this->assertFalse(docsCanShare($this->agent, $this->folderId, $this->db));
        $this->assertTrue(docsResolveAgentAllowPublicShare($this->agent['id'], 12345, $this->db));
        docsTrashDocument($this->doc['id'], $this->db);
        $this->expectException(\DocsConflictException::class);
        docsEnableShare($this->db, $this->human, $this->doc['id']);
    }

    public function testRevokeStillWorksOnTrashedDocument(): void
    {
        docsEnableShare($this->db, $this->human, $this->doc['id']);
        docsTrashDocument($this->doc['id'], $this->db);
        $this->assertTrue(docsRevokeShare($this->db, $this->human, $this->doc['id'])['revoked']);
    }

    public function testPolicyUpsertKeepsAndSetsNewFields(): void
    {
        $p = docsSetAgentPolicy($this->agent['id'], null, 'propose', $this->db, true, 5);
        $this->assertTrue($p['allow_public_share']);
        $this->assertSame(5, $p['max_proposals_per_hour']);
        $p = docsSetAgentPolicy($this->agent['id'], null, 'read_only', $this->db);
        $this->assertTrue($p['allow_public_share']);
        $this->assertSame(5, $p['max_proposals_per_hour']);
        $p = docsSetAgentPolicy($this->agent['id'], null, 'read_only', $this->db, false, 9);
        $this->assertFalse($p['allow_public_share']);
        $this->assertSame(9, $p['max_proposals_per_hour']);
        $fresh = docsSetAgentPolicy($this->agent['id'], $this->folderId, 'propose', $this->db);
        $this->assertFalse($fresh['allow_public_share']);
        $this->assertSame(60, $fresh['max_proposals_per_hour']);
        $this->expectException(\DocsValidationException::class);
        docsSetAgentPolicy($this->agent['id'], null, 'propose', $this->db, null, 0);
    }

    // ------------------------------------------------------------ rate limit

    public function testSlidingWindowDeniedHitsNotRecorded(): void
    {
        $r = docsCheckRateLimit($this->db, 'b', 2, 60, 1000);
        $this->assertTrue($r['allowed']);
        $this->assertSame(1, $r['remaining']);
        docsCheckRateLimit($this->db, 'b', 2, 60, 1010);
        $d = docsCheckRateLimit($this->db, 'b', 2, 60, 1020);
        $this->assertFalse($d['allowed']);
        $this->assertSame(40, $d['retry_after']);
        $this->assertSame(1060, $d['reset_at']);
        docsCheckRateLimit($this->db, 'b', 2, 60, 1030);
        $this->assertSame(2, (int)$this->db->query("SELECT COUNT(*) FROM rate_limits WHERE bucket_key = 'b'")->fetchColumn());
        $this->assertTrue(docsCheckRateLimit($this->db, 'b', 2, 60, 1061)['allowed']); // oldest slid out
        $this->assertTrue(docsCheckRateLimit($this->db, 'other', 2, 60, 1030)['allowed']);
        try {
            docsRequireRateLimit($this->db, 'b', 1, 60, 1062);
            $this->fail();
        } catch (\DocsRateLimitExceededException $e) {
            $this->assertSame('rate_limit.exceeded', $e->errorCode);
            $this->assertGreaterThanOrEqual(1, $e->retryAfter);
        }
        $this->expectException(\InvalidArgumentException::class);
        docsCheckRateLimit($this->db, '', 1, 1);
    }

    public function testRateLimitInsideTransactionAndErrorRollback(): void
    {
        $this->db->beginTransaction();
        $this->assertTrue(docsCheckRateLimit($this->db, 'tx', 1, 60, 5)['allowed']);
        $this->db->rollBack();
        $this->assertTrue(docsCheckRateLimit($this->db, 'tx', 1, 60, 5)['allowed']);
        $this->db->exec('DROP TABLE rate_limits');
        $this->db->exec('CREATE TABLE rate_limits (id INTEGER PRIMARY KEY, bucket_key TEXT NOT NULL)'); // broken shape
        $this->expectException(\Throwable::class);
        docsCheckRateLimit($this->db, 'x', 1, 60);
    }

    public function testUserHourlyLimitAndOverrides(): void
    {
        $GLOBALS['__docs_rate_limits']['upload'] = 2;
        docsRequireUserHourlyLimit($this->db, 'upload', 7, 60);
        docsRequireUserHourlyLimit($this->db, 'upload', 7, 60);
        docsRequireUserHourlyLimit($this->db, 'upload', 8, 60); // per-user buckets
        $this->expectException(\DocsRateLimitExceededException::class);
        docsRequireUserHourlyLimit($this->db, 'upload', 7, 60);
    }

    public function testRateLimitMaxSources(): void
    {
        $this->assertSame(30, docsRateLimitMax('zzz_none', 30));
        putenv('DOCS_RATE_LIMIT_ZZZ_ENV=4');
        $this->assertSame(4, docsRateLimitMax('zzz_env', 30));
        putenv('DOCS_RATE_LIMIT_ZZZ_ENV');
        $GLOBALS['__docs_rate_limits']['zzz_env'] = 9;
        $this->assertSame(9, docsRateLimitMax('zzz_env', 30));
    }

    public function testRateLimitedResponseHasRetryAfter(): void
    {
        try {
            docsApiHandleExceptionRl(new \DocsRateLimitExceededException(12, 99));
            $this->fail();
        } catch (\DocsApiResponse $r) {
            $this->assertSame(429, $r->status);
            $this->assertSame('12', $r->extraHeaders['Retry-After']);
            $this->assertSame('rate_limit.exceeded', $r->body['error_object']['code']);
        }
        try {
            docsApiHandleExceptionRl(new \DocsNotFoundException('nope', 'x.not_found'));
            $this->fail();
        } catch (\DocsApiResponse $r) {
            $this->assertSame(404, $r->status);
        }
    }
}
