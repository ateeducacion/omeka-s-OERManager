<?php

declare(strict_types=1);

namespace OERManager\Test\Deploy;

use OERManager\Deploy\Check;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../tools/deploy/check.php';

final class CheckTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testBytes(string $value, int $expected): void
    {
        self::assertSame($expected, Check::bytes($value));
    }

    public static function sizes(): array
    {
        return [
            'megabytes' => ['512M', 536870912],
            'lower case' => ['1g', 1073741824],
            'plain bytes' => ['1024', 1024],
            'no limit' => ['-1', -1],
            'empty' => ['', 0],
        ];
    }

    public function testHuman(): void
    {
        self::assertSame('0 B', Check::human(0));
        self::assertSame('1,5 GB', Check::human(1610612736));
    }

    #[DataProvider('configurations')]
    public function testConfigValueReadsWithoutExecuting(string $body, string|false|null $expected): void
    {
        self::assertSame($expected, Check::configValue("<?php\nreturn [{$body}];", 'base_path'));
    }

    public static function configurations(): array
    {
        return [
            'absent' => ["'other' => 'x'", null],
            'null' => ["'base_path' => null,", null],
            'literal' => ["'base_path' => '/srv/files'", '/srv/files'],
            'expression' => ["'base_path' => OMEKA_PATH . '/files'", false],
            'literal and expression' => ["'base_path' => '/srv' . \$x", false],
            'commented out' => ["// 'base_path' => '/srv/files',\n", null],
            'would stop if executed' => ["'x' => exit(9), 'base_path' => '/srv/files'", '/srv/files'],
        ];
    }

    public function testConfigValueAcceptsBothWaysOfWritingAClassName(): void
    {
        foreach (['Omeka\File\Store', 'Omeka\\\\File\\\\Store'] as $written) {
            $source = "<?php return ['aliases' => ['{$written}' => 'Cloud\Store']];";
            self::assertSame('Cloud\Store', Check::configValue($source, 'Omeka\File\Store'));
        }
    }

    public function testVocabulary(): void
    {
        $uri = Check::VOCABULARIES['schema'];
        self::assertSame(Check::INFO, Check::vocabulary('schema', [])[0]);
        self::assertSame(Check::OK, Check::vocabulary('schema', ['schema' => $uri])[0]);
        self::assertSame(Check::BLOCK, Check::vocabulary('schema', ['schema' => 'http://schema.org/'])[0]);
        self::assertSame(Check::BLOCK, Check::vocabulary('schema', ['sdo' => $uri])[0]);
    }

    public function testModule(): void
    {
        $installed = ['active' => true, 'version' => '1.0.5'];
        self::assertSame([Check::INFO, 'activo · 1.0.5'], Check::module($installed, '1.0.5'));
        self::assertSame(Check::WARN, Check::module($installed, '1.0.9')[0]);
        self::assertSame(Check::WARN, Check::module($installed, null)[0]);
        self::assertSame(Check::WARN, Check::module($installed, '')[0]);
        self::assertSame(Check::INFO, Check::module(null, '1.0.9')[0]);
    }

    /** A server with everything in order. */
    private static function facts(): array
    {
        $vocabularies = [];
        foreach (Check::VOCABULARIES as $prefix => $uri) {
            $vocabularies[] = [$prefix, $uri];
        }

        return [
            'php' => [
                'version' => '8.4.1',
                'extensions' => ['pdo_mysql' => true, 'zip' => true],
                'translit' => true,
                'memory_limit' => '512M',
                'can_execute' => true,
            ],
            'user' => 'www-data',
            'omeka_version' => '4.2.0',
            'files' => ['local' => true, 'exists' => true, 'writable' => true],
            'modules_writable' => true,
            'free' => ['omeka' => 1024, 'files' => 1024],
            'cli' => '1.0.1',
            'disk_modules' => ['Access' => '1', 'AdvancedSearch' => '1', 'CustomVocab' => '1', 'IsolatedSites' => '1'],
            'db' => [
                'connected' => true,
                'error' => '',
                'remote' => false,
                'rows' => [
                    'database_size' => [['2048']],
                    'extensions' => [['["pdf","elpx"]']],
                    'items' => [[10]],
                    'job_last' => [['2026-12-01 10:00:00']],
                    'jobs_recent' => [['completed', 3], ['error', 1]],
                    'media' => [[20]],
                    'modules' => [
                        ['Access', 1, '1'],
                        ['AdvancedSearch', 1, '1'],
                        ['CustomVocab', 1, '1'],
                        ['IsolatedSites', 1, '1'],
                    ],
                    'originals_size' => [['4096', 2]],
                    'server_version' => [['11.4.2-MariaDB']],
                    'sites' => [[818]],
                    'users_by_role' => [['editor', 5]],
                    'vocabularies' => $vocabularies,
                ],
            ],
        ];
    }

    public function testAServerInOrderHasNoBlockerAndNoWarning(): void
    {
        $checks = Check::evaluate(self::facts());

        self::assertSame([], array_diff(array_column($checks, 'level'), [Check::OK, Check::INFO]));
        self::assertSame(0, Check::exitCode($checks));
        self::assertSame('completed: 3, error: 1', $checks['trabajos.30_dias']['text']);
        self::assertStringContainsString('2 sin tamaño registrado', $checks['tamano.ficheros']['text']);
    }

    #[DataProvider('problems')]
    public function testEachProblemHasItsLevel(array $change, string $key, string $level, int $exit): void
    {
        $checks = Check::evaluate(array_replace_recursive(self::facts(), $change));

        self::assertSame($level, $checks[$key]['level']);
        self::assertSame($exit, Check::exitCode($checks));
    }

    public static function problems(): array
    {
        $rows = static fn (array $rows): array => ['db' => ['rows' => $rows]];

        return [
            'old PHP' => [['php' => ['version' => '8.1.30']], 'php.version', Check::BLOCK, 1],
            'no zip' => [['php' => ['extensions' => ['zip' => false]]], 'php.extension.zip', Check::BLOCK, 1],
            'musl' => [['php' => ['translit' => false]], 'php.iconv', Check::WARN, 0],
            'low memory' => [['php' => ['memory_limit' => '128M']], 'php.memory_limit', Check::WARN, 0],
            'unlimited memory' => [['php' => ['memory_limit' => '-1']], 'php.memory_limit', Check::OK, 0],
            'no processes' => [['php' => ['can_execute' => false]], 'php.procesos', Check::WARN, 0],
            'old Omeka' => [['omeka_version' => '4.0.4'], 'omeka.version', Check::BLOCK, 1],
            'unknown Omeka' => [['omeka_version' => null], 'omeka.version', Check::UNKNOWN, 2],
            'cloud store' => [['files' => ['local' => false]], 'ficheros.almacen', Check::WARN, 0],
            'no files folder' => [['files' => ['exists' => false]], 'ficheros.carpeta', Check::WARN, 0],
            'computed files path' => [['files' => ['exists' => null]], 'ficheros.carpeta', Check::WARN, 0],
            'read-only modules' => [['modules_writable' => false], 'ficheros.modulos', Check::WARN, 0],
            'remote database' => [['db' => ['remote' => true]], 'base_datos.ubicacion', Check::WARN, 0],
            'inactive module' => [
                $rows(['modules' => [3 => ['IsolatedSites', 0, '1']]]), 'requisitos.IsolatedSites', Check::BLOCK, 1,
            ],
            'already there' => [['disk_modules' => ['OERManager' => '']], 'requisitos.OERManager', Check::WARN, 0],
            'no elpx' => [$rows(['extensions' => [['["pdf"]']]]), 'ajustes.elpx', Check::WARN, 0],
            'unreadable setting' => [$rows(['extensions' => [['{']]]), 'ajustes.elpx', Check::WARN, 0],
            'no job ever' => [$rows(['job_last' => [[null]]]), 'trabajos.ultimo', Check::WARN, 0],
            'a query fails' => [$rows(['sites' => null]), 'consulta.sites', Check::UNKNOWN, 2],
            'no connection' => [['db' => ['connected' => false]], 'base_datos.conexion', Check::UNKNOWN, 2],
        ];
    }

    public function testReportNamesEveryProblemInTheSummary(): void
    {
        $facts = array_replace_recursive(self::facts(), ['php' => ['version' => '8.1.30', 'translit' => false]]);
        $report = Check::report(Check::evaluate($facts));

        self::assertStringContainsString("BLOQUEA: 1\n    - php.version: 8.1.30", $report);
        self::assertStringContainsString("AVISO: 1\n    - php.iconv:", $report);
        self::assertStringContainsString('A MANO', $report);
    }

    public function testJsonIsStableAndVersioned(): void
    {
        $facts = self::facts();
        $json = Check::json(Check::evaluate($facts));
        $facts['db']['rows'] = array_reverse($facts['db']['rows'], true);

        self::assertSame($json, Check::json(Check::evaluate($facts)));
        self::assertSame('oermanager-check/1', json_decode($json, true)['format']);
    }

    public function testEveryQueryOnlyReads(): void
    {
        foreach (Check::QUERIES as $sql) {
            self::assertMatchesRegularExpression('/^SELECT [^;]+$/', $sql);
            self::assertDoesNotMatchRegularExpression('/\b(INTO|UPDATE|email|name|password_hash)\b/i', $sql);
        }
    }

    /** An Omeka S tree whose database cannot be reached. */
    private static function omeka(): string
    {
        $root = sys_get_temp_dir() . '/oer-check-' . bin2hex(random_bytes(6));
        foreach (['application', 'config', 'files/original', 'modules/Broken/config'] as $directory) {
            mkdir("{$root}/{$directory}", 0777, true);
        }
        file_put_contents("{$root}/application/Module.php", "<?php class Module { const VERSION = '4.2.0'; }");
        file_put_contents("{$root}/modules/Broken/config/module.ini", '[info');
        file_put_contents(
            "{$root}/config/database.ini",
            "user = \"usuario-secreto\"\npassword = \"clave;secreta\"\ndbname = \"base-secreta\"\n"
                . "host = \"servidor-secreto.invalid\"\n"
        );

        return $root;
    }

    /** @return array{0: int, 1: string} exit code, and both outputs together */
    private static function execute(string ...$arguments): array
    {
        $command = [PHP_BINARY, '-d', 'display_errors=1', __DIR__ . '/../../tools/deploy/check.php', ...$arguments];
        exec(implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $output, $code);

        return [$code, implode("\n", $output)];
    }

    public function testWithoutConnectionItReportsTheRestAndLeaksNothing(): void
    {
        $root = self::omeka();
        [$code, $output] = self::execute($root, '--json', "{$root}/informe.json");
        $json = (string) file_get_contents("{$root}/informe.json");

        self::assertSame(2, $code, $output);
        self::assertStringContainsString('no se pudo conectar', $output);
        self::assertStringContainsString('4.2.0', $output);
        self::assertSame(Check::UNKNOWN, json_decode($json, true)['checks']['base_datos.conexion']['level']);
        self::assertStringNotContainsStringIgnoringCase('secret', $output . $json);
        self::assertStringNotContainsString('Warning', $output);
    }

    public function testItNeverOverwritesAReport(): void
    {
        $root = self::omeka();
        file_put_contents("{$root}/informe.json", 'anterior');
        [$code] = self::execute($root, '--json', "{$root}/informe.json");

        self::assertSame(2, $code);
        self::assertSame('anterior', file_get_contents("{$root}/informe.json"));
    }

    public function testItRefusesWrongArguments(): void
    {
        foreach ([[], ['--help'], [sys_get_temp_dir()], [self::omeka(), '--json']] as $arguments) {
            [$code, $output] = self::execute(...$arguments);
            self::assertSame(2, $code);
            self::assertMatchesRegularExpression('/^(Uso|ERROR)/', $output);
        }
    }
}
