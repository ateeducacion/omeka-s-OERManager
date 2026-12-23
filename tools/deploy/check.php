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
