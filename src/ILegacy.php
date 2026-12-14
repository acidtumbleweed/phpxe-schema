<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * A database made before the app used phpxe-schema (no schema_history): how to recognise it and which of
 * archive/0's patches it already has. Upgrade records those as applied, calls Finish (e.g. to drop an old migrations
 * table), then catches the database up like any older one. `Legacy` is a ready-made one.
 */
interface ILegacy
{
    /**
     * @param list<string> $tables The database's tables (there is no schema_history).
     * @return list<int>|null The archive/0 patch ids it already has, or null when it isn't one.
     */
    public function Detect(PDO $pdo, string $driver, array $tables): ?array;

    /** What it is, for messages: "the tables made by xepress 0.1". */
    public function Describe(): string;

    /** Tidies up once its patches are recorded (inside the same step). */
    public function Finish(PDO $pdo, string $driver): void;
}
