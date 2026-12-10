<?php

declare(strict_types=1);

namespace OERManager\Service\Content;

/**
 * Alineación curricular que declara un paquete eXeLearning en su iDevice
 * `lomloe` (TASK-057, RF-020): etapa, cursos, materias y los códigos de saberes
 * y criterios que eligieron sus autores. Solo saberes y criterios (decisión del
 * propietario, 2026-10-06): las competencias específicas no cuentan.
 *
 * El paquete es dato no confiable: se lee en memoria, con tope de tamaño, y el
 * XML se parsea sin red ni sustitución de entidades; un DOCTYPE que declara
 * entidades se rechaza. Las exportaciones escriben `<ode>` con o sin el
 * namespace ODE, así que se busca por nombre local.
 */
final class ElpxDeclaredAlignment
{
    private const DEFAULT_MAX_XML_BYTES = 10485760; // 10 MB, como max_entry_bytes del extractor
    private const MAX_JSON_DEPTH = 64;

    /**
     * iDevice types that carry the declaration. Every real package seen and the
     * upstream repository use `lomloe`; the owner named `curriculo_lomloe` as the
     * same iDevice (2026-12-10, ADR-0029), read with the same format.
     */
    public const TYPE_NAMES = ['lomloe', 'curriculo_lomloe'];

    public function __construct(private int $maxXmlBytes = self::DEFAULT_MAX_XML_BYTES)
    {
    }

    /**
     * @return array{
     *     stage: string,
     *     courses: list<string>,
     *     subjects: list<array{course: string, name: string}>,
     *     knowledge: list<string>,
     *     criteria: list<string>
     * }|null null si el paquete no declara alineación o no se puede leer
     */
    public function fromFile(string $path): ?array
    {
        if (!class_exists(\ZipArchive::class) || !is_file($path) || !is_readable($path)) {
            return null;
        }
        $zip = new \ZipArchive();
        if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
            return null;
        }
        try {
            $stat = $zip->statName('content.xml');
            if (false === $stat || (int) $stat['size'] > $this->maxXmlBytes) {
                return null;
            }
            $xml = $zip->getFromIndex((int) $stat['index'], $this->maxXmlBytes);
        } finally {
            $zip->close();
        }

        return is_string($xml) ? $this->fromContentXml($xml) : null;
    }

    /** @return array<string,mixed>|null mismo contrato que fromFile() */
    public function fromContentXml(string $xml): ?array
    {
        if ('' === trim($xml) || strlen($xml) > $this->maxXmlBytes || 1 === preg_match('/<!ENTITY/i', $xml)) {
            return null;
        }
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded) {
            return null;
        }

        $xp = new \DOMXPath($doc);
        $types = implode(' or ', array_map(static fn (string $t): string => '.="' . $t . '"', self::TYPE_NAMES));
        $query = '//*[local-name()="odeComponent"][*[local-name()="odeIdeviceTypeName"][' . $types . ']]'
            . '/*[local-name()="jsonProperties"]';
        foreach ($xp->query($query) ?: [] as $node) {
            $declared = self::fromJsonProperties(trim((string) $node->textContent));
            if (null !== $declared) {
                return $declared;
            }
        }
        return null;
    }

    /**
     * The declaration in one iDevice's `jsonProperties`. Public for the
     * extractor's declared piece (TASK-054 a), which already holds the JSON.
     *
     * @return array{stage: string, courses: list<string>, subjects: list<array{course: string, name: string}>,
     *     knowledge: list<string>, criteria: list<string>, statements: array<string,string>}|null
     */
    public static function fromJsonProperties(string $json): ?array
    {
        try {
            $data = json_decode($json, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return null;
        }
        if (!is_array($data)) {
            return null;
        }

        $courses = [];
        $subjects = [];
        $knowledge = [];
        $criteria = [];
        $statements = [];
        foreach ((array) ($data['lomloeSelections'] ?? []) as $selection) {
            if (!is_array($selection)) {
                continue;
            }
            $course = self::text($selection['nivel'] ?? '');
            $subject = self::text($selection['denominacion'] ?? '');
            $type = self::text($selection['type'] ?? '');
            $code = match ($type) {
                'saber' => self::text($selection['nombre'] ?? ''),
                'criterio' => self::text($selection['codigoCriterio'] ?? ''),
                default => '',
            };
            if ('' === $code) {
                continue; // competencias u otros tipos: fuera (decisión 2026-10-06)
            }
            if ('saber' === $type) {
                $knowledge[$code] = true;
                $statement = implode(' — ', array_filter([
                    self::text($selection['subtitulo1'] ?? ''),
                    self::text($selection['subtitulo2'] ?? ''),
                ], static fn (string $part): bool => '' !== $part));
            } else {
                $criteria[$code] = true;
                $statement = self::text($selection['descripcionCriterio'] ?? '');
            }
            if ('' !== $statement && !isset($statements[$code])) {
                $statements[$code] = $statement;
            }
            if ('' !== $course) {
                $courses[$course] = true;
                if ('' !== $subject) {
                    $subjects[$course . "\u{1F}" . $subject] = ['course' => $course, 'name' => $subject];
                }
            }
        }

        $selectedCourse = self::text($data['lomloeSelectedNivel'] ?? '');
        if (!$courses && '' !== $selectedCourse) {
            $courses[$selectedCourse] = true;
        }
        if (!$courses && !$knowledge && !$criteria) {
            return null;
        }

        return [
            'stage' => self::text($data['lomloeSelectedEtapa'] ?? ''),
            'courses' => array_keys($courses),
            'subjects' => array_values($subjects),
            'knowledge' => array_keys($knowledge),
            'criteria' => array_keys($criteria),
            'statements' => $statements,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }
}
