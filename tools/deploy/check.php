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
     * ejecutarlo. Solo mira la clave que está dentro de $parent.
     *
     * @param string $hint texto que delata la clave escrita de otra forma
     * @return string|false|null null si falta o es null; el texto si es un
     *     literal; false si no se puede saber sin ejecutar el fichero
     */
    public static function configValue(string $source, string $key, string $parent, string $hint)
    {
        if (!function_exists('token_get_all')) {
            return '' === $source ? null : false;
        }
        $tokens = [];
        $code = '';
        $includes = false;
        foreach (token_get_all($source) as $token) {
            $token = is_array($token) ? $token : [0, $token];
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $includes = $includes
                || in_array($token[0], [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true);
            $tokens[] = $token;
            $code .= $token[1];
        }
        $keyAt = static function (int $i) use ($tokens): ?string {
            return T_CONSTANT_ENCAPSED_STRING === ($tokens[$i][0] ?? null)
                && T_DOUBLE_ARROW === ($tokens[$i + 1][0] ?? null)
                ? self::unquote($tokens[$i][1])
                : null;
        };

        // Claves de los arrays abiertos en cada punto, de fuera adentro.
        $open = [];
        foreach ($tokens as $i => $token) {
            if ('[' === $token[1] || '(' === $token[1]) {
                $isArray = T_ARRAY === ($tokens[$i - 1][0] ?? null);
                $open[] = (string) $keyAt($i - ($isArray ? 3 : 2));
            } elseif (']' === $token[1] || ')' === $token[1]) {
                array_pop($open);
            } elseif ($keyAt($i) === $key && end($open) === $parent) {
                $value = $tokens[$i + 2] ?? [0, ''];
                if (!in_array($tokens[$i + 3][1] ?? '', [',', ']', ')'], true)) {
                    return false;
                }
                if ('null' === strtolower($value[1])) {
                    return null;
                }

                return T_CONSTANT_ENCAPSED_STRING === $value[0] ? self::unquote($value[1]) : false;
            }
        }

        return $includes || false !== strpos(str_replace('\\\\', '\\', $code), $hint) ? false : null;
    }

    private static function unquote(string $literal): string
    {
        return str_replace('\\\\', '\\', substr($literal, 1, -1));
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

    /**
     * Por qué Omeka no carga un módulo necesario, o '' si lo carga. Que figure
     * activo no basta: Omeka lo salta si le falta la carpeta o el module.ini, o
     * si en disco hay una versión posterior sin actualizar.
     *
     * @param array{active: bool, version: string}|null $database
     */
    private static function notLoaded(?array $database, ?string $disk): string
    {
        if (null === $database || !$database['active']) {
            return 'inactivo o ausente';
        }
        if (null === $disk || '' === $disk) {
            return 'activo, pero Omeka no lo carga: falta su carpeta o su module.ini';
        }

        return version_compare($disk, $database['version'], '>')
            ? 'activo, pero Omeka no lo carga hasta actualizarlo'
            : '';
    }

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

        $user = $facts['user'];
        if ($facts['root']) {
            $add('sistema.usuario', self::WARN, "{$user}: repetir con el usuario del servidor web;"
                . ' como administrador, los permisos de este informe no dicen nada');
        } elseif (null === $facts['files_owner'] || $user !== $facts['files_owner']) {
            $owner = $facts['files_owner'] ?? 'desconocido';
            $add('sistema.usuario', self::WARN, "{$user}, y la carpeta de ficheros es de «{$owner}»:"
                . ' confirmar que es el usuario del servidor web');
        } else {
            $add('sistema.usuario', self::OK, $user);
        }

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
                ? [self::OK, "existe y «{$user}» puede escribir en ella"]
                : [self::WARN, "el usuario «{$user}» no puede escribir en ella"]));
        }
        $add('ficheros.modulos', ...($facts['modules_writable']
            ? [self::OK, "«{$user}» puede escribir en modules/"]
            : [self::WARN, "el usuario «{$user}» no puede escribir en modules/"]));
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
     * @param array<string, string|null>|null $disk null si no se pudo leer modules/
     * @return array<string, array{level: string, text: string}>
     */
    private static function evaluateDatabase(array $db, ?array $disk): array
    {
        $checks = [];
        $add = static function (string $key, string $level, string $text) use (&$checks): void {
            $checks[$key] = ['level' => $level, 'text' => $text];
        };
        if (null === $disk) {
            $add('modulos.carpeta', self::UNKNOWN, 'no se puede leer la carpeta modules/');
        }
        if (!isset($db['rows']['modules'])) {
            foreach ($disk ?? [] as $name => $version) {
                $version = '' === (string) $version ? 'versión ilegible' : $version;
                $add("modulos.{$name}", self::INFO, "en disco · {$version}; no se sabe si está activo");
            }
        }
        if (!$db['connected']) {
            $add('base_datos.conexion', self::UNKNOWN, "no se pudo conectar ({$db['error']});"
                . ' sin comprobar: módulos activos, vocabularios, ajustes, trabajos y tamaños');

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
            // Sin la carpeta no se juzga la versión en disco: ya consta como no comprobada.
            $disk = $disk ?? array_column($rows['modules'], 2, 0);
            foreach (array_keys($installed + $disk) as $name) {
                $add("modulos.{$name}", ...self::module($installed[$name] ?? null, $disk[$name] ?? null));
            }
            $wanted = [
                'IsolatedSites' => [self::BLOCK, 'hace falta antes de instalar OERManager'],
                'CustomVocab' => [self::BLOCK, 'hace falta antes de instalar OERManager'],
                'AdvancedSearch' => [self::WARN, 'sin él no hay facetas públicas'],
                'Access' => [self::WARN, 'el vocabulario curation se importará a mano'],
            ];
            foreach ($wanted as $name => [$level, $effect]) {
                $reason = self::notLoaded($installed[$name] ?? null, $disk[$name] ?? null);
                $add("requisitos.{$name}", ...('' === $reason
                    ? [self::OK, 'activo']
                    : [$level, "{$reason}; {$effect}"]));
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
            $recent = array_column($rows['jobs_recent'] ?? [], 1, 0);
            $failing = [] !== $recent && !isset($recent['completed']);
            $add('trabajos.ultimo', ...(null !== $last && !$failing
                ? [self::OK, "último trabajo completado: {$last}"]
                : [self::WARN, 'ningún trabajo completado' . ($failing ? ' en los últimos 30 días' : '')
                    . ': comprobar que se ejecutan en segundo plano']));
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
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        ) . "\n";
    }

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
        if (!$valid || '' === $root || '' === $json || '-' === $root[0]) {
            self::complain(self::USAGE);

            return 2;
        }
        $root = rtrim($root, '/');
        if (!is_file("{$root}/application/Module.php") || !is_readable("{$root}/config/database.ini")) {
            self::complain("ERROR: no es una instalación de Omeka S, o no se puede leer config/database.ini.\n");

            return 2;
        }
        if (null !== $json && file_exists($json)) {
            self::complain("ERROR: el fichero del informe ya existe; no se sobrescribe.\n");

            return 2;
        }

        try {
            $checks = self::evaluate(self::gather($root));
            echo self::report($checks);
            if (null !== $json) {
                $content = self::json($checks);
                $file = @fopen($json, 'x');
                if (false === $file || false === fwrite($file, $content)) {
                    self::complain("ERROR: no se pudo escribir el fichero del informe.\n");

                    return 2;
                }
                fclose($file);
            }
        } catch (\Throwable $error) {
            // Sin el mensaje: el del controlador de la base de datos puede llevar usuario y dirección.
            self::complain('ERROR inesperado: ' . get_class($error) . ', línea ' . $error->getLine() . "\n");

            return 2;
        }

        return self::exitCode($checks);
    }

    /**
     * Lee un dato. Si la función que hace falta está desactivada en este
     * servidor, se pierde ese dato y no el informe.
     *
     * @return mixed
     */
    private static function attempt(callable $read)
    {
        try {
            return $read();
        } catch (\Throwable $error) {
            return null;
        }
    }

    /** Sin la constante STDERR, que no existe si el programa llega por la entrada estándar. */
    private static function complain(string $message): void
    {
        file_put_contents('php://stderr', $message);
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
        $store = self::configValue($config, 'Omeka\File\Store', 'aliases', 'File\Store');
        $path = self::configValue($config, 'base_path', 'local', "['local']") ?? "{$root}/files";
        preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents("{$root}/application/Module.php"), $found);
        $uid = self::attempt(static function () {
            // Sin la extensión posix, el dueño de /proc/self es el usuario del proceso (Linux).
            return function_exists('posix_geteuid') ? posix_geteuid() : @fileowner('/proc/self');
        });

        return [
            'php' => [
                'version' => PHP_VERSION,
                'extensions' => $extensions,
                'translit' => function_exists('iconv') && 'a' === @iconv('CP1252', 'UTF-8//TRANSLIT//IGNORE', 'a'),
                'memory_limit' => (string) ini_get('memory_limit'),
                'can_execute' => function_exists('exec') || function_exists('proc_open'),
            ],
            'user' => self::userName($uid) ?? 'desconocido',
            'root' => 0 === $uid,
            'files_owner' => false === $path ? null : self::userName(@fileowner($path)),
            'omeka_version' => $found[1] ?? null,
            'files' => [
                'local' => (null === $store || 'Omeka\File\Store\Local' === $store)
                    && (is_readable($local) || !file_exists($local)),
                'exists' => false === $path ? null : is_dir("{$path}/original"),
                'writable' => false !== $path && is_writable($path),
            ],
            'modules_writable' => is_writable("{$root}/modules"),
            'free' => ['omeka' => self::freeSpace($root), 'files' => self::freeSpace($path)],
            'cli' => self::attempt(static function () {
                return self::cliVersion();
            }),
            'disk_modules' => self::attempt(static function () use ($root) {
                return self::diskModules("{$root}/modules");
            }),
            'db' => self::database("{$root}/config/database.ini"),
        ];
    }

    /** @param int|false|null $uid */
    private static function userName($uid): ?string
    {
        if (!is_int($uid)) {
            return null;
        }
        $entry = self::attempt(static function () use ($uid) {
            return posix_getpwuid($uid);
        });

        return is_array($entry) ? $entry['name'] : "uid {$uid}";
    }

    /** @param string|false $path */
    private static function freeSpace($path): ?int
    {
        $bytes = false === $path ? false : self::attempt(static function () use ($path) {
            return @disk_free_space($path);
        });

        return is_float($bytes) ? (int) $bytes : null;
    }

    /** @return array<string, string>|null carpeta => versión, '' si no se puede leer; null si no se ve modules/ */
    private static function diskModules(string $directory): ?array
    {
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            return null;
        }
        $modules = [];
        foreach ($entries as $name) {
            if ('.' === $name[0] || !is_dir("{$directory}/{$name}")) {
                continue;
            }
            $ini = self::readIni("{$directory}/{$name}/config/module.ini", true);
            $modules[$name] = (string) ($ini['info']['version'] ?? $ini['version'] ?? '');
        }

        return $modules;
    }

    /** @return array<string, mixed>|null */
    private static function readIni(string $file, bool $sections): ?array
    {
        $ini = self::attempt(static function () use ($file, $sections) {
            return @parse_ini_file($file, $sections);
        });

        return is_array($ini) ? $ini : null;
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
        $ini = self::readIni($file, false);
        $host = (string) ($ini['host'] ?? '');
        $socket = (string) ($ini['unix_socket'] ?? '');
        $facts = [
            'connected' => false,
            'error' => '',
            'remote' => '' === $socket && !in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true),
            'rows' => [],
        ];
        // Omeka da preferencia a esta variable sobre database.ini.
        if ((bool) getenv('OMEKA_DB_CONNECTION_URL')) {
            return ['error' => 'Omeka usa la variable OMEKA_DB_CONNECTION_URL, que no se lee'] + $facts;
        }
        if (null === $ini) {
            return ['error' => 'no se puede interpretar config/database.ini'] + $facts;
        }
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
            return ['error' => 'código ' . $error->getCode()] + $facts;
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
}

// Un solo fichero para entregar: la clase y su arranque van juntos. Los tests lo
// cargan sin ejecutarlo definiendo esta constante; así también funciona cuando
// llega por la entrada estándar.
// phpcs:disable PSR1.Files.SideEffects
if (!defined('OER_CHECK_LIBRARY')) {
    // Nunca desde la web: si el fichero queda en una carpeta pública, cualquiera
    // podría pedir el informe del servidor.
    if ('cli' !== PHP_SAPI) {
        http_response_code(404);
        exit;
    }
    exit(Check::main(array_slice($_SERVER['argv'], 1)));
}
