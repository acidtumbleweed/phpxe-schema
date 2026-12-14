<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * Developer tools for a schema folder: check, cut, new. Check and cut build throwaway SQLite databases in memory, so
 * they need no server and never touch a real database.
 *
 * How `cut` makes the new baseline: it does NOT merge SQL text. It builds the database (current baseline, then every
 * pending patch) in memory and writes out SQLite's own record of it: the exact CREATE statement of every table and
 * index, kept up to date by every ALTER. Running those statements makes exactly the database the patches made, and
 * the check at the end proves it.
 */
final class Tool
{
    public function __construct(private Schema $schema)
    {
    }

    /** @return array{ok: bool, lines: list<string>} */
    public function Check(): array
    {
        if (!extension_loaded('pdo_sqlite'))
            return ['ok' => false, 'lines' => ['✗ check needs PHP\'s pdo_sqlite extension (it builds the database in memory).']];
        $lines = [];
        $ok = true;
        $pass = function (string $m) use (&$lines) { $lines[] = "✓ $m"; };
        $fail = function (string $m, array $details = []) use (&$lines, &$ok) {
            $ok = false;
            $lines[] = "✗ $m";
            foreach ($details as $d)
                $lines[] = "    $d";
        };

        try
        {
            $s = $this->schema->Read();
        }
        catch (SchemaException $e)
        {
            return ['ok' => false, 'lines' => ['✗ ' . $e->getMessage()]];
        }
        $pass(sprintf('files present and well named: baseline %d, %d pending patch(es), archive %s',
            $s['baseline'], count($s['migrations']), $s['archive'] ? implode(', ', array_keys($s['archive'])) : '(none)'));

        $fromBaseline = self::Build([['label' => "baseline {$s['baseline']}", 'sql' => $s['baselineSql']]]);
        if (isset($fromBaseline['error']))
        {
            $fail("baseline.sql doesn't run: {$fromBaseline['error']}");
            return ['ok' => false, 'lines' => $lines];
        }
        $pass('baseline.sql builds a database (' . count($fromBaseline['shape']) . ' tables)');

        if ($s['baseline'] > 0)
        {
            $level = $s['baseline'] - 1;
            $archived = $s['archive'][$level];
            $fromArchive = self::Build(self::StepsOf($archived['baselineSql'], $archived['migrations'], $level, 'archived '));
            $source = ($archived['baselineSql'] === null ? 'an empty database' : "baseline $level") . ' + its ' . count($archived['migrations']) . ' archived patch(es)';
            if (isset($fromArchive['error']))
                $fail("archive/$level doesn't run: {$fromArchive['error']}");
            else
            {
                $diff = self::Compare($fromArchive['shape'], $fromBaseline['shape']);
                $diff ? $fail("baseline {$s['baseline']} is NOT the same as $source:", $diff) : $pass("baseline {$s['baseline']} matches $source exactly");
            }
        }

        if ($s['migrations'])
        {
            $withPatches = self::Build(self::StepsOf($s['baselineSql'], $s['migrations'], $s['baseline'], ''));
            isset($withPatches['error'])
                ? $fail("the pending patches don't apply: {$withPatches['error']}")
                : $pass(count($s['migrations']) . " pending patch(es) apply cleanly on top of baseline {$s['baseline']}");
            foreach ($s['migrations'] as $m)
            {
                if (isset($m['variants']['mysql']))
                    $lines[] = "! patch {$m['id']} has a MySQL variant: it can't be checked here. Test it on a MySQL copy.";
            }
        }
        $lines[] = $ok ? 'All good.' : 'Problems found: see above.';
        return ['ok' => $ok, 'lines' => $lines];
    }

