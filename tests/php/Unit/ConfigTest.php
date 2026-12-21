<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use SanctumDocs\Tests\TestCase;

final class ConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['DOCS_T_A', 'DOCS_T_B'] as $k) {
            putenv($k);
        }
        parent::tearDown();
    }

    public function testEnvHelpers(): void
    {
        $this->assertSame('d', docsEnv('DOCS_T_A', 'd'));
        putenv('DOCS_T_A=x');
        $this->assertSame('x', docsEnv('DOCS_T_A', 'd'));
        putenv('DOCS_T_A=');
        $this->assertNull(docsEnv('DOCS_T_A'));

        $this->assertFalse(docsEnvBool('DOCS_T_B'));
        $this->assertTrue(docsEnvBool('DOCS_T_B', true));
        putenv('DOCS_T_B=YES');
        $this->assertTrue(docsEnvBool('DOCS_T_B'));
        putenv('DOCS_T_B=no');
        $this->assertFalse(docsEnvBool('DOCS_T_B', true));

        $this->assertSame(7, docsEnvInt('DOCS_T_B', 7));
        putenv('DOCS_T_B=42');
        $this->assertSame(42, docsEnvInt('DOCS_T_B', 7));
    }

    public function testDefaults(): void
    {
        $this->assertFalse(DOCS_COMPANION_ENABLED);
        $this->assertSame('Companion', DOCS_COMPANION_NAME);
        $this->assertSame('', DOCS_COMPANION_POLL_KEY);
        $this->assertStringEndsWith('/db/companion_bridge.db', DOCS_COMPANION_DB_PATH);
        $this->assertStringContainsString('docs.db', DOCS_DB_PATH);
        $this->assertSame(10 * 1024 * 1024, DOCS_ASSET_MAX_BYTES);
        $this->assertSame('sanctum_docs_session', DOCS_SESSION_NAME);
    }

    public function testSecurityHeaders(): void
    {
        $this->assertContains('X-Content-Type-Options: nosniff', docsSecurityHeaderList());
        $this->assertNotContains('Cache-Control: no-store', docsSecurityHeaderList());
        $this->assertContains('Cache-Control: no-store', docsSecurityHeaderList(true));
        docsSendSecurityHeaders(true); // CLI: headers_sent() false, header() is a no-op
        $this->addToAssertionCount(1);
    }
}
