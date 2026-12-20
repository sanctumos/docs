<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use SanctumDocs\Tests\TestCase;

final class CliAndHealthTest extends TestCase
{
    public function testHealthJson(): void
    {
        [$code, $out] = $this->runApi('health');
        $this->assertSame(0, $code);
        $j = json_decode($out, true);
        $this->assertSame('ok', $j['status']);
        $this->assertSame('sanctum-docs', $j['app']);
        $this->assertTrue($j['db_ok']);
        $this->assertTrue($j['fts5_ok']);
        $this->assertArrayHasKey('version', $j);
    }

    public function testHealthErrorWhenDbUnavailable(): void
    {
        // A DB path whose parent is a regular file cannot be created.
        file_put_contents($this->tmpDir . '/blocker', 'x');
        [, $out] = $this->runApi('health', ['DOCS_DB_PATH' => $this->tmpDir . '/blocker/sub/docs.db']);
        $j = json_decode($out, true);
        $this->assertSame('error', $j['status']);
        $this->assertFalse($j['db_ok']);
    }

    public function testIndexPlaceholder(): void
    {
        [$code, $out] = $this->runPhp(__DIR__ . '/../../../public/index.php');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Sanctum Docs', $out);
    }

    public function testBootstrapAdminIdempotent(): void
    {
        $args = ['--username=root', '--email=root@example.test', '--password=pw-one'];
        [$c1, $o1] = $this->runCli($args);
        $this->assertSame(0, $c1);
        $this->assertStringContainsString('created', $o1);
        [$c2, $o2] = $this->runCli(['--username=root', '--email=root@example.test', '--password=pw-two']);
        $this->assertSame(0, $c2);
        $this->assertStringContainsString('updated', $o2);

        $db = new PDO('sqlite:' . $this->tmpDir . '/cli.db');
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $hash = (string)$db->query('SELECT password_hash FROM users')->fetchColumn();
        $this->assertTrue(password_verify('pw-two', $hash));
        $this->assertSame('admin', $db->query('SELECT role FROM users')->fetchColumn());
        $this->assertSame(2, (int)$db->query('SELECT COUNT(*) FROM app_settings')->fetchColumn());
    }

    public function testBootstrapAdminPassFileAndEnv(): void
    {
        file_put_contents($this->tmpDir . '/pw', "secret\n");
        [$c] = $this->runCli(['--username=u', '--email=u@example.test', '--pass-file=' . $this->tmpDir . '/pw']);
        $this->assertSame(0, $c);
        [$c] = $this->runCli([], ['DOCS_ADMIN_USERNAME' => 'e', 'DOCS_ADMIN_EMAIL' => 'e@example.test', 'DOCS_ADMIN_PASSWORD' => 'p']);
        $this->assertSame(0, $c);
    }

    public function testBootstrapAdminErrors(): void
    {
        [$c, , $e] = $this->runCli([]);
        $this->assertSame(1, $c);
        $this->assertStringContainsString('Missing', $e);
        [$c, , $e] = $this->runCli(['--username=u', '--email=bad', '--password=p']);
        $this->assertSame(1, $c);
        $this->assertStringContainsString('Invalid email', $e);
        [$c, , $e] = $this->runCli(['--username=u', '--email=u@example.test', '--pass-file=/nonexistent']);
        $this->assertSame(1, $c);
        $this->assertStringContainsString('pass file', $e);
    }

    public function testBootstrapAdminRefusesNonCli(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../../tools/bootstrap-admin.php');
        $this->assertStringContainsString("PHP_SAPI !== 'cli'", $src);
    }
}
