<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * SQL written once for SQLite and MySQL, with placeholders:
 *   {PK}      an auto-increment primary key column
 *   {ENGINE}  table options (MySQL: InnoDB, utf8mb4; SQLite: nothing)
 * and split into statements on ';' outside quotes and comments.
 */
final class Sql
{
    public const DRIVERS = ['sqlite', 'mysql'];

    private const PLACEHOLDERS = [
        'sqlite' => ['{PK}' => 'INTEGER PRIMARY KEY AUTOINCREMENT', '{ENGINE}' => ''],
        'mysql' => ['{PK}' => 'BIGINT AUTO_INCREMENT PRIMARY KEY', '{ENGINE}' => ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'],
    ];

    /** The driver a connection uses: sqlite or mysql (anything else is refused). */
    public static function Driver(PDO $pdo): string
    {
        $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($driver, self::DRIVERS, true))
            throw new SchemaException("phpxe-schema works with SQLite and MySQL, not $driver.");
        return $driver;
    }

    public static function Render(string $sql, string $driver): string
    {
        return strtr($sql, self::PLACEHOLDERS[$driver] ?? self::PLACEHOLDERS['sqlite']);
    }

    /** Placeholders back in: used by `cut` on the SQL SQLite stored. */
    public static function Unrender(string $sql): string
    {
        return str_ireplace('INTEGER PRIMARY KEY AUTOINCREMENT', '{PK}', $sql);
    }

    /**
     * Splits a script into statements on ';', ignoring ones inside quotes and comments. Statements that are only
     * comments are left out. (Triggers with BEGIN … END bodies aren't supported: keep them out of patches.)
     *
     * @return list<string>
     */
    public static function Statements(string $sql): array
    {
        $out = [];
        $buffer = '';
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++)
        {
            $c = $sql[$i];
            $next = $sql[$i + 1] ?? '';
            if ($c === '-' && $next === '-')
            {
                $end = strpos($sql, "\n", $i);
                $end = $end === false ? $length : $end;
                $buffer .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($c === '/' && $next === '*')
            {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $buffer .= substr($sql, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`')
            {
                $j = $i + 1;
                while ($j < $length)
                {
                    if ($sql[$j] === $c)
                    {
                        if (($sql[$j + 1] ?? '') === $c)   // a doubled quote
                        {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    $j++;
                }
                $buffer .= substr($sql, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($c === ';')
            {
                $out[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $c;
        }
        $out[] = $buffer;

        return array_values(array_filter(array_map('trim', $out), static function (string $statement): bool {
            return trim((string)preg_replace(['#/\*.*?\*/#s', '/--[^\n]*/'], '', $statement)) !== '';
        }));
    }

    /** Runs a script (placeholders filled in for $driver), statement by statement. */
    public static function Exec(PDO $pdo, string $driver, string $sql): void
    {
        foreach (self::Statements(self::Render($sql, $driver)) as $statement)
            $pdo->exec($statement);
    }

    /** @return list<string> The database's tables. */
    public static function Tables(PDO $pdo, string $driver): array
    {
        $sql = $driver === 'mysql'
            ? 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()'
            : "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'";
        return $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    }
}
