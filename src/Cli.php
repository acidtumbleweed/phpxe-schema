<?php

namespace Acidtumbleweed\PhpxeSchema;

use PDO;

/**
 * The schema commands, for an app's own command line (`php bin/app schema …`) or bin/phpxe-schema:
 *
 *   status          where the database stands (changes nothing)
 *   upgrade         apply what's pending (backed up first when a backup is given)
 *   check           check the files in memory (touches no database)
 *   new "what"      the next empty patch file
 *   cut             fold the patches into the next baseline (right before merging to main)
 *   init            start a schema folder with an empty baseline 0
 *
 * status and upgrade need a database: `$connect` gives one (null = those two say so).
 */
final class Cli
{
    public const COMMANDS = [
        'status' => 'Where the database stands (changes nothing)',
        'upgrade' => 'Apply the pending steps to the database',
        'check' => 'Check the schema files (in memory; touches no database)',
        'new' => 'Create the next patch: new "what it does"',
        'cut' => 'Fold the patches into the next baseline (right before merging to main)',
        'init' => 'Start a schema folder with an empty baseline 0',
    ];

    /**
     * @param list<string> $args The command and its arguments: ['new', 'add', 'tags'].
     * @param callable|null $connect fn(): PDO
     * @param callable|null $backup fn(PDO): ?string, before an upgrade changes an existing database
     * @param callable|null $out fn(string): one line of output (default: echo)
     * @return int The exit code.
     */
    public static function Run(array $args, Schema $schema, ?callable $connect = null, ?callable $backup = null, ?callable $out = null): int
    {
        $out ??= static function (string $line): void { echo $line, "\n"; };
        $command = array_shift($args) ?? 'help';
        try
        {
            switch ($command)
            {
                case 'status':
                    $pdo = self::Connect($connect, $command);
                    $status = $schema->Status($pdo);
                    foreach (self::StatusLines($status, Sql::Driver($pdo), $schema) as $line)
                        $out($line);
                    return $status['warnings'] ? 1 : 0;

                case 'upgrade':
                    $pdo = self::Connect($connect, $command);
                    $result = $schema->Upgrade($pdo, $backup ? fn() => $backup($pdo) : null, fn(string $m) => $out("  $m"));
                    $out($result['steps'] ? 'Done.' : 'Already up to date.');
                    return 0;

                case 'check':
                    $result = (new Tool($schema))->Check();
                    foreach ($result['lines'] as $line)
                        $out("  $line");
                    return $result['ok'] ? 0 : 1;

                case 'new':
                    $out('Created ' . (new Tool($schema))->NewPatch(implode(' ', $args)));
                    return 0;

                case 'cut':
                    foreach ((new Tool($schema))->Cut() as $line)
                        $out("  $line");
                    return 0;

                case 'init':
                    $out('Created ' . Tool::Init($schema->directory));
                    return 0;

                case 'help':
                case '--help':
                case '-h':
                    foreach (self::Help($schema) as $line)
                        $out($line);
                    return 0;
            }
            $out("Unknown command: $command");
            foreach (self::Help($schema) as $line)
                $out($line);
            return 2;
        }
        catch (SchemaException $e)
        {
            $out($e->getMessage());
            return 1;
        }
    }

    /** @return list<string> A status (Schema::Status) as lines for a terminal or a log. */
    public static function StatusLines(array $status, string $driver, Schema $schema): array
    {
        $d = $status['database'];
        $lines = ["Schema files: baseline {$status['files']['baseline']}, " . count($status['files']['pending']) . ' pending patch(es).'];
        $lines[] = "Database ($driver): " . match ($d['state'])
        {
            'tracked' => "baseline {$d['baseline']}, patches applied: " . (implode(', ', array_keys($d['applied'])) ?: 'none'),
            'legacy' => ($schema->legacy?->Describe() ?? 'made before schema_history') . ' (will be adopted)',
            'empty' => 'empty',
            default => ($d['history'] ?? null) === 'empty'
                ? "an empty schema_history beside {$d['tables']} other table(s)"
                : 'unknown tables, no schema record',
        } . '.';
        if ($status['todo'])
        {
            $lines[] = 'To do:';
            foreach ($status['todo'] as $todo)
                $lines[] = "  - $todo";
        }
        elseif ($status['upToDate'])
            $lines[] = 'Up to date.';
        else
            $lines[] = "An upgrade won't touch it (see the warning).";
        foreach ($status['warnings'] as $warning)
            $lines[] = "Warning: $warning";
        return $lines;
    }

    /** @return list<string> */
    public static function Help(Schema $schema): array
    {
        $lines = ["Usage: {$schema->command} <command>", ''];
        foreach (self::COMMANDS as $name => $what)
            $lines[] = sprintf('  %-9s %s', $name, $what);
        return $lines;
    }

    private static function Connect(?callable $connect, string $command): PDO
    {
        if (!$connect)
            throw new SchemaException("`$command` needs a database: give --sqlite=<file> or --dsn=<dsn>.");
        $pdo = $connect();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }
}
