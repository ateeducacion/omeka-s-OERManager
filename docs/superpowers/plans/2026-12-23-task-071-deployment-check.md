# TASK-071: deployment check script — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** `tools/deploy/check.php`, a read-only script that tells the systems team whether a server is ready for OERManager 1.0 and what is on it.

**Architecture:** One class in one file, because it is handed over as a single file. `gather()` reads the server into an array of facts; `evaluate()` turns the facts into levelled checks without reading anything, so it is tested without a server; `report()` and `json()` only print. It never starts Omeka.

**Tech Stack:** PHP CLI and PDO, no dependencies; PHPUnit 11.5; PSR-12 through `phpcs`.

**Spec:** [2026-12-23-task-071-deployment-scripts-design.md](../specs/2026-12-23-task-071-deployment-scripts-design.md), section 3.

## Global constraints

- Syntax of PHP 7.4 in `check.php`: no `match`, union types, named arguments, constructor promotion or `str_contains`. The tests may use PHP 8.2.
- It only reads. The one file it writes is the one given to `--json`, and it never overwrites.
- No output holds the database address, name, user or password, e-mails, names of people, or a setting other than the allowed extensions.
- Messages in Spanish; code identifiers, tests and documentation in English.
- `make lint` checks `tools/`: lines of 120 characters at most.
- `tools/` stays out of the release package.
- Commits carry no `Co-Authored-By` trailer (owner's rule): name the model in the body as plain text.

## Review focus

Inputs the spec implies without naming them; each one has a test in the task shown.

1. A `local.config.php` whose value is an expression or is commented out: it is never executed or misread (task 1, `configurations`).
2. A module that is installed but has no folder, or has an unreadable `module.ini`: a warning, not a crash (task 1, `testModule`; task 3, the `Broken` module).
3. One query fails and the others do not: that line is «NO COMPROBADO» and the exit code is 2, never OK (task 2, `a query fails`).
4. The database refuses the connection and PHP warnings are on: the rest is still reported and nothing leaks (task 3).
5. `memory_limit = -1`, usual in PHP CLI: no limit, not a low one (tasks 1 and 2).

## Files

| File | Responsibility |
| --- | --- |
| `tools/deploy/check.php` (new) | the script |
| `test/Deploy/CheckTest.php` (new) | its tests; `test/phpunit.xml` already collects the folder |
| `docs/deployment.md`, `docs/backlog.md` | how to run it; state of TASK-071 |

The code below was tried in a temporary folder on 2026-12-23: 43 tests pass, PHP 7.4 accepts the syntax, and it ran against the development container.

---

### Task 1: Reading values and judging one thing at a time

**Files:** create `tools/deploy/check.php` and `test/Deploy/CheckTest.php`.

**Interfaces:** produces, on `OERManager\Deploy\Check`: the constants `BLOCK`, `WARN`, `OK`, `INFO`, `UNKNOWN`, `VOCABULARIES`; `bytes(string): int`; `human(int): string`; `configValue(string $source, string $key)` returning `string|false|null`; `vocabulary(string $prefix, array $installed): array`; `module(?array $database, ?string $disk): array`. The last two return `[level, text]`.

- [ ] **Step 1: write the failing tests.** Create `test/Deploy/CheckTest.php`:

```php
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
}
```

- [ ] **Step 2: see them fail.** Run `vendor/bin/phpunit -c test/phpunit.xml test/Deploy/CheckTest.php`. Expected: an error, `check.php` does not exist.

- [ ] **Step 3: write the class.** Create `tools/deploy/check.php`:

```php
<?php

/**
 * Comprobación previa al despliegue de OERManager (TASK-071). SOLO LEE.
 *
 * No arranca Omeka ni carga módulos: lee ficheros de la instalación y hace una
 * lista fija de consultas SELECT. No muestra credenciales, la dirección de la
 * base de datos, correos ni nombres de personas.
 *
 * Es un único fichero sin dependencias, y usa solo sintaxis de PHP 7.4: así un
 * PHP antiguo recibe el aviso de que hace falta PHP 8.2 y no un error de
 * sintaxis.
 */

declare(strict_types=1);

namespace OERManager\Deploy;

final class Check
{
    public const BLOCK = 'BLOQUEA';
    public const WARN = 'AVISO';
    public const OK = 'OK';
    public const INFO = 'DATO';
    public const UNKNOWN = 'NO COMPROBADO';

    public const VOCABULARIES = [
        'cur' => 'https://ateeducacion.github.io/curriculo_lomloe_canarias/def/cur#',
        'curation' => 'https://omeka.org/s/vocabs/curation/',
        'lrmi' => 'http://purl.org/dcx/lrmi-terms/',
        'schema' => 'https://schema.org/',
        'skos' => 'http://www.w3.org/2004/02/skos/core#',
    ];

    /** Bytes de un valor de php.ini («512M»); -1 significa sin límite. */
    public static function bytes(string $value): int
    {
        $number = (int) $value;
        $powers = ['K' => 1, 'M' => 2, 'G' => 3];
        $unit = strtoupper(substr(trim($value), -1));

        return $number < 0 ? -1 : $number * (1024 ** ($powers[$unit] ?? 0));
    }

    /** Tamaño legible, con coma decimal. */
    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;
        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $unit > 0 ? 1 : 0, ',', '.') . ' ' . $units[$unit];
    }

    /**
     * Valor de una clave en el código de un fichero de configuración, SIN
     * ejecutarlo: null si falta o es null, el texto si es un literal, y false
     * si es una expresión que habría que ejecutar para conocer.
     *
     * @return string|false|null
     */
    public static function configValue(string $source, string $key)
    {
        $tokens = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $tokens[] = is_array($token) ? $token : [0, $token];
            }
        }
        $literal = static function (array $token): ?string {
            return T_CONSTANT_ENCAPSED_STRING === $token[0]
                ? str_replace('\\\\', '\\', substr($token[1], 1, -1))
                : null;
        };
        foreach ($tokens as $i => $token) {
            if ($literal($token) !== $key || T_DOUBLE_ARROW !== ($tokens[$i + 1][0] ?? null)) {
                continue;
            }
            $value = $tokens[$i + 2] ?? [0, ''];
            if (!in_array($tokens[$i + 3][1] ?? '', [',', ']', ')'], true)) {
                return false;
            }
            if ('null' === strtolower($value[1])) {
                return null;
            }

            return $literal($value) ?? false;
        }

        return null;
    }

    /**
     * @param array<string, string> $installed prefijo => espacio de nombres
     * @return array{0: string, 1: string} nivel y texto
     */
    public static function vocabulary(string $prefix, array $installed): array
    {
        $expected = self::VOCABULARIES[$prefix];
        if (isset($installed[$prefix]) && $installed[$prefix] !== $expected) {
            return [self::BLOCK, "el prefijo ya existe con otro espacio de nombres: {$installed[$prefix]}"];
        }
        if (isset($installed[$prefix])) {
            return [self::OK, 'instalado'];
        }
        $other = array_search($expected, $installed, true);
        if (false !== $other) {
            return [self::BLOCK, "instalado con otro prefijo («{$other}»); el módulo necesita «{$prefix}»"];
        }

        return [self::INFO, 'no instalado; se creará en el despliegue'];
    }

    /**
     * @param array{active: bool, version: string}|null $database
     * @param string|null $disk versión en disco; '' si no se puede leer; null si no hay carpeta
     * @return array{0: string, 1: string} nivel y texto
     */
    public static function module(?array $database, ?string $disk): array
    {
        if (null === $database) {
            return [self::INFO, 'en disco, sin instalar · ' . ('' === $disk ? 'versión ilegible' : $disk)];
        }
        $state = ($database['active'] ? 'activo' : 'inactivo') . ' · ' . $database['version'];
        if (null === $disk) {
            return [self::WARN, "{$state}; instalado, pero falta su carpeta"];
        }
        if ('' === $disk) {
            return [self::WARN, "{$state}; no se puede leer la versión de su module.ini"];
        }
        if ($disk !== $database['version']) {
            return [self::WARN, "{$state}; en disco hay {$disk}: las versiones no coinciden"];
        }

        return [self::INFO, $state];
    }
}
```

- [ ] **Step 4: see them pass.** Run the command of step 2, then `make lint`. Expected: both clean.

- [ ] **Step 5: commit.**

```bash
git add tools/deploy/check.php test/Deploy/CheckTest.php
git commit -m "feat: TASK-071 judge versions, vocabularies and modules for the deployment check"
```

### Task 2: From facts to a report

**Files:** modify `tools/deploy/check.php` and `test/Deploy/CheckTest.php`.

**Interfaces:**
- Consumes: everything of task 1.
- Produces: `evaluate(array $facts): array`, a map `«area.name» => ['level' => string, 'text' => string]` sorted by key; `exitCode(array $checks): int`; `report(array $checks): string`; `json(array $checks): string`. The shape of `$facts` is the one of `facts()` in the test; task 3 must return exactly that.

- [ ] **Step 1: write the failing tests.** Add before the closing brace of `CheckTest`:

```php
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
```

- [ ] **Step 2: see them fail.** Run `vendor/bin/phpunit -c test/phpunit.xml test/Deploy/CheckTest.php`. Expected: `Call to undefined method OERManager\Deploy\Check::evaluate()`.

- [ ] **Step 3: write the code.** Add before the closing brace of `Check`:

```php
    /**
     * Convierte los datos leídos en comprobaciones. No lee nada.
     *
     * @param array<string, mixed> $facts lo que devuelve gather()
     * @return array<string, array{level: string, text: string}> por clave «área.nombre»
     */
    public static function evaluate(array $facts): array
    {
        $checks = self::evaluateServer($facts) + self::evaluateDatabase($facts['db'], $facts['disk_modules']);
        ksort($checks);

        return $checks;
    }

    /** @return array<string, array{level: string, text: string}> */
    private static function evaluateServer(array $facts): array
    {
        $checks = [];
        $add = static function (string $key, string $level, string $text) use (&$checks): void {
            $checks[$key] = ['level' => $level, 'text' => $text];
        };

        $php = $facts['php'];
        $add('php.version', ...(version_compare($php['version'], '8.2.0', '>=')
            ? [self::OK, $php['version']]
            : [self::BLOCK, "{$php['version']}; hace falta PHP 8.2 o posterior"]));
        foreach ($php['extensions'] as $name => $loaded) {
            $add("php.extension.{$name}", ...($loaded
                ? [self::OK, 'cargada']
                : [self::BLOCK, 'falta esta extensión de PHP']));
        }
        $add('php.iconv', ...($php['translit']
            ? [self::OK, 'admite //TRANSLIT']
            : [self::WARN, 'sin //TRANSLIT (¿Alpine?): se perderá el texto de la mayoría de los PDF']));
        $memory = self::bytes($php['memory_limit']);
        $add('php.memory_limit', ...(-1 === $memory || $memory >= 512 * 1024 ** 2
            ? [self::OK, $php['memory_limit']]
            : [self::WARN, "{$php['memory_limit']}; la carga del currículo necesita 512M o más en PHP CLI"]));
        $add('php.procesos', ...($php['can_execute']
            ? [self::OK, 'exec o proc_open disponibles']
            : [self::WARN, 'exec y proc_open desactivados: los trabajos en segundo plano no arrancarán']));

        $version = $facts['omeka_version'];
        if (null === $version) {
            $add('omeka.version', self::UNKNOWN, 'no se encuentra la versión en application/Module.php');
        } else {
            $add('omeka.version', ...(version_compare($version, '4.1.0', '>=')
                ? [self::OK, $version]
                : [self::BLOCK, "{$version}; hace falta Omeka S 4.1 o posterior"]));
        }

        $files = $facts['files'];
        $add('ficheros.almacen', ...($files['local']
            ? [self::OK, 'almacén local']
            : [self::WARN, 'el almacén de ficheros no es el local, o no se puede saber: el módulo lee rutas locales']));
        if (null === $files['exists']) {
            $add('ficheros.carpeta', self::WARN, 'su ruta se calcula en la configuración; comprobar a mano');
        } elseif (!$files['exists']) {
            $add('ficheros.carpeta', self::WARN, 'no se encuentra la carpeta de ficheros');
        } else {
            $add('ficheros.carpeta', ...($files['writable']
                ? [self::OK, 'existe y admite escritura']
                : [self::WARN, "el usuario «{$facts['user']}» no puede escribir en ella"]));
        }
        $add('ficheros.modulos', ...($facts['modules_writable']
            ? [self::OK, 'la carpeta modules/ admite escritura']
            : [self::WARN, "el usuario «{$facts['user']}» no puede escribir en modules/"]));
        foreach ($facts['free'] as $name => $bytes) {
            $add("tamano.libre.{$name}", ...(null === $bytes
                ? [self::UNKNOWN, 'no se puede medir']
                : [self::INFO, self::human($bytes)]));
        }
        $add('herramientas.omeka-s-cli', self::INFO, $facts['cli'] ?? 'no está en el PATH de este usuario');

        return $checks;
    }

    /**
     * @param array<string, mixed> $db
     * @param array<string, string> $disk
     * @return array<string, array{level: string, text: string}>
     */
    private static function evaluateDatabase(array $db, array $disk): array
    {
        $checks = [];
        $add = static function (string $key, string $level, string $text) use (&$checks): void {
            $checks[$key] = ['level' => $level, 'text' => $text];
        };
        if (!$db['connected']) {
            $add('base_datos.conexion', self::UNKNOWN, "no se pudo conectar (código {$db['error']})");

            return $checks;
        }
        $add('base_datos.conexion', self::OK, 'conectada');
        $add('base_datos.ubicacion', ...($db['remote']
            ? [self::WARN, 'en otra máquina o contenedor: medir el tiempo de la página de estadísticas']
            : [self::OK, 'en esta misma máquina']));

        // Cada consulta que falló queda como no comprobada, nunca como correcta.
        $rows = $db['rows'];
        foreach ($rows as $name => $result) {
            if (null === $result) {
                $add("consulta.{$name}", self::UNKNOWN, 'la consulta falló');
            }
        }
        $has = static function (string $name) use ($rows): bool {
            return null !== ($rows[$name] ?? null);
        };

        if ($has('server_version')) {
            $add('base_datos.version', self::INFO, (string) $rows['server_version'][0][0]);
        }

        if ($has('modules')) {
            $installed = [];
            foreach ($rows['modules'] as $row) {
                $installed[$row[0]] = ['active' => (bool) $row[1], 'version' => (string) $row[2]];
            }
            foreach (array_keys($installed + $disk) as $name) {
                $add("modulos.{$name}", ...self::module($installed[$name] ?? null, $disk[$name] ?? null));
            }
            $wanted = [
                'IsolatedSites' => [self::BLOCK, 'debe estar activo antes de instalar OERManager'],
                'CustomVocab' => [self::BLOCK, 'debe estar activo antes de instalar OERManager'],
                'AdvancedSearch' => [self::WARN, 'inactivo o ausente: sin él no hay facetas públicas'],
                'Access' => [self::WARN, 'inactivo o ausente: el vocabulario curation se importará a mano'],
            ];
            foreach ($wanted as $name => $missing) {
                $active = $installed[$name]['active'] ?? false;
                $add("requisitos.{$name}", ...($active ? [self::OK, 'activo'] : $missing));
            }
            foreach (['OERManager', 'EducationalCurriculum'] as $name) {
                if (isset($installed[$name]) || isset($disk[$name])) {
                    $add("requisitos.{$name}", self::WARN, 'ya está en el servidor: decidir si se actualiza');
                }
            }
        }

        if ($has('vocabularies')) {
            $prefixes = array_column($rows['vocabularies'], 1, 0);
            foreach (array_keys(self::VOCABULARIES) as $prefix) {
                $add("vocabularios.{$prefix}", ...self::vocabulary($prefix, $prefixes));
            }
        }

        if ($has('extensions')) {
            $allowed = json_decode((string) ($rows['extensions'][0][0] ?? ''), true);
            $allowed = is_array($allowed) ? array_map('strtolower', $allowed) : [];
            $add('ajustes.elpx', ...(in_array('elpx', $allowed, true)
                ? [self::OK, 'extensión permitida']
                : [self::WARN, 'añadir «elpx» a las extensiones permitidas (Ajustes › Seguridad)']));
        }

        if ($has('job_last')) {
            $last = $rows['job_last'][0][0] ?? null;
            $add('trabajos.ultimo', ...(null !== $last
                ? [self::OK, "último trabajo completado: {$last}"]
                : [self::WARN, 'ningún trabajo completado: comprobar que se ejecutan en segundo plano']));
        }
        if ($has('jobs_recent')) {
            $add('trabajos.30_dias', self::INFO, self::counts($rows['jobs_recent']));
        }
        if ($has('users_by_role')) {
            $add('tamano.usuarios', self::INFO, self::counts($rows['users_by_role']));
        }
        foreach (['items' => 'items', 'media' => 'medios', 'sites' => 'sitios'] as $name => $label) {
            if ($has($name)) {
                $add("tamano.{$label}", self::INFO, (string) $rows[$name][0][0]);
            }
        }
        if ($has('database_size')) {
            $add('tamano.base_datos', self::INFO, self::human((int) $rows['database_size'][0][0]));
        }
        if ($has('originals_size')) {
            $text = self::human((int) $rows['originals_size'][0][0]) . ' en originales, sin contar miniaturas';
            $unsized = (int) $rows['originals_size'][0][1];
            $add('tamano.ficheros', self::INFO, $text . ($unsized > 0 ? "; {$unsized} sin tamaño registrado" : ''));
        }

        return $checks;
    }

    /** @param array<int, array<int, mixed>> $rows filas [nombre, cantidad] */
    private static function counts(array $rows): string
    {
        $parts = [];
        foreach ($rows as $row) {
            $parts[] = "{$row[0]}: {$row[1]}";
        }

        return [] === $parts ? 'ninguno' : implode(', ', $parts);
    }

    /** @param array<string, array{level: string, text: string}> $checks */
    public static function exitCode(array $checks): int
    {
        $levels = array_column($checks, 'level');
        if (in_array(self::UNKNOWN, $levels, true)) {
            return 2;
        }

        return in_array(self::BLOCK, $levels, true) ? 1 : 0;
    }

    /** @param array<string, array{level: string, text: string}> $checks */
    public static function report(array $checks): string
    {
        $lines = ['Comprobación previa al despliegue de OERManager (solo lectura)'];
        $area = '';
        foreach ($checks as $key => $check) {
            [$group, $name] = explode('.', $key, 2);
            if ($group !== $area) {
                $area = $group;
                array_push($lines, '', strtoupper(str_replace('_', ' ', $area)));
            }
            $lines[] = sprintf('  %-13s  %s: %s', $check['level'], $name, $check['text']);
        }

        array_push($lines, '', 'RESUMEN');
        foreach ([self::BLOCK, self::UNKNOWN, self::WARN] as $level) {
            $found = array_filter($checks, static function (array $check) use ($level): bool {
                return $check['level'] === $level;
            });
            $lines[] = "  {$level}: " . count($found);
            foreach ($found as $key => $check) {
                $lines[] = "    - {$key}: {$check['text']}";
            }
        }

        array_push(
            $lines,
            '',
            'A MANO (este programa no puede verlo)',
            '  - Admin › Información del sistema: versión de PHP de la web, memory_limit, upload_max_filesize,',
            '    post_max_size, extensiones y funciones desactivadas. Pueden diferir de las de este informe.',
            '  - Límite de tamaño de petición y tiempos de espera del servidor web o proxy.',
            '  - Salida HTTPS desde el servidor hacia el proveedor de IA, si se va a usar.',
            '  - Cómo y cuándo se hacen las copias de la base de datos y de files/, y si se ha probado a restaurarlas.',
            ''
        );

        return implode("\n", $lines);
    }

    /** @param array<string, array{level: string, text: string}> $checks */
    public static function json(array $checks): string
    {
        return json_encode(
            ['checks' => $checks, 'format' => 'oermanager-check/1'],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }
```

- [ ] **Step 4: see them pass.** Run the command of step 2, then `make lint`. Expected: both clean.

- [ ] **Step 5: commit.**

```bash
git add tools/deploy/check.php test/Deploy/CheckTest.php
git commit -m "feat: TASK-071 turn the server's facts into a levelled report"
```

### Task 3: Reading the server

**Files:** modify `tools/deploy/check.php` and `test/Deploy/CheckTest.php`.

**Interfaces:**
- Consumes: `configValue()`, `evaluate()`, `exitCode()`, `report()`, `json()`.
- Produces: `QUERIES`; `main(array $arguments): int`; the command `php check.php <omeka> [--json <file>]`.

- [ ] **Step 1: write the failing tests.** Add before the closing brace of `CheckTest`:

```php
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
```

- [ ] **Step 2: see them fail.** Run `vendor/bin/phpunit -c test/phpunit.xml test/Deploy/CheckTest.php`. Expected: `Undefined constant OERManager\Deploy\Check::QUERIES`, and the runs of the script end with 0 and no output.

- [ ] **Step 3: write the code.** Add before the closing brace of `Check`:

```php
    public const QUERIES = [
        'database_size' => 'SELECT SUM(data_length + index_length) FROM information_schema.TABLES'
            . ' WHERE table_schema = DATABASE()',
        'extensions' => "SELECT value FROM setting WHERE id = 'extension_whitelist'",
        'items' => 'SELECT COUNT(*) FROM item',
        'job_last' => "SELECT MAX(ended) FROM job WHERE status = 'completed'",
        'jobs_recent' => 'SELECT status, COUNT(*) FROM job WHERE started >= NOW() - INTERVAL 30 DAY'
            . ' GROUP BY status ORDER BY status',
        'media' => 'SELECT COUNT(*) FROM media',
        'modules' => 'SELECT id, is_active, version FROM module ORDER BY id',
        'originals_size' => 'SELECT SUM(size), COUNT(*) - COUNT(size) FROM media WHERE has_original = 1',
        'server_version' => 'SELECT VERSION()',
        'sites' => 'SELECT COUNT(*) FROM site',
        'users_by_role' => 'SELECT role, COUNT(*) FROM `user` GROUP BY role ORDER BY role',
        'vocabularies' => 'SELECT prefix, namespace_uri FROM vocabulary ORDER BY prefix',
    ];

    private const USAGE = "Uso: php check.php /ruta/de/omeka-s [--json informe.json]\n"
        . "Solo lee. Salida: 0 sin bloqueos, 1 con algún bloqueo, 2 si no se pudo comprobar todo.\n";

    /** @param array<int, string> $arguments sin el nombre del programa */
    public static function main(array $arguments): int
    {
        $root = $arguments[0] ?? '';
        $json = $arguments[2] ?? null;
        $valid = 1 === count($arguments) || (3 === count($arguments) && '--json' === $arguments[1]);
        if (!$valid || '' === $root || '-' === $root[0]) {
            fwrite(STDERR, self::USAGE);

            return 2;
        }
        $root = rtrim($root, '/');
        if (!is_file("{$root}/application/Module.php") || !is_readable("{$root}/config/database.ini")) {
            fwrite(STDERR, "ERROR: no es una instalación de Omeka S, o no se puede leer config/database.ini.\n");

            return 2;
        }
        if (null !== $json && file_exists($json)) {
            fwrite(STDERR, "ERROR: el fichero del informe ya existe; no se sobrescribe.\n");

            return 2;
        }

        try {
            $checks = self::evaluate(self::gather($root));
            fwrite(STDOUT, self::report($checks));
        } catch (\Throwable $error) {
            // Sin el mensaje: el del controlador de la base de datos puede llevar usuario y dirección.
            fwrite(STDERR, 'ERROR inesperado: ' . get_class($error) . ', línea ' . $error->getLine() . "\n");

            return 2;
        }
        if (null !== $json) {
            $file = @fopen($json, 'x');
            if (false === $file || false === fwrite($file, self::json($checks))) {
                fwrite(STDERR, "ERROR: no se pudo escribir el fichero del informe.\n");

                return 2;
            }
            fclose($file);
        }

        return self::exitCode($checks);
    }

    /** @return array<string, mixed> */
    private static function gather(string $root): array
    {
        $extensions = [];
        foreach (['mbstring', 'openssl', 'pdo_mysql', 'zip', 'zlib'] as $name) {
            $extensions[$name] = extension_loaded($name);
        }
        $local = "{$root}/config/local.config.php";
        $config = is_readable($local) ? (string) file_get_contents($local) : '';
        $store = self::configValue($config, 'Omeka\File\Store');
        $path = self::configValue($config, 'base_path') ?? "{$root}/files";
        preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents("{$root}/application/Module.php"), $found);
        $free = @disk_free_space($root);
        $freeFiles = false === $path ? false : @disk_free_space($path);

        return [
            'php' => [
                'version' => PHP_VERSION,
                'extensions' => $extensions,
                'translit' => function_exists('iconv') && 'a' === @iconv('CP1252', 'UTF-8//TRANSLIT//IGNORE', 'a'),
                'memory_limit' => (string) ini_get('memory_limit'),
                'can_execute' => function_exists('exec') || function_exists('proc_open'),
            ],
            'user' => function_exists('posix_geteuid')
                ? (posix_getpwuid(posix_geteuid())['name'] ?? (string) posix_geteuid())
                : 'desconocido',
            'omeka_version' => $found[1] ?? null,
            'files' => [
                'local' => (null === $store || 'Omeka\File\Store\Local' === $store)
                    && (is_readable($local) || !file_exists($local)),
                'exists' => false === $path ? null : is_dir("{$path}/original"),
                'writable' => false !== $path && is_writable($path),
            ],
            'modules_writable' => is_writable("{$root}/modules"),
            'free' => [
                'omeka' => false === $free ? null : (int) $free,
                'files' => false === $freeFiles ? null : (int) $freeFiles,
            ],
            'cli' => self::cliVersion(),
            'disk_modules' => self::diskModules("{$root}/modules"),
            'db' => self::database("{$root}/config/database.ini"),
        ];
    }

    /** @return array<string, string> carpeta => versión ('' si no se puede leer) */
    private static function diskModules(string $directory): array
    {
        $modules = [];
        foreach (glob("{$directory}/*/config/module.ini") ?: [] as $file) {
            $ini = @parse_ini_file($file, true);
            $modules[basename(dirname($file, 2))] = (string) ($ini['info']['version'] ?? $ini['version'] ?? '');
        }

        return $modules;
    }

    private static function cliVersion(): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $file = "{$directory}/omeka-s-cli";
            if ('' === $directory || !is_file($file) || !is_executable($file)) {
                continue;
            }
            $output = function_exists('exec')
                ? (string) exec(escapeshellarg($file) . ' --version --offline --skip-extensions 2>/dev/null')
                : '';

            return preg_match('/^\d+\.\d+\.\d+\S*$/', $output) ? $output : 'instalado; versión desconocida';
        }

        return null;
    }

    /** @return array<string, mixed> nunca incluye los datos de conexión */
    private static function database(string $file): array
    {
        $ini = @parse_ini_file($file) ?: [];
        $host = (string) ($ini['host'] ?? '');
        $socket = (string) ($ini['unix_socket'] ?? '');
        $facts = [
            'connected' => false,
            'error' => '',
            'remote' => '' === $socket && !in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true),
            'rows' => [],
        ];
        if ('pdo_mysql' !== ($ini['driver'] ?? 'pdo_mysql')) {
            return ['error' => 'no es MySQL ni MariaDB'] + $facts;
        }

        $dsn = 'mysql:charset=utf8mb4;dbname=' . ($ini['dbname'] ?? '');
        if ('' !== $socket) {
            $dsn .= ";unix_socket={$socket}";
        } else {
            $dsn .= ";host={$host}" . (empty($ini['port']) ? '' : ";port={$ini['port']}");
        }
        try {
            // La arroba calla los avisos de PHP, que pueden llevar la dirección.
            $pdo = @new \PDO($dsn, (string) ($ini['user'] ?? ''), (string) ($ini['password'] ?? ''), [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_TIMEOUT => 5,
            ]);
            $pdo->exec('START TRANSACTION READ ONLY');
        } catch (\Throwable $error) {
            return ['error' => (string) $error->getCode()] + $facts;
        }

        $facts['connected'] = true;
        foreach (self::QUERIES as $name => $sql) {
            try {
                $facts['rows'][$name] = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
            } catch (\Throwable $error) {
                $facts['rows'][$name] = null;
            }
        }

        return $facts;
    }
```

And after the class, at the end of the file:

```php
// Un solo fichero para entregar: la clase y su arranque van juntos. Los tests lo
// cargan sin ejecutarlo.
// phpcs:disable PSR1.Files.SideEffects
if (realpath((string) ($_SERVER['argv'][0] ?? '')) === __FILE__) {
    exit(Check::main(array_slice($_SERVER['argv'], 1)));
}
```

- [ ] **Step 4: see them pass.** Run the command of step 2, then `make lint`. Expected: 43 tests pass, lint clean.

- [ ] **Step 5: commit.**

```bash
git add tools/deploy/check.php test/Deploy/CheckTest.php
git commit -m "feat: TASK-071 read the server for the deployment check"
```

### Task 4: Real runs and documentation

**Files:** modify `docs/deployment.md` and `docs/backlog.md`.

- [ ] **Step 1: PHP 7.4.** The second command must answer with the script's own error, not a parse error.

```bash
docker run --rm -v "$PWD/tools/deploy:/w:ro" php:7.4-cli php -l /w/check.php
docker run --rm -v "$PWD/tools/deploy:/w:ro" php:7.4-cli php /w/check.php /tmp
```

- [ ] **Step 2: development container.** It only reads the catalogue; the script goes to `/tmp` and is removed. Expected: no «NO COMPROBADO» and exit code 0. Compare the items, media and sites with the admin.

```bash
docker exec -i omeka-s-moduletemplate-omekas-1 sh -c \
  'cat > /tmp/oer-check.php; php /tmp/oer-check.php /var/www/html; echo "exit $?"; rm /tmp/oer-check.php' \
  < tools/deploy/check.php
```

- [ ] **Step 3: runbook.** In `docs/deployment.md`, add under the heading `## 1. Server`, before the table:

```markdown
Run `php check.php /path/to/omeka-s --json report.json` (`tools/deploy/check.php`) as the web server's user and with
the PHP that runs Omeka's jobs. It only reads. Exit code 0 means no blocker, 1 at least one, 2 that something could
not be checked. It covers this table except the web server's limits and the way out to the AI provider, which it
lists to be looked at by hand.
```

- [ ] **Step 4: backlog.** In the TASK-071 row, replace «pending the owner's review). The read-only check goes first; its reports close the design of the other three.» with:

```markdown
approved). The read-only check is written (`tools/deploy/check.php`, [plan](superpowers/plans/2026-12-23-task-071-deployment-check.md)); pending: the systems team runs it in both environments, and its reports close the design of the other three.
```

- [ ] **Step 5: everything.** Run `make lint`, `make test` and `make test-js`. Expected: all pass.

- [ ] **Step 6: commit.**

```bash
git add docs/deployment.md docs/backlog.md
git commit -m "docs: TASK-071 run the deployment check from the runbook"
```