    /**
     * Makes baseline N+1 from baseline N and its patches, archives those, and empties migrations/.
     *
     * @return list<string> What was done.
     */
    public function Cut(): array
    {
        $dir = $this->schema->directory;
        $s = $this->schema->Read();
        if (!$s['migrations'])
            throw new SchemaException('There are no patches in migrations/ to cut into a new baseline.');
        $before = $this->Check();
        if (!$before['ok'])
            throw new SchemaException("Fix the schema files first:\n  " . implode("\n  ", $before['lines']));

        $built = self::Build(self::StepsOf($s['baselineSql'], $s['migrations'], $s['baseline'], ''), true);
        if (isset($built['error']))
            throw new SchemaException($built['error']);
        /** @var PDO $db */
        $db = $built['db'];
        $objects = $db->query("SELECT type, name, sql FROM sqlite_master
            WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' AND name <> 'schema_history'
            ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);

        $next = $s['baseline'] + 1;
        $names = implode(', ', array_map(fn($m) => sprintf('%04d %s', $m['id'], $m['name']), $s['migrations']));
        $from = $s['baseline'] === 0 && !Sql::Statements($s['baselineSql']) ? 'an empty database' : "baseline {$s['baseline']}";
        $out = "-- @baseline $next\n"
            . "-- {$this->schema->app}: the COMPLETE schema as of baseline $next. A fresh install runs this file (then any\n"
            . "-- patches in migrations/), and nothing from the past.\n"
            . "--\n"
            . "-- Made by `{$this->schema->command} cut` on " . gmdate('Y-m-d') . " from $from + patches:\n"
            . "--   $names\n"
            . "-- Explanations go INSIDE each CREATE TABLE so they survive the next cut.\n";
        foreach ($objects as $o)
        {
            $sql = Sql::Unrender(rtrim($o['sql']));
            if ($o['type'] === 'table')
                $sql .= '{ENGINE}';
            $out .= "\n$sql;\n";
        }

        // Archive the old baseline and its patches, then write the new baseline.
        $archive = "$dir/archive/{$s['baseline']}";
        if (Files::Entries($archive))
            throw new SchemaException("$archive already exists and isn't empty.");
        if (!is_dir("$archive/migrations") && !@mkdir("$archive/migrations", 0775, true))
            throw new SchemaException("Can't create $archive/migrations.");
        if ($s['baseline'] > 0 || Sql::Statements($s['baselineSql']))
            copy("$dir/baseline.sql", "$archive/baseline.sql");
        foreach (Files::Entries("$dir/migrations") as $file)
        {
            if (str_ends_with($file, '.sql'))
                rename("$dir/migrations/$file", "$archive/migrations/$file");
        }
        file_put_contents("$dir/baseline.sql", $out);

        $done = [
            "Wrote baseline $next (" . count(array_filter($objects, fn($o) => $o['type'] === 'table')) . ' tables).',
            "Archived baseline {$s['baseline']} and its " . count($s['migrations']) . " patch(es) to archive/{$s['baseline']}/.",
            'migrations/ is now empty.',
        ];
        $after = $this->Check();
        foreach ($after['lines'] as $line)
            $done[] = $line;
        if (!$after['ok'])
            throw new SchemaException("The new baseline failed its check (the files are left as they are for you to inspect):\n" . implode("\n", $done));
        if (array_filter($s['migrations'], fn($m) => isset($m['variants']['mysql'])))
            $done[] = '! Some patches had MySQL variants: the new baseline was made from the SQLite versions. Try it on MySQL before shipping.';
        $done[] = 'Commit the schema folder now.';
        return $done;
    }

    /** Creates the next empty patch file. Returns its path. */
    public function NewPatch(string $what): string
    {
        $dir = $this->schema->directory;
        $slug = trim((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($what)), '_');
        if ($slug === '')
            throw new SchemaException('Give the patch a name, e.g. "add tags".');
        $s = $this->schema->Read();
        $id = count($s['migrations']) + 1;
        if (!is_dir("$dir/migrations") && !@mkdir("$dir/migrations", 0775, true))
            throw new SchemaException("Can't create $dir/migrations.");
        $file = sprintf('%s/migrations/%04d_%s.sql', $dir, $id, $slug);
        file_put_contents($file, "-- Patch $id on baseline {$s['baseline']}: " . ucfirst(str_replace('_', ' ', $slug)) . "\n"
            . "-- What it's for: ...\n"
            . "-- Portable SQL for SQLite AND MySQL ({PK}, {ENGINE} placeholders). If the two need\n"
            . '-- different SQL, add ' . basename($file, '.sql') . ".mysql.sql beside this file.\n"
            . "-- New tables: explain them INSIDE the CREATE TABLE. Never edit this once shared.\n\n");
        return $file;
    }

