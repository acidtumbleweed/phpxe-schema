<?php

namespace Acidtumbleweed\PhpxeSchema;

/**
 * Reads a schema folder: baseline.sql, migrations/ and archive/. Lists folders with scandir (never glob), so a folder
 * inside a phar (a packed phpxe-desktop app) reads like any other.
 *
 *   baseline.sql         the COMPLETE schema as of baseline N (a line "-- @baseline N")
 *   migrations/          patches on top of it: 0001_<name>.sql, optional 0001_<name>.mysql.sql / .sqlite.sql beside it
 *   archive/<n>/         what baseline n+1 was made from: baseline n (none for an empty baseline 0) and its patches
 */
final class Files
{
    /**
     * @return array{baseline: int, baselineSql: string, migrations: list<array>, archive: array<int, array{baselineSql: ?string, migrations: list<array>}>}
     * Each migration: id, slug, name, file, sql (portable or null), variants ['mysql' => …, 'sqlite' => …], checksum.
     */
    public static function Read(string $dir): array
    {
        $baselineSql = self::ReadFile("$dir/baseline.sql");
        $baseline = self::BaselineNumber($baselineSql, "$dir/baseline.sql");

        $archive = [];
        foreach (self::Entries("$dir/archive") as $name)
        {
            if (!ctype_digit($name) || !is_dir("$dir/archive/$name"))
                continue;
            $level = (int)$name;
            $archive[$level] = [
                // Baseline 0 is usually the empty database (no file); one made with tables in it is archived too.
                'baselineSql' => $level === 0 && !is_file("$dir/archive/$name/baseline.sql") ? null : self::ReadFile("$dir/archive/$name/baseline.sql"),
                'migrations' => self::ReadMigrations("$dir/archive/$name/migrations"),
            ];
        }
        for ($level = 0; $level < $baseline; $level++)
        {
            if (!isset($archive[$level]))
                throw new SchemaException("archive/$level/ is missing from $dir: older databases couldn't be brought up to baseline $baseline.");
        }
        ksort($archive);
        return ['baseline' => $baseline, 'baselineSql' => $baselineSql, 'migrations' => self::ReadMigrations("$dir/migrations"), 'archive' => $archive];
    }

    public static function BaselineNumber(string $sql, string $file = 'baseline.sql'): int
    {
        if (!preg_match('/^--\s*@baseline\s+(\d+)\s*$/m', $sql, $m))
            throw new SchemaException("$file must start with a line \"-- @baseline N\".");
        return (int)$m[1];
    }

    /** Patches in a folder, in order: 0001_add_x.sql (+ optional 0001_add_x.mysql.sql / .sqlite.sql). */
    public static function ReadMigrations(string $dir): array
    {
        $found = [];
        foreach (self::Entries($dir) as $file)
        {
            if (!str_ends_with($file, '.sql'))
                continue;
            if (!preg_match('/^(\d{4})_([a-z0-9_]+?)(?:\.(mysql|sqlite))?\.sql$/', $file, $m))
                throw new SchemaException("$dir/$file: patch files are named like 0001_add_something.sql (or 0001_add_something.mysql.sql).");
            $id = (int)$m[1];
            $slug = $m[2];
            if (isset($found[$id]) && $found[$id]['slug'] !== $slug)
                throw new SchemaException("$dir: two different patches are numbered {$m[1]}.");
            $found[$id] ??= ['id' => $id, 'slug' => $slug, 'name' => ucfirst(str_replace('_', ' ', $slug)), 'file' => null, 'sql' => null, 'variants' => []];
            $sql = (string)file_get_contents("$dir/$file");
            if (!empty($m[3]))
                $found[$id]['variants'][$m[3]] = $sql;
            else
            {
                $found[$id]['sql'] = $sql;
                $found[$id]['file'] = $file;
            }
        }
        ksort($found);
        $expected = 1;
        foreach ($found as $id => &$migration)
        {
            if ($id !== $expected++)
                throw new SchemaException("$dir: patches must be numbered 0001, 0002 … with no gaps (found " . sprintf('%04d', $id) . ').');
            if ($migration['sql'] === null && count($migration['variants']) < 2)
                throw new SchemaException("$dir: patch " . sprintf('%04d', $id) . ' needs a plain .sql file, or both a .mysql.sql and a .sqlite.sql.');
            $migration['file'] ??= sprintf('%04d_%s.sql', $id, $migration['slug']);
            $migration['checksum'] = hash('sha256', ($migration['sql'] ?? '') . "\0" . ($migration['variants']['mysql'] ?? '') . "\0" . ($migration['variants']['sqlite'] ?? ''));
        }
        unset($migration);
        return array_values($found);
    }

    /** The SQL a patch runs on a given database. */
    public static function SqlFor(array $migration, string $driver): string
    {
        return $migration['variants'][$driver] ?? $migration['sql'];
    }

    /** @return list<string> A folder's entries, sorted (none when it doesn't exist). */
    public static function Entries(string $dir): array
    {
        if (!is_dir($dir))
            return [];
        $names = array_values(array_filter(scandir($dir) ?: [], fn(string $n) => $n !== '.' && $n !== '..'));
        sort($names, SORT_STRING);
        return $names;
    }

    private static function ReadFile(string $file): string
    {
        if (!is_readable($file))
            throw new SchemaException("$file is missing.");
        return (string)file_get_contents($file);
    }
}
