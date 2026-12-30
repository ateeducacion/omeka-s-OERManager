<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-118: what LotFile, LotUrlPolicy, LotImporter and OmekaLotFetcher report, in the words of the screen.
 * The report itself keeps their codes, which are part of its format. A message that is not here (an exception
 * of Omeka, for example) is shown as it came.
 */
final class LotMessages
{
    private const EXACT = [
        // The file.
        'The lot must be a JSON object.' => 'El fichero no es un lote: no contiene un objeto JSON.', // @translate
        'Unknown format: expected "oermanager-lot/1".' => 'El formato no es «oermanager-lot/1».', // @translate
        'lot.key must be 1 to 64 lowercase letters, digits or hyphens.'
            => 'La clave del lote (lot.key) solo admite de 1 a 64 minúsculas, cifras o guiones.', // @translate
        'lot.title is required.' => 'Falta el título del lote (lot.title).', // @translate
        'resources must be a non-empty list.' => 'El lote no contiene recursos.', // @translate
        // One resource.
        'Duplicate key in the lot.' => 'La clave está repetida en el lote.', // @translate
        'key must be "source:id" (for example formidable:1234).'
            => 'La clave debe tener la forma «origen:id», por ejemplo formidable:1234.', // @translate
        'dcterms:created must be a date YYYY-MM-DD.' => 'dcterms:created debe ser una fecha AAAA-MM-DD.', // @translate
        'Every link needs a url.' => 'Cada enlace necesita una url.', // @translate
        'Every medium needs a url, a role (resource or gallery) and a kind (file or scorm).'
            // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
            => 'Cada fichero necesita una url, un papel (resource o gallery) y una clase (file o scorm).', // @translate
        'thumbnail must be a URL.' => 'La miniatura (thumbnail) debe ser una URL.', // @translate
        // A value left out.
        'no licence vocabulary configured' => 'no hay vocabulario de licencias configurado', // @translate
        'not in the licence vocabulary' => 'no está en el vocabulario de licencias', // @translate
        'not a term of the resource type vocabulary' => 'no está en el vocabulario de tipos de recurso', // @translate
        'no current cur: term' => 'no hay un término vigente del currículo con ese identificador', // @translate
        'no axis term' => 'no hay una temática con ese identificador', // @translate
        'more than three axes' => 'hay más de tres temáticas', // @translate
        'not an http(s) URL' => 'no es una dirección http(s)', // @translate
        // A file.
        'not https' => 'no usa https', // @translate
        'credentials or port in the URL' => 'la dirección lleva credenciales o puerto', // @translate
        'host not allowed' => 'el servidor no está entre los permitidos', // @translate
        'size not announced' => 'el servidor no dice cuánto ocupa', // @translate
        'larger than the limit' => 'supera el tamaño máximo', // @translate
        'too many redirects' => 'redirige demasiadas veces', // @translate
        'redirect at download time' => 'redirige a otra dirección al descargarlo', // @translate
        'HTTP 0' => 'no hay conexión con el servidor', // @translate
        // Warnings of a created resource.
        'thumbnail_failed' => 'No se ha podido guardar la miniatura.', // @translate
        'thumbnail_refused' => 'La miniatura no se ha podido descargar.', // @translate
        'only_gallery_media' => 'Solo tiene imágenes de galería: falta el fichero del recurso.', // @translate
        'template_not_set'
            => 'Queda sin la plantilla: le falta algún campo obligatorio.', // @translate
        'scorm_as_zip'
            => 'Un paquete SCORM se ha guardado como ZIP: no se podrá abrir en la página.', // @translate
        'integrity_check_failed' => 'No se ha podido comprobar qué le falta para publicarse.', // @translate
    ];

    /** Pattern => text; the text takes what the pattern captures. */
    private const PATTERNS = [
        '/^HTTP (\d+)\z/' => 'el servidor responde con el código %s', // @translate
        '/^cut to (\d+) characters\z/' => 'se corta a %s caracteres', // @translate
        '/^more than (\d+) values\z/' => 'hay más de %s valores', // @translate
        '/^resources holds more than (\d+) records: split the lot\.\z/'
            => 'El lote tiene más de %s recursos: divídelo.', // @translate
        '/^media holds more than (\d+) entries\.\z/' => 'Tiene más de %s ficheros.', // @translate
        '/^(\S+) is required\.\z/' => 'Falta %s.', // @translate
        '/^(\S+) must be a string\.\z/' => '%s debe ser un texto.', // @translate
        '/^(\S+) must be a list of strings\.\z/' => '%s debe ser una lista de textos.', // @translate
        '/^(\S+) must be a list\.\z/' => '%s debe ser una lista.', // @translate
        '/^Every entry of (\S+) must be an object\.\z/' => 'Cada elemento de %s debe ser un objeto.', // @translate
        '/^download failed: (.*)\z/s' => 'la descarga ha fallado: %s', // @translate
    ];

    /** @param callable(string):string $translate */
    public static function say(string $message, callable $translate): string
    {
        if (str_starts_with($message, 'redirect: ')) {
            $reason = self::say(substr($message, strlen('redirect: ')), $translate);
            return sprintf($translate('redirige a otra dirección: %s'), $reason); // @translate
        }
        if (isset(self::EXACT[$message])) {
            return $translate(self::EXACT[$message]);
        }
        foreach (self::PATTERNS as $pattern => $text) {
            if (preg_match($pattern, $message, $match)) {
                return sprintf($translate($text), $match[1]);
            }
        }
        // The errors of one resource arrive together, one sentence each.
        $sentences = preg_split('/(?<=\.) /', $message) ?: [$message];
        return 1 === count($sentences) ? $message
            : implode(' ', array_map(static fn (string $one): string => self::say($one, $translate), $sentences));
    }
}
