<?php

namespace Acidtumbleweed\PhpxeSchema\Tests;

use Acidtumbleweed\PhpxeSchema\Backup;
use Acidtumbleweed\PhpxeSchema\Cli;
use Acidtumbleweed\PhpxeSchema\Files;
use Acidtumbleweed\PhpxeSchema\Legacy;
use Acidtumbleweed\PhpxeSchema\Schema;
use Acidtumbleweed\PhpxeSchema\SchemaException;
use Acidtumbleweed\PhpxeSchema\Sql;
use Acidtumbleweed\PhpxeSchema\Tool;
use PDO;
use PHPUnit\Framework\TestCase;

/** The whole life of a schema folder: init, patches, upgrades of every kind of database, check, cut, the CLI. */
final class SchemaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpxe-schema-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        self::Remove($this->dir);
    }

    private static function Remove(string $path): void
    {
        if (is_dir($path) && !is_link($path))
        {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry)
                self::Remove("$path/$entry");
            rmdir($path);
        }
        elseif (file_exists($path) || is_link($path))
            unlink($path);
    }

    private static function Db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** A schema folder: baseline 0 with a `notes` table and one patch adding `tags`. */
    private function Folder(?Legacy $legacy = null): Schema
    {
        $db = "$this->dir/database";
        Tool::Init($db, "CREATE TABLE notes (\n    id {PK},\n    title VARCHAR(200) NOT NULL\n){ENGINE};");
        $schema = new Schema($db, 'notes-app', 'php bin/notes schema', $legacy);
        $file = (new Tool($schema))->NewPatch('add tags');
        file_put_contents($file, "CREATE TABLE tags (id {PK}, note_id BIGINT NOT NULL, name VARCHAR(50) NOT NULL){ENGINE};\nCREATE INDEX tags_note ON tags (note_id);\n", FILE_APPEND);
        return $schema;
    }

    private static function Columns(PDO $pdo, string $table): array
    {
        return array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }

    public function testStatementsSplitOutsideQuotesAndComments(): void
    {
        $this->assertSame(
            ["INSERT INTO t VALUES ('a;b', \"c;d\", 'it''s')", "-- a; comment\nSELECT 1", 'SELECT `x;y`'],
            Sql::Statements("INSERT INTO t VALUES ('a;b', \"c;d\", 'it''s');\n-- a; comment\nSELECT 1;\n/* only; a comment */;\nSELECT `x;y`;\n"));
        $this->assertSame('id INTEGER PRIMARY KEY AUTOINCREMENT', Sql::Render('id {PK}', 'sqlite'));
        $this->assertSame('id BIGINT AUTO_INCREMENT PRIMARY KEY', Sql::Render('id {PK}', 'mysql'));
        $this->assertSame(') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', Sql::Render('){ENGINE}', 'mysql'));
    }

    public function testFilesAreReadInOrderAndBadNamesAreRefused(): void
    {
        $schema = $this->Folder();
        $files = $schema->Read();
        $this->assertSame(0, $files['baseline']);
        $this->assertSame([1], array_column($files['migrations'], 'id'));
        $this->assertSame('Add tags', $files['migrations'][0]['name']);

        file_put_contents("$this->dir/database/migrations/0003_skip.sql", 'SELECT 1;');
        try
        {
            $schema->Read();
            $this->fail('a gap is refused');
        }
        catch (SchemaException $e)
        {
            $this->assertStringContainsString('no gaps', $e->getMessage());
        }
        unlink("$this->dir/database/migrations/0003_skip.sql");

        file_put_contents("$this->dir/database/migrations/2_bad.sql", '');
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('named like 0001_add_something.sql');
        $schema->Read();
    }

    public function testAVariantNeedsBothOrAPlainFile(): void
    {
        $schema = $this->Folder();
        file_put_contents("$this->dir/database/migrations/0002_only_mysql.mysql.sql", 'SELECT 1;');
        $this->expectExceptionMessage('needs a plain .sql file');
        $schema->Read();
    }

    public function testAnEmptyDatabaseIsCreatedThenLeftAlone(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $this->assertTrue($schema->NeedsUpgrade($pdo));
        $result = $schema->Upgrade($pdo, fn() => $this->fail('nothing to back up on a new database'));
        $this->assertTrue($result['installed']);
        $this->assertSame(['Created the database from baseline 0.', 'Applied patch 1 (Add tags).'], $result['steps']);
        $this->assertEqualsCanonicalizing(['notes', 'tags', 'schema_history'], Sql::Tables($pdo, 'sqlite'));
        $this->assertFalse($schema->NeedsUpgrade($pdo));
        $this->assertSame([], $schema->Upgrade($pdo)['steps'], 'a second upgrade does nothing');
        $status = $schema->Status($pdo);
        $this->assertTrue($status['upToDate']);
        $this->assertCount(2, $status['history']);
    }

    public function testANewPatchIsAppliedAfterABackup(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $schema->Upgrade($pdo);
        file_put_contents((new Tool($schema))->NewPatch('Add a body!'), "ALTER TABLE notes ADD COLUMN body TEXT NULL;\n", FILE_APPEND);
        $this->assertFileExists("$this->dir/database/migrations/0002_add_a_body.sql");

        $status = $schema->Status($pdo);
        $this->assertSame(['Apply patch 2 (Add a body)'], $status['todo']);
        $backups = 0;
        $result = $schema->Upgrade($pdo, function () use (&$backups) { $backups++; return '/backups/x.sqlite'; });
        $this->assertSame(1, $backups);
        $this->assertSame(['Backed up the database to /backups/x.sqlite.', 'Applied patch 2 (Add a body).'], $result['steps']);
        $this->assertContains('body', self::Columns($pdo, 'notes'));
    }

    public function testAnEditedPatchIsWarnedAboutAndNotRunAgain(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $schema->Upgrade($pdo);
        file_put_contents("$this->dir/database/migrations/0001_add_tags.sql", "\n-- edited", FILE_APPEND);
        $status = $schema->Status($pdo);
        $this->assertSame([], $status['todo']);
        $this->assertStringContainsString('has changed since this database applied it', $status['warnings'][0]);
    }

    public function testAFailingPatchLeavesSqliteAsItWas(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $schema->Upgrade($pdo);
        file_put_contents((new Tool($schema))->NewPatch('broken'), "CREATE TABLE half (id {PK}){ENGINE};\nALTER TABLE nowhere ADD COLUMN x TEXT;\n", FILE_APPEND);
        try
        {
            $schema->Upgrade($pdo);
            $this->fail('the patch fails');
        }
        catch (\PDOException)
        {
        }
        $this->assertNotContains('half', Sql::Tables($pdo, 'sqlite'), 'rolled back');
        $this->assertSame([1], array_keys($schema->State($pdo)['applied']));
    }

    public function testAForeignDatabaseIsRefused(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $pdo->exec('CREATE TABLE other (x TEXT)');
        $this->assertSame('unknown', $schema->State($pdo)['state']);
        $this->expectExceptionMessage("doesn't look like a notes-app database");
        $schema->Upgrade($pdo);
    }

    public function testAnEmptyHistoryAloneCountsAsAnEmptyDatabase(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        Sql::Exec($pdo, 'sqlite', Schema::HISTORY_SQL);
        $this->assertSame(['state' => 'empty'], $schema->State($pdo));
        $this->assertSame('Create the database from baseline 0', $schema->Status($pdo)['todo'][0]);
        $result = $schema->Upgrade($pdo, fn() => $this->fail('nothing to back up on a new database'));
        $this->assertTrue($result['installed']);
        $this->assertEqualsCanonicalizing(['notes', 'tags', 'schema_history'], Sql::Tables($pdo, 'sqlite'));
        $this->assertFalse($schema->NeedsUpgrade($pdo));
    }

    public function testAnEmptyHistoryBesideTablesSaysAnInstallStoppedPartWay(): void
    {
        // What a first install on MySQL leaves when its baseline fails half way: each CREATE TABLE commits on its own.
        $schema = $this->Folder();
        $pdo = self::Db();
        Sql::Exec($pdo, 'sqlite', Schema::HISTORY_SQL);
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, title VARCHAR(200) NOT NULL)');
        $this->assertSame(['state' => 'unknown', 'history' => 'empty', 'tables' => 1], $schema->State($pdo));
        $status = $schema->Status($pdo);
        $this->assertSame([], $status['todo']);
        $this->assertStringContainsString("This database's schema_history table is empty, but it has 1 other table(s): a first install that stopped part way", $status['warnings'][0]);
        $lines = Cli::StatusLines($status, 'sqlite', $schema);
        $this->assertContains('Database (sqlite): an empty schema_history beside 1 other table(s).', $lines);
        $this->assertContains("An upgrade won't touch it (see the warning).", $lines);
        $this->assertNotContains('Up to date.', $lines, 'never "up to date" for a database it refuses');
        $this->assertTrue($schema->NeedsUpgrade($pdo));
        try
        {
            $schema->Upgrade($pdo, fn() => $this->fail('refused before any backup'));
            $this->fail('refused');
        }
        catch (SchemaException $e)
        {
            $this->assertStringContainsString('For a new install, start again with an empty database', $e->getMessage());
            $this->assertStringNotContainsString('no schema_history table', $e->getMessage());
        }
        $this->assertEqualsCanonicalizing(['notes', 'schema_history'], Sql::Tables($pdo, 'sqlite'), 'nothing changed');
    }

    public function testALegacyDatabaseWithAnEmptyHistoryIsStillAdopted(): void
    {
        $schema = $this->Folder(Legacy::Tables(['notes'], []));
        $pdo = self::Db();
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, title VARCHAR(200) NOT NULL)');
        Sql::Exec($pdo, 'sqlite', Schema::HISTORY_SQL);
        $this->assertSame('legacy', $schema->State($pdo)['state']);
        $schema->Upgrade($pdo);
        $this->assertSame('tracked', $schema->State($pdo)['state']);
        $this->assertFalse($schema->NeedsUpgrade($pdo));
    }

    public function testCheckPassesAndCatchesBrokenSql(): void
    {
        $schema = $this->Folder();
        $check = (new Tool($schema))->Check();
        $this->assertTrue($check['ok'], implode("\n", $check['lines']));
        $this->assertContains('All good.', $check['lines']);

        file_put_contents((new Tool($schema))->NewPatch('typo'), "ALTER TABLE missing ADD COLUMN x TEXT;\n", FILE_APPEND);
        $check = (new Tool($schema))->Check();
        $this->assertFalse($check['ok']);
        $this->assertStringContainsString("the pending patches don't apply", implode("\n", $check['lines']));
    }

    /** Cut, then a database on the old baseline catches up through the archive; a fresh one starts from the new baseline. */
    public function testCutMakesTheSameDatabaseAndOldDatabasesCatchUp(): void
    {
        $schema = $this->Folder();
        $old = self::Db();
        $schema->Upgrade($old);
        file_put_contents((new Tool($schema))->NewPatch('add body'), "ALTER TABLE notes ADD COLUMN body TEXT NULL;\n", FILE_APPEND);
        $older = self::Db();
        (new Schema($schema->directory))->Upgrade($older);   // both patches
        $old->exec("INSERT INTO notes (title) VALUES ('kept')");

        $done = (new Tool($schema))->Cut();
        $this->assertSame('Wrote baseline 1 (2 tables).', $done[0]);
        $this->assertContains('All good.', $done);
        $baseline = file_get_contents("$this->dir/database/baseline.sql");
        $this->assertStringStartsWith("-- @baseline 1\n-- notes-app: the COMPLETE schema", $baseline);
        $this->assertStringContainsString('`php bin/notes schema cut`', $baseline);
        $this->assertStringContainsString('{PK}', $baseline);
        $this->assertStringContainsString('{ENGINE}', $baseline);
        $this->assertSame([], Files::ReadMigrations("$this->dir/database/migrations"));
        $this->assertFileExists("$this->dir/database/archive/0/migrations/0002_add_body.sql");
        $this->assertFileExists("$this->dir/database/archive/0/baseline.sql", 'a baseline 0 with tables is archived too');

        // The database that had only patch 1 gets patch 2 from the archive, then is baseline 1.
        $steps = $schema->Upgrade($old)['steps'];
        $this->assertSame(['Applied archived patch 2 of baseline 0 (Add body).', 'Now on baseline 1.'], $steps);
        $this->assertSame(['baseline' => 1], array_intersect_key($schema->State($old), ['baseline' => 0]));
        $this->assertSame('kept', $old->query('SELECT title FROM notes')->fetchColumn());

        // The one that had both only needs the record.
        $this->assertSame(['Now on baseline 1.'], $schema->Upgrade($older)['steps']);

        $fresh = self::Db();
        $schema->Upgrade($fresh);
        $this->assertSame(self::Columns($old, 'notes'), self::Columns($fresh, 'notes'));
        $this->assertTrue((new Tool($schema))->Check()['ok']);

        $this->expectExceptionMessage('no patches in migrations/');
        (new Tool($schema))->Cut();
    }

    public function testADatabaseNewerThanTheFilesIsRefused(): void
    {
        $schema = $this->Folder();
        $pdo = self::Db();
        $schema->Upgrade($pdo);
        $pdo->exec("INSERT INTO schema_history VALUES (5, 0, 'Baseline 5', NULL, '2026-01-01 00:00:00')");
        $this->assertStringContainsString('newer than these files', $schema->Status($pdo)['warnings'][0]);
        $this->expectExceptionMessage('newer than this copy of notes-app');
        $schema->Upgrade($pdo);
    }

    public function testAnOldVersionTableIsAdopted(): void
    {
        $legacy = Legacy::VersionTable('migrations', 'version', ['notes'], 'the tables made by notes 0.1');
        $schema = $this->Folder($legacy);
        $pdo = self::Db();
        Sql::Exec($pdo, 'sqlite', "CREATE TABLE notes (id {PK}, title VARCHAR(200) NOT NULL);\nCREATE TABLE migrations (version INTEGER);\nINSERT INTO migrations VALUES (1);");
        $pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, note_id BIGINT NOT NULL, name VARCHAR(50) NOT NULL)');
        $this->assertSame(['state' => 'legacy', 'versions' => [1]], $schema->State($pdo));
        $this->assertStringContainsString('Record the tables made by notes 0.1 (patches 1) as baseline 0', $schema->Status($pdo)['todo'][0]);

        $steps = $schema->Upgrade($pdo, fn() => 'b.sqlite')['steps'];
        $this->assertSame(['Backed up the database to b.sqlite.', 'Adopted the tables made by notes 0.1 (patches 1) as baseline 0.'], $steps);
        $this->assertNotContains('migrations', Sql::Tables($pdo, 'sqlite'), 'the old table is dropped');
        $this->assertFalse($schema->NeedsUpgrade($pdo));

        // A table called migrations without the app's tables isn't mistaken for one.
        $other = self::Db();
        $other->exec('CREATE TABLE migrations (version INTEGER)');
        $this->assertSame('unknown', $schema->State($other)['state']);
    }

    public function testExactlyTheOldTablesAreAdoptedThenCatchUp(): void
    {
        $schema = $this->Folder(Legacy::Tables(['notes'], [1]));
        // Make baseline 1 so the adopted database has to catch up through the archive.
        file_put_contents("$this->dir/database/migrations/0001_add_tags.sql", "CREATE TABLE notes2 (id {PK}){ENGINE};\n");
        rename("$this->dir/database/migrations/0001_add_tags.sql", "$this->dir/database/migrations/0001_initial.sql");
        file_put_contents("$this->dir/database/baseline.sql", "-- @baseline 0\n");
        file_put_contents((new Tool($schema))->NewPatch('add tags'), "CREATE TABLE tags (id {PK}){ENGINE};\n", FILE_APPEND);
        (new Tool($schema))->Cut();

        $pdo = self::Db();
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
        $this->assertSame('legacy', $schema->State($pdo)['state']);
        $steps = $schema->Upgrade($pdo)['steps'];
        $this->assertSame([
            'Adopted the existing tables (patches 1) as baseline 0.',
            'Applied archived patch 2 of baseline 0 (Add tags).',
            'Now on baseline 1.',
        ], $steps);
        $this->assertContains('tags', Sql::Tables($pdo, 'sqlite'));
    }

    public function testSqliteBackups(): void
    {
        $file = "$this->dir/app.sqlite";
        $pdo = new PDO("sqlite:$file");
        $pdo->exec('CREATE TABLE t (x TEXT)');
        $backup = Backup::Sqlite($pdo, $file, "$this->dir/backups");
        $this->assertMatchesRegularExpression('#/backups/app-\d{8}-\d{6}\.sqlite$#', $backup);
        $this->assertSame(['t'], (new PDO("sqlite:$backup"))->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        $this->assertNotSame($backup, Backup::Sqlite($pdo, $file, "$this->dir/backups"), 'a second one in the same second gets its own name');
        $this->assertNull(Backup::Sqlite($pdo, ':memory:', "$this->dir/backups"));
    }

    public function testTheCommandLine(): void
    {
        $schema = $this->Folder();
        $file = "$this->dir/app.sqlite";
        $lines = [];
        $out = function (string $l) use (&$lines) { $lines[] = $l; };
        $connect = fn() => new PDO("sqlite:$file");

        $this->assertSame(1, Cli::Run(['status'], $schema, null, null, $out));
        $this->assertStringContainsString('needs a database', $lines[0]);

        $lines = [];
        $this->assertSame(0, Cli::Run(['status'], $schema, $connect, null, $out));
        $this->assertSame(['Schema files: baseline 0, 1 pending patch(es).', 'Database (sqlite): empty.', 'To do:', '  - Create the database from baseline 0', '  - Apply patch 1 (Add tags)'], $lines);

        $lines = [];
        $this->assertSame(0, Cli::Run(['upgrade'], $schema, $connect, fn(PDO $pdo) => Backup::Sqlite($pdo, $file, "$this->dir/backups"), $out));
        $this->assertSame(['  Created the database from baseline 0.', '  Applied patch 1 (Add tags).', 'Done.'], $lines);

        $lines = [];
        Cli::Run(['new', 'add', 'colour'], $schema, null, null, $out);
        $this->assertStringEndsWith('migrations/0002_add_colour.sql', $lines[0]);
        file_put_contents("$this->dir/database/migrations/0002_add_colour.sql", "ALTER TABLE notes ADD COLUMN colour VARCHAR(7) NULL;\n", FILE_APPEND);

        $lines = [];
        Cli::Run(['upgrade'], $schema, $connect, fn(PDO $pdo) => Backup::Sqlite($pdo, $file, "$this->dir/backups"), $out);
        $this->assertStringStartsWith('  Backed up the database to', $lines[0]);
        $this->assertCount(1, glob("$this->dir/backups/app-*.sqlite"));

        $lines = [];
        $this->assertSame(0, Cli::Run(['check'], $schema, null, null, $out));
        $this->assertSame(2, Cli::Run(['frobnicate'], $schema, null, null, $out));
        $this->assertContains('Unknown command: frobnicate', $lines);
        $this->assertSame(1, Cli::Run(['init'], $schema, null, null, $out), 'init refuses a folder that has a baseline');
    }

    /** bin/phpxe-schema as people run it. */
    public function testTheStandaloneCommand(): void
    {
        $bin = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../bin/phpxe-schema');
        $dir = escapeshellarg("$this->dir/db");
        exec("$bin init --dir=$dir 2>&1", $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        exec("$bin new add notes --dir=$dir 2>&1", $out, $code);
        $patch = glob("$this->dir/db/migrations/0001_add_notes.sql")[0] ?? null;
        $this->assertNotNull($patch, implode("\n", $out));
        file_put_contents($patch, "CREATE TABLE notes (id {PK}){ENGINE};\n", FILE_APPEND);
        $sqlite = escapeshellarg("$this->dir/x.sqlite");
        $out = [];
        exec("$bin upgrade --dir=$dir --sqlite=$sqlite 2>&1", $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('Done.', end($out));
        $out = [];
        exec("$bin status --dir=$dir --sqlite=$sqlite 2>&1", $out, $code);
        $this->assertContains('Up to date.', $out);
    }

    /** Files are listed with scandir, so a schema folder inside a phar (a packed app) works. */
    public function testASchemaFolderInsideAPhar(): void
    {
        if (ini_get('phar.readonly'))
            $this->markTestSkipped('phar.readonly is on (run with -d phar.readonly=0)');
        $this->Folder();
        $phar = new \Phar("$this->dir/app.phar");
        $phar->buildFromDirectory("$this->dir/database");
        unset($phar);
        $schema = new Schema("phar://$this->dir/app.phar");
        $this->assertSame([1], array_column($schema->Read()['migrations'], 'id'));
        $pdo = self::Db();
        $schema->Upgrade($pdo);
        $this->assertContains('tags', Sql::Tables($pdo, 'sqlite'));
    }
}
