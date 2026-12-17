<?php

namespace Acidtumbleweed\PhpxeSchema\Tests;

use Acidtumbleweed\Phpxe\Assembly\AssemblyLoader;
use Acidtumbleweed\Phpxe\Compiler\Compiler;
use Acidtumbleweed\Phpxe\Compiler\CompilerConfiguration;
use Acidtumbleweed\PhpxeSchema\Schema;
use Acidtumbleweed\PhpxeSchema\Tool;
use PDO;
use PHPUnit\Framework\TestCase;

/** <schema-report>, compiled by the real phpxe compiler from this package as a plugin. */
final class ComponentTest extends TestCase
{
    private static function Render(string $source, array $variables): string
    {
        $compiler = new Compiler((new CompilerConfiguration())->AddPlugin(__DIR__ . '/..', null, 'acidtumbleweed/phpxe-schema'));
        $loader = new AssemblyLoader(sys_get_temp_dir());
        $assembly = $compiler->Compile($source, 'test');
        foreach ($compiler->CompiledComponents() as $name => $component)
            $loader->Register("com/$name", $component);
        $ctx = $assembly->CreateContext($loader);
        foreach ($variables as $name => $value)
            $ctx->Set($name, $value);
        return $ctx->Render();
    }

    private static function Report(bool $upgrade): array
    {
        $dir = sys_get_temp_dir() . '/phpxe-schema-component-' . bin2hex(random_bytes(4));
        Tool::Init($dir, 'CREATE TABLE notes (id {PK}, title TEXT){ENGINE};');
        $schema = new Schema($dir);
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($upgrade)
            $schema->Upgrade($pdo);
        $status = $schema->Status($pdo);
        unlink("$dir/baseline.sql");
        unlink("$dir/migrations/.gitkeep");
        rmdir("$dir/migrations");
        rmdir($dir);
        return $status;
    }

    public function testAnUpToDateDatabase(): void
    {
        $html = self::Render('<schema-report status="{status}" id="db" />', ['status' => self::Report(true)]);
        $this->assertStringContainsString('<section class="schema-report is-current" id="db">', $html);
        $this->assertStringContainsString('Up to date: baseline 0.', $html);
        $this->assertStringContainsString('<td>Baseline 0 (installed)</td>', $html);
        $this->assertStringNotContainsString('An upgrade would', $html);
    }

    public function testAnEmptyDatabaseListsWhatAnUpgradeDoes(): void
    {
        $html = self::Render('<schema-report status="{status}" />', ['status' => self::Report(false)]);
        $this->assertStringContainsString('<section class="schema-report">', $html);
        $this->assertStringContainsString('The database is empty: an upgrade creates it from baseline 0.', $html);
        $this->assertStringContainsString('<li>Create the database from baseline 0</li>', $html);
        $this->assertStringNotContainsString('History', $html);
    }

    public function testAnEmptyHistoryBesideTablesIsNamed(): void
    {
        $status = self::Report(false);
        $status['database'] = ['state' => 'unknown', 'history' => 'empty', 'tables' => 3];
        $status['todo'] = [];
        $html = self::Render('<schema-report status="{status}" />', ['status' => $status]);
        $this->assertStringContainsString('The database has tables, but its schema record is empty.', $html);
        $status['database'] = ['state' => 'unknown'];
        $html = self::Render('<schema-report status="{status}" />', ['status' => $status]);
        $this->assertStringContainsString('The database has tables but no schema record.', $html);
    }

    public function testWarningsAreEscaped(): void
    {
        $status = self::Report(true);
        $status['warnings'] = ['<b>careful</b>'];
        $html = self::Render('<schema-report status="{status}" />', ['status' => $status]);
        $this->assertStringContainsString('<li>&lt;b&gt;careful&lt;/b&gt;</li>', $html);
    }
}
