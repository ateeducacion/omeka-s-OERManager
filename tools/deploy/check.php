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
}
