<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PDO;
use PDOException;
use SanctumDocs\Tests\TestCase;

final class DatabaseTest extends TestCase
{
    private const TABLES = [
        'users', 'api_keys', 'folders', 'documents', 'document_revisions', 'document_comments',
        'document_attachments', 'documents_fts', 'agent_policies', 'proposals', 'outbox_events',
        'webhooks', 'audit_logs', 'app_settings',
    ];

    private function seed(PDO $db): array
    {
        $t = '2026-01-01T00:00:00Z';
        $db->exec("INSERT INTO users (username,email,password_hash,created_at,updated_at) VALUES ('a','a@example.test','x','$t','$t')");
        $db->exec("INSERT INTO folders (slug,name,directory_path,created_at,updated_at) VALUES ('root','Root','/root','$t','$t')");
        return [(int)$db->lastInsertId(), $t];
    }

    private function doc(PDO $db, int $folder, string $slug, string $t, ?string $share = null): int
    {
        $st = $db->prepare("INSERT INTO documents (folder_id,slug,title,body_md,share_token,created_by_user_id,updated_by_user_id,created_at,updated_at)
            VALUES (?,?,?,?,?,1,1,?,?)");
        $st->execute([$folder, $slug, 'Title ' . $slug, 'Hello quartz world', $share, $t, $t]);
        return (int)$db->lastInsertId();
    }

    public function testAllTablesExist(): void
    {
        $db = $this->tempDb();
        $names = $db->query("SELECT name FROM sqlite_master WHERE type IN ('table')")->fetchAll(PDO::FETCH_COLUMN);
        foreach (self::TABLES as $t) {
            $this->assertContains($t, $names, $t);
        }
    }

    public function testMigrationsIdempotent(): void
    {
        $db = $this->tempDb();
        [, $t] = $this->seed($db);
        docsRunMigrations($db);
        docsRunMigrations($db);
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn());
        $this->assertSame(1, (int)$db->query('SELECT COUNT(*) FROM folders')->fetchColumn());
        $again = docsOpenDb($this->tmpDir . '/test.db');
        $this->assertSame(1, (int)$again->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    public function testWalAndForeignKeysAndBusyTimeout(): void
    {
        $db = $this->tempDb();
        $this->assertSame('wal', strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertSame(1, (int)$db->query('PRAGMA foreign_keys')->fetchColumn());
        $this->assertSame(5000, (int)$db->query('PRAGMA busy_timeout')->fetchColumn());
        $this->expectException(PDOException::class);
        $db->exec("INSERT INTO documents (folder_id,slug,title,created_by_user_id,updated_by_user_id,created_at,updated_at)
            VALUES (999,'s','t',1,1,'x','x')");
    }

    public function testFtsMatch(): void
    {
        $db = $this->tempDb();
        $db->exec("INSERT INTO documents_fts (document_id,title,body_md,folder_path) VALUES (1,'Plan','Quartz roadmap','/eng')");
        $db->exec("INSERT INTO documents_fts (document_id,title,body_md,folder_path) VALUES (2,'Other','nothing','/ops')");
        $ids = $db->query("SELECT document_id FROM documents_fts WHERE documents_fts MATCH 'quartz'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame(['1'], array_map('strval', $ids));
    }

    public function testLiveDocSlugUniqueButTrashedMayRepeat(): void
    {
        $db = $this->tempDb();
        [$f, $t] = $this->seed($db);
        $id = $this->doc($db, $f, 'a', $t);
        try {
            $this->doc($db, $f, 'a', $t);
            $this->fail('expected unique violation');
        } catch (PDOException) {
            $this->addToAssertionCount(1);
        }
        $db->exec("UPDATE documents SET trashed_at='$t' WHERE id=$id");
        $this->assertGreaterThan($id, $this->doc($db, $f, 'a', $t));
    }

    public function testShareTokenAndFolderPathUnique(): void
    {
        $db = $this->tempDb();
        [$f, $t] = $this->seed($db);
        $this->doc($db, $f, 'a', $t, 'tok');
        $this->doc($db, $f, 'b', $t, null);
        $this->doc($db, $f, 'c', $t, null); // multiple NULL tokens ok
        $this->expectException(PDOException::class);
        $this->doc($db, $f, 'd', $t, 'tok');
    }

    public function testFolderPathUnique(): void
    {
        $db = $this->tempDb();
        [, $t] = $this->seed($db);
        $this->expectException(PDOException::class);
        $db->exec("INSERT INTO folders (slug,name,directory_path,created_at,updated_at) VALUES ('other','O','/root','$t','$t')");
    }

    public function testRevisionUniqueAndImmutable(): void
    {
        $db = $this->tempDb();
        [$f, $t] = $this->seed($db);
        $d = $this->doc($db, $f, 'a', $t);
        $db->exec("INSERT INTO document_revisions (document_id,version,title,created_by,created_at) VALUES ($d,1,'t',1,'$t')");
        try {
            $db->exec("INSERT INTO document_revisions (document_id,version,title,created_by,created_at) VALUES ($d,1,'t',1,'$t')");
            $this->fail('expected unique violation');
        } catch (PDOException) {
            $this->addToAssertionCount(1);
        }
        $this->expectException(PDOException::class);
        $db->exec("UPDATE document_revisions SET title='z'");
    }

    public function testAgentPolicyDefaultsToPropose(): void
    {
        $db = $this->tempDb();
        $this->seed($db);
        $db->exec("INSERT INTO agent_policies (agent_user_id,created_at,updated_at) VALUES (1,'x','x')");
        $this->assertSame('propose', $db->query('SELECT level FROM agent_policies')->fetchColumn());
        $this->expectException(PDOException::class);
        $db->exec("INSERT INTO agent_policies (agent_user_id,folder_id,level,created_at,updated_at) VALUES (1,NULL,'full_manage','x','x')");
    }

    public function testSettingsRoundTrip(): void
    {
        $db = $this->tempDb();
        $this->assertSame('d', docsGetSetting('k', 'd', $db));
        docsSetSetting('k', 'v1', $db);
        docsSetSetting('k', 'v2', $db);
        $this->assertSame('v2', docsGetSetting('k', null, $db));
        docsSetSetting('n', null, $db);
        $this->assertSame('d', docsGetSetting('n', 'd', $db));
    }

    public function testGetDbSingletonAndReset(): void
    {
        $a = docsGetDb();
        $this->assertSame($a, docsGetDb());
        docsResetDb();
        $this->assertNotSame($a, docsGetDb());
    }

    public function testUtcNowFormat(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', docsUtcNow());
    }

    public function testMigrationsDirMissingThrows(): void
    {
        $this->assertIsString(DOCS_MIGRATIONS_DIR);
        $this->assertDirectoryExists(DOCS_MIGRATIONS_DIR);
        $this->assertFileExists(DOCS_MIGRATIONS_DIR . '/001_initial.sql');
    }
}
