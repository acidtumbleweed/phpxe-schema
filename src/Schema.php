<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * An app's database schema: a baseline, patches on top of it, and an archive (see Files), applied to a database.
 *
 *   $schema = new Schema(__DIR__ . '/database', app: 'xepress', command: 'php bin/xepress schema');
 *   $schema->Upgrade($pdo, backup: fn() => Backup::Sqlite($pdo, $file, $dir));
 *
 * Each database records itself in schema_history, one row per step: (baseline, migration, name, checksum,
 * applied_at); migration 0 = a baseline.
 *
 * Upgrading:
 *   empty    -> the baseline, then the pending patches
 *   legacy   -> made before the app used this (an `ILegacy` says how to tell and which of archive/0's patches it has):
 *               those are recorded, then it catches up like any older database
 *   older baseline n -> any of archive/n's patches it's missing, then it IS baseline n+1; repeat
 *   current  -> the patches it hasn't had
 */
final class Schema
{
    public const HISTORY_SQL = 'CREATE TABLE schema_history (
        baseline   INTEGER      NOT NULL,
        migration  INTEGER      NOT NULL,
        name       VARCHAR(200) NOT NULL,
        checksum   VARCHAR(64)  NULL,
        applied_at VARCHAR(19)  NOT NULL,
        PRIMARY KEY (baseline, migration)
    ){ENGINE}';

    /** @var (\Closure(): string)|null */
    private ?\Closure $clock;

    /**
     * @param string $directory The schema folder (baseline.sql, migrations/, archive/).
     * @param string $app The app's name, in messages ("doesn't look like an xepress database").
     * @param string $command How people run the tool, in messages and cut's header ("php bin/xepress schema").
     * @param callable|null $clock fn(): string = now as UTC "Y-m-d H:i:s" (tests and frozen clocks).
     */
    public function __construct(
        public readonly string $directory,
        public readonly string $app = 'this app',
        public readonly string $command = 'vendor/bin/phpxe-schema',
        public readonly ?ILegacy $legacy = null,
        ?callable $clock = null,
    )
    {
        $this->clock = $clock ? \Closure::fromCallable($clock) : null;
    }

    /** What the files say: see Files::Read. */
    public function Read(): array
    {
        return Files::Read($this->directory);
    }

    // region Where a database stands

    /**
     * @return array{state: string, baseline?: int, applied?: array<int, string|null>, versions?: list<int>, history?: string, tables?: int}
     *   empty | legacy (versions = the archive/0 patches it has) | tracked (applied = this baseline's patches:
     *   id => checksum) | unknown (history = 'empty' when an empty schema_history sits beside other tables, and
     *   tables = how many: a first install that stopped part way)
     */
    public function State(PDO $pdo, ?string $driver = null): array
    {
        $driver ??= Sql::Driver($pdo);
        $tables = Sql::Tables($pdo, $driver);
        $emptyHistory = false;
        if (in_array('schema_history', $tables, true))
        {
            $rows = $pdo->query('SELECT baseline, migration, checksum FROM schema_history')->fetchAll(PDO::FETCH_ASSOC);
            if ($rows)
            {
                $baseline = max(array_map(fn($r) => (int)$r['baseline'], $rows));
                $applied = [];
                foreach ($rows as $r)
                {
                    if ((int)$r['baseline'] === $baseline && (int)$r['migration'] > 0)
                        $applied[(int)$r['migration']] = $r['checksum'];
                }
                ksort($applied);
                return ['state' => 'tracked', 'baseline' => $baseline, 'applied' => $applied];
            }
            // No rows: a first install that stopped before it recorded its baseline (MySQL keeps every table it made
            // before the error), or a history someone emptied. It counts as no history at all, so a database with
            // nothing else in it is simply empty.
            $emptyHistory = true;
            $tables = array_values(array_diff($tables, ['schema_history']));
        }
        if ($tables && $this->legacy)
        {
            $versions = $this->legacy->Detect($pdo, $driver, $tables);
            if ($versions !== null)
                return ['state' => 'legacy', 'versions' => $versions];
        }
        if (!$tables)
            return ['state' => 'empty'];
        return $emptyHistory ? ['state' => 'unknown', 'history' => 'empty', 'tables' => count($tables)] : ['state' => 'unknown'];
    }

    /** What the files say, where the database stands, what an upgrade would do, warnings and the history. */
    public function Status(PDO $pdo, ?string $driver = null): array
    {
        $driver ??= Sql::Driver($pdo);
        $files = $this->Read();
        $state = $this->State($pdo, $driver);
        $todo = [];
        $warnings = [];
        if ($state['state'] === 'empty')
        {
            $todo[] = "Create the database from baseline {$files['baseline']}";
            foreach ($files['migrations'] as $m)
                $todo[] = "Apply patch {$m['id']} ({$m['name']})";
        }
        elseif ($state['state'] === 'legacy')
        {
            $todo[] = 'Record ' . $this->legacy->Describe() . ($state['versions'] ? ' (patches ' . implode(', ', $state['versions']) . ')' : '') . ' as baseline 0';
            if ($files['baseline'] > 0)
                $todo[] = "Catch up to baseline {$files['baseline']} through archive/";
            foreach ($files['migrations'] as $m)
                $todo[] = "Apply patch {$m['id']} ({$m['name']})";
        }
        elseif ($state['state'] === 'tracked')
        {
            if ($state['baseline'] > $files['baseline'])
                $warnings[] = "The database is on baseline {$state['baseline']}, newer than these files (baseline {$files['baseline']}). Update the code.";
            else
            {
                for ($level = $state['baseline']; $level < $files['baseline']; $level++)
                {
                    foreach ($files['archive'][$level]['migrations'] as $m)
                    {
                        if ($level !== $state['baseline'] || !array_key_exists($m['id'], $state['applied']))
                            $todo[] = "Apply archived patch {$m['id']} of baseline $level ({$m['name']})";
                    }
                    $todo[] = 'Reach baseline ' . ($level + 1);
                }
                $current = $state['baseline'] === $files['baseline'];
                foreach ($files['migrations'] as $m)
                {
                    if (!$current || !array_key_exists($m['id'], $state['applied']))
                        $todo[] = "Apply patch {$m['id']} ({$m['name']})";
                    elseif ($state['applied'][$m['id']] !== null && $state['applied'][$m['id']] !== $m['checksum'])
                        $warnings[] = "Patch {$m['id']} ({$m['name']}) has changed since this database applied it. Changes to an applied patch are NOT re-run: write a new patch instead (or rebuild your dev database).";
                }
                if ($current)
                {
                    $unknown = array_diff(array_keys($state['applied']), array_column($files['migrations'], 'id'));
                    if ($unknown)
                        $warnings[] = 'The database has patch(es) ' . implode(', ', $unknown) . " of baseline {$files['baseline']} that these files don't. Update the code.";
                }
            }
        }
        else
            $warnings[] = $this->Unknown($state);

        $history = in_array('schema_history', Sql::Tables($pdo, $driver), true)
            ? $pdo->query('SELECT baseline, migration, name, applied_at FROM schema_history ORDER BY baseline, migration')->fetchAll(PDO::FETCH_ASSOC)
            : [];
        return [
            'files' => ['baseline' => $files['baseline'], 'pending' => array_map(fn($m) => ['id' => $m['id'], 'name' => $m['name'], 'file' => $m['file']], $files['migrations'])],
            'database' => $state,
            'todo' => $todo,
            'warnings' => $warnings,
            'history' => $history,
            'upToDate' => !$todo && $state['state'] === 'tracked',
        ];
    }

    /** True when Upgrade() would change something: cheap enough to ask on every request. */
    public function NeedsUpgrade(PDO $pdo, ?string $driver = null): bool
    {
        $files = $this->Read();
        $state = $this->State($pdo, $driver);
        if ($state['state'] !== 'tracked')
            return true;
        if ($state['baseline'] !== $files['baseline'])
            return true;
        return (bool)array_diff(array_column($files['migrations'], 'id'), array_keys($state['applied']));
    }

    // endregion

    // region Bringing a database up to date

    /**
     * Safe to call any time: does nothing when there's nothing to do.
     *
     * @param callable|null $backup fn(): ?string (the backup's path), called once before changing an existing database
     * @param callable|null $log fn(string)
     * @return array{baseline: int, installed: bool, steps: list<string>, backup: ?string}
     */
    public function Upgrade(PDO $pdo, ?callable $backup = null, ?callable $log = null, ?string $driver = null): array
    {
        $driver ??= Sql::Driver($pdo);
        $files = $this->Read();
        $log ??= static fn(string $m) => null;
        $steps = [];
        $say = function (string $m) use (&$steps, $log) {
            $steps[] = $m;
            $log($m);
        };
        $record = function (int $baseline, int $migration, string $name, ?string $checksum) use ($pdo) {
            $pdo->prepare('INSERT INTO schema_history (baseline, migration, name, checksum, applied_at) VALUES (?, ?, ?, ?, ?)')
                ->execute([$baseline, $migration, $name, $checksum, $this->Now()]);
        };

        $state = $this->State($pdo, $driver);

        if ($state['state'] === 'empty')
        {
            self::Step($pdo, $driver, function () use ($pdo, $driver, $files, $record) {
                self::CreateHistory($pdo, $driver);
                Sql::Exec($pdo, $driver, $files['baselineSql']);
                $record($files['baseline'], 0, "Baseline {$files['baseline']} (installed)", null);
            });
            $say("Created the database from baseline {$files['baseline']}.");
            foreach ($files['migrations'] as $m)
            {
                self::Apply($pdo, $driver, $m, $files['baseline'], $record);
                $say("Applied patch {$m['id']} ({$m['name']}).");
            }
            return ['baseline' => $files['baseline'], 'installed' => true, 'steps' => $steps, 'backup' => null];
        }

        if ($state['state'] === 'unknown')
            throw new SchemaException($this->Unknown($state));

        if ($state['state'] === 'tracked')
        {
            if ($state['baseline'] > $files['baseline'])
                throw new SchemaException("This database is on baseline {$state['baseline']}, newer than this copy of {$this->app} (baseline {$files['baseline']}). Update the code.");
            if ($state['baseline'] === $files['baseline'])
            {
                $unknown = array_diff(array_keys($state['applied']), array_column($files['migrations'], 'id'));
                if ($unknown)
                    throw new SchemaException('This database has patch(es) ' . implode(', ', $unknown) . " of baseline {$files['baseline']} that this copy of {$this->app} doesn't. Update the code.");
                $pending = array_filter($files['migrations'], fn($m) => !array_key_exists($m['id'], $state['applied']));
                if (!$pending)
                    return ['baseline' => $files['baseline'], 'installed' => false, 'steps' => [], 'backup' => null];
            }
        }

        // Something will change: back up first.
        $backupFile = $backup ? $backup() : null;
        if ($backupFile)
            $say("Backed up the database to $backupFile.");

        if ($state['state'] === 'legacy')
        {
            $archived = $files['archive'][0]['migrations'] ?? [];
            if ($files['baseline'] === 0)
                $archived = $files['migrations'];
            $legacy = $this->legacy;
            self::Step($pdo, $driver, function () use ($pdo, $driver, $state, $archived, $record, $legacy) {
                self::CreateHistory($pdo, $driver);
                foreach ($state['versions'] as $version)
                {
                    $m = $archived[$version - 1] ?? null;
                    $record(0, $version, ($m['name'] ?? "Patch $version") . ' (adopted)', $m['checksum'] ?? null);
                }
                if (!$state['versions'])
                    $record(0, 0, 'Baseline 0 (adopted)', null);
                $legacy->Finish($pdo, $driver);
            });
            $say('Adopted ' . $legacy->Describe() . ($state['versions'] ? ' (patches ' . implode(', ', $state['versions']) . ')' : '') . ' as baseline 0.');
            $state = $this->State($pdo, $driver);
        }

        while ($state['baseline'] < $files['baseline'])
        {
            $level = $state['baseline'];
            foreach ($files['archive'][$level]['migrations'] as $m)
            {
                if (array_key_exists($m['id'], $state['applied']))
                    continue;
                self::Apply($pdo, $driver, $m, $level, $record);
                $say("Applied archived patch {$m['id']} of baseline $level ({$m['name']}).");
            }
            $record($level + 1, 0, 'Baseline ' . ($level + 1) . " (reached from baseline $level)", null);
            $say('Now on baseline ' . ($level + 1) . '.');
            $state = $this->State($pdo, $driver);
        }

        foreach ($files['migrations'] as $m)
        {
            if (array_key_exists($m['id'], $state['applied']))
                continue;
            self::Apply($pdo, $driver, $m, $files['baseline'], $record);
            $say("Applied patch {$m['id']} ({$m['name']}).");
        }
        return ['baseline' => $files['baseline'], 'installed' => false, 'steps' => $steps, 'backup' => $backupFile];
    }

    private static function Apply(PDO $pdo, string $driver, array $m, int $baseline, callable $record): void
    {
        self::Step($pdo, $driver, function () use ($pdo, $driver, $m, $baseline, $record) {
            Sql::Exec($pdo, $driver, Files::SqlFor($m, $driver));
            $record($baseline, $m['id'], $m['name'], $m['checksum']);
        });
    }

    /**
     * One step, all or nothing where the database allows it. SQLite: a transaction. MySQL commits every CREATE/ALTER
     * on its own, so a failing patch can be left half-applied there: check patches first and back up.
     */
    private static function Step(PDO $pdo, string $driver, callable $work): void
    {
        if ($driver !== 'sqlite')
        {
            $work();
            return;
        }
        $pdo->beginTransaction();
        try
        {
            $work();
            $pdo->commit();
        }
        catch (\Throwable $e)
        {
            $pdo->rollBack();
            throw $e;
        }
    }

    // endregion

    private function Unknown(array $state): string
    {
        if (($state['history'] ?? null) === 'empty')
            return "This database's schema_history table is empty, but it has {$state['tables']} other table(s): a first install that stopped part way (MySQL keeps the tables it made before the error), or a history that was emptied. For a new install, start again with an empty database; otherwise restore a backup.";
        return "This database has tables but no schema_history table: it doesn't look like a {$this->app} database.";
    }

    /** Creates schema_history, unless an empty one is already there (State() counts that as none). */
    private static function CreateHistory(PDO $pdo, string $driver): void
    {
        if (!in_array('schema_history', Sql::Tables($pdo, $driver), true))
            Sql::Exec($pdo, $driver, self::HISTORY_SQL);
    }

    private function Now(): string
    {
        return $this->clock ? ($this->clock)() : gmdate('Y-m-d H:i:s');
    }
}
