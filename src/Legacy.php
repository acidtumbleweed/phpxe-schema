<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * An `ILegacy` from closures, with two common cases ready:
 *   Legacy::Tables([...], [1])                        exactly these tables = it has archive/0's patch 1
 *   Legacy::VersionTable('migrations', 'version', …)  an old numbered migrations table: version n = patch n; dropped
 */
final class Legacy implements ILegacy
{
    /**
     * @param \Closure(PDO, string, list<string>): ?list<int> $detect
     * @param \Closure(PDO, string): void|null $finish
     */
    public function __construct(private string $description, private \Closure $detect, private ?\Closure $finish = null)
    {
    }

    /**
     * A database whose tables are exactly $tables (made by the app's old CREATE TABLE IF NOT EXISTS code) has
     * archive/0's patches $patches.
     *
     * @param list<string> $tables
     * @param list<int> $patches
     */
    public static function Tables(array $tables, array $patches = [1], string $description = 'the existing tables'): self
    {
        return new self($description, function (PDO $pdo, string $driver, array $found) use ($tables, $patches): ?array {
            return $found && !array_diff($tables, $found) && !array_diff($found, $tables) ? $patches : null;
        });
    }

    /**
     * A table of applied version numbers (or names starting with one, like "001_initial"): version n = archive/0's
     * patch n. $alsoNeeds = tables that must exist too, so another app's table of that name isn't mistaken for it.
     * The old table is dropped once recorded.
     *
     * @param list<string> $alsoNeeds
     */
    public static function VersionTable(string $table, string $column = 'version', array $alsoNeeds = [], ?string $description = null): self
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column))
            throw new SchemaException("Not a table or column name: $table.$column");
        return new self(
            $description ?? "the tables recorded in $table",
            function (PDO $pdo, string $driver, array $found) use ($table, $column, $alsoNeeds): ?array {
                if (!in_array($table, $found, true) || array_diff($alsoNeeds, $found))
                    return null;
                $versions = [];
                foreach ($pdo->query("SELECT $column FROM $table")->fetchAll(PDO::FETCH_COLUMN) as $v)
                {
                    if (preg_match('/^\d+/', (string)$v, $m))
                        $versions[] = (int)$m[0];
                }
                sort($versions);
                return array_values(array_unique($versions));
            },
            fn(PDO $pdo) => $pdo->exec("DROP TABLE $table"),
        );
    }

    public function Detect(PDO $pdo, string $driver, array $tables): ?array
    {
        return ($this->detect)($pdo, $driver, $tables);
    }

    public function Describe(): string
    {
        return $this->description;
    }

    public function Finish(PDO $pdo, string $driver): void
    {
        if ($this->finish)
            ($this->finish)($pdo, $driver);
    }
}
