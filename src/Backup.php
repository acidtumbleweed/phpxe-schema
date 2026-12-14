<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/** Backups before an upgrade changes a database. MySQL ones are the app's own business (mysqldump, the host's tools). */
final class Backup
{
    /**
     * Copies an SQLite database file (consistent, even while in use) into $dir as <name>-<UTC time>.sqlite.
     * Returns the backup's path, or null for an in-memory or missing database.
     */
    public static function Sqlite(PDO $pdo, string $dbFile, string $dir): ?string
    {
        if ($dbFile === ':memory:' || $dbFile === '' || !is_file($dbFile))
            return null;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true))
            throw new SchemaException("Can't create $dir for the backup.");
        $name = pathinfo($dbFile, PATHINFO_FILENAME);
        $stamp = gmdate('Ymd-His');
        $target = "$dir/$name-$stamp.sqlite";
        for ($n = 2; is_file($target); $n++)
            $target = "$dir/$name-$stamp-$n.sqlite";
        $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
        return $target;
    }
}