    /**
     * Starts a schema folder: an empty baseline 0 (or one holding $sql) and an empty migrations/. Refuses a folder
     * that already has a baseline.
     */
    public static function Init(string $dir, string $sql = ''): string
    {
        if (is_file("$dir/baseline.sql"))
            throw new SchemaException("$dir/baseline.sql already exists.");
        if (!is_dir("$dir/migrations") && !@mkdir("$dir/migrations", 0775, true))
            throw new SchemaException("Can't create $dir/migrations.");
        file_put_contents("$dir/baseline.sql", "-- @baseline 0\n"
            . "-- The COMPLETE schema as of baseline 0. Add changes as patches in migrations/ (`new \"what\"`), and fold them\n"
            . "-- into the next baseline with `cut` right before merging to main.\n"
            . ($sql !== '' ? "\n" . rtrim($sql) . "\n" : ''));
        file_put_contents("$dir/migrations/.gitkeep", '');
        return "$dir/baseline.sql";
    }

    // region Building in memory

    private static function StepsOf(?string $baselineSql, array $migrations, int $level, string $prefix): array
    {
        $steps = [];
        if ($baselineSql !== null)
            $steps[] = ['label' => "{$prefix}baseline $level", 'sql' => $baselineSql];
        foreach ($migrations as $m)
            $steps[] = ['label' => "{$prefix}patch {$m['id']} of baseline $level ({$m['name']})", 'sql' => Files::SqlFor($m, 'sqlite')];
        return $steps;
    }

    /** Builds an in-memory SQLite database from steps. */
    private static function Build(array $steps, bool $keep = false): array
    {
        $db = new PDO('sqlite::memory:');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($steps as $step)
        {
            try
            {
                Sql::Exec($db, 'sqlite', $step['sql']);
            }
            catch (\PDOException $e)
            {
                return ['error' => "{$step['label']}: {$e->getMessage()}"];
            }
        }
        return ['shape' => self::Describe($db)] + ($keep ? ['db' => $db] : []);
    }

    /** Comparable structure per table: columns, and indexes (by columns and uniqueness; named only when made by hand). */
    private static function Describe(PDO $db): array
    {
        $shape = [];
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name <> 'schema_history' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $table)
        {
            $columns = [];
            foreach ($db->query("PRAGMA table_info(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $c)
            {
                $columns[] = $c['name'] . ' ' . strtoupper((string)$c['type']) . ($c['notnull'] ? ' NOT NULL' : '')
                    . ($c['dflt_value'] !== null ? " DEFAULT {$c['dflt_value']}" : '') . ($c['pk'] ? " PRIMARY KEY({$c['pk']})" : '');
            }
            $indexes = [];
            foreach ($db->query("PRAGMA index_list(\"$table\")")->fetchAll(PDO::FETCH_ASSOC) as $i)
            {
                $on = implode(', ', array_column($db->query("PRAGMA index_info(\"{$i['name']}\")")->fetchAll(PDO::FETCH_ASSOC), 'name'));
                $indexes[] = ($i['unique'] ? 'UNIQUE ' : '') . "INDEX ($on)" . ($i['origin'] === 'c' ? " named {$i['name']}" : '');
            }
            sort($columns);
            sort($indexes);
            $shape[$table] = ['columns' => $columns, 'indexes' => $indexes];
        }
        return $shape;
    }

    private static function Compare(array $expected, array $actual): array
    {
        $lines = [];
        $tables = array_unique(array_merge(array_keys($expected), array_keys($actual)));
        sort($tables);
        foreach ($tables as $t)
        {
            if (!isset($actual[$t]))
            {
                $lines[] = "- table $t is missing from the baseline";
                continue;
            }
            if (!isset($expected[$t]))
            {
                $lines[] = "+ table $t is in the baseline but not made by the patches";
                continue;
            }
            foreach (['columns', 'indexes'] as $part)
            {
                foreach (array_diff($expected[$t][$part], $actual[$t][$part]) as $x)
                    $lines[] = "- $t: $x (missing from the baseline)";
                foreach (array_diff($actual[$t][$part], $expected[$t][$part]) as $x)
                    $lines[] = "+ $t: $x (in the baseline, not made by the patches)";
            }
        }
        return $lines;
    }

    // endregion
}
