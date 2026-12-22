<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * TASK-088: what a person declares when proposing a REA (ADR-0027 addendum 1 §4).
 *
 * PROVISIONAL text (T-612 of memoria-rea-ate, §5): neither the content team
 * nor the legal services have validated it. When the text changes, VERSION
 * must change with it: the forms send the version the person read, and the
 * server refuses any other, so nobody accepts a text they did not see.
 *
 * The text is shown and recorded as written, never translated: the record
 * must be what was accepted.
 */
final class ResponsibleDeclaration
{
    public const VERSION = 'provisional-2026-12-22';

    /** Tells the record apart from the curation events, also in `dcterms:provenance` (ADR-0015). */
    public const MARKER = 'OERManager/responsible-declaration/1';

    public const ERROR = 'declaration_required';

    public const INTRO = 'Al proponer este recurso, declaro que:';

    public const POINTS = [
        'Soy su autor o autora, o tengo los derechos o la autorización necesarios para publicarlo con la '
            . 'licencia elegida.',
        'He indicado quién es el titular de los derechos, que es quien concede la licencia.',
        'La licencia elegida es compatible con la de todos los materiales ajenos que incluye el recurso, y he '
            . 'citado su procedencia.',
        'He indicado cómo debe citarse a las personas autoras.',
        'Tengo autorización para usar la imagen, la voz y los datos de las personas que aparecen en él, y la de '
            . 'sus representantes legales si son menores.',
        'Respondo de su contenido: es correcto y adecuado para el alumnado al que se dirige.',
    ];

    public const CLOSING = 'Entiendo que el Área de Tecnología Educativa solo comprueba los aspectos técnicos '
        . 'antes de publicarlo.';

    /** Whether what a form posted is the acceptance of the current text. */
    public static function accepts(mixed $posted): bool
    {
        return self::VERSION === $posted;
    }

    /** The whole accepted text, as it is recorded. */
    public static function record(): string
    {
        $lines = ['Declaración responsable aceptada (' . self::VERSION . ')', self::INTRO];
        foreach (self::POINTS as $index => $point) {
            $lines[] = ($index + 1) . '. ' . $point;
        }
        $lines[] = self::CLOSING;
        return implode("\n", $lines);
    }

    /** @return array{version:string,intro:string,points:list<string>,closing:string} what the forms show */
    public static function forForm(): array
    {
        return [
            'version' => self::VERSION,
            'intro' => self::INTRO,
            'points' => self::POINTS,
            'closing' => self::CLOSING,
        ];
    }
}
