<?php

declare(strict_types=1);

namespace OERManager\Service\Wizard;

/**
 * Four optional fields the wizard always offers (TASK-109, ADR-0049): the
 * language, the duration, the accessibility features and the use of AI, each in
 * a standard property and with a closed set of values, so that they can be
 * filtered and counted. A property the REA template already has is left as the
 * administrator set it there. Pure.
 */
final class DescriptiveFields
{
    public const LANGUAGE = 'dcterms:language';
    public const DURATION = 'lrmi:timeRequired';
    public const ACCESSIBILITY = 'schema:accessibilityFeature';
    public const AI_USE = 'schema:digitalSourceType';

    /** Minutes of one resource at most: a school year of daily classes. */
    private const MAX_MINUTES = 12000;

    /** BCP 47 / ISO 639 codes, the ones a machine reads in `inLanguage`. */
    private const LANGUAGES = [
        'es' => 'Español', // @translate
        'en' => 'Inglés', // @translate
        'fr' => 'Francés', // @translate
        'de' => 'Alemán', // @translate
        'it' => 'Italiano', // @translate
        'pt' => 'Portugués', // @translate
        'ar' => 'Árabe', // @translate
        'zh' => 'Chino', // @translate
        'mul' => 'Varios idiomas', // @translate
        'zxx' => 'Sin texto ni voz', // @translate
    ];

    /** Terms of the W3C Schema.org Accessibility Properties for Discoverability Vocabulary. */
    private const FEATURES = [
        'closedCaptions' => 'Los vídeos llevan subtítulos', // @translate
        'transcript' => 'El audio tiene transcripción', // @translate
        'audioDescription' => 'Los vídeos llevan audiodescripción', // @translate
        'signLanguage' => 'Incluye lengua de signos', // @translate
        'alternativeText' => 'Las imágenes tienen texto alternativo', // @translate
        'structuralNavigation' => 'Se navega por títulos y apartados', // @translate
        'highContrastDisplay' => 'Tiene un modo de alto contraste', // @translate
        'largePrint' => 'Tiene letra grande', // @translate
    ];

    /** Members of schema.org's IPTCDigitalSourceEnumeration. */
    private const AI = [
        'https://schema.org/CompositeWithTrainedAlgorithmicMediaDigitalSource'
            => 'Una parte se ha hecho con IA', // @translate
        'https://schema.org/TrainedAlgorithmicMediaDigitalSource'
            => 'Todo o casi todo se ha generado con IA', // @translate
    ];

    /**
     * The schema with the fields it lacks, at the end.
     *
     * @param array{data:list<array<string,mixed>>,anchoring:list<string>} $schema
     * @param callable(string):bool $installed whether Omeka has the property
     * @return array{data:list<array<string,mixed>>,anchoring:list<string>}
     */
    public static function addTo(array $schema, callable $installed): array
    {
        $present = array_column($schema['data'], 'term');
        foreach (self::fields() as $field) {
            if (!in_array($field['term'], $present, true) && $installed($field['term'])) {
                $schema['data'][] = $field + ['required' => false, 'vocabId' => null, 'descriptive' => true];
            }
        }
        return $schema;
    }

    /**
     * Whether a posted value can be stored in one of these fields.
     *
     * @param array<string,mixed> $field
     */
    public static function accepts(array $field, string $value): bool
    {
        if ('minutes' === $field['control']) {
            return 1 === preg_match('/^[1-9]\d{0,4}$/', $value) && (int) $value <= self::MAX_MINUTES;
        }
        foreach ($field['options'] as $option) {
            if ($value === ($option['uri'] ?? $option['value'])) {
                return true;
            }
        }
        return false;
    }

    /** @return list<array<string,mixed>> */
    private static function fields(): array
    {
        return [
            [
                'term' => self::LANGUAGE,
                'label' => 'Idioma', // @translate
                'control' => 'select',
                'dataType' => 'literal',
                'help' => 'El idioma del contenido.', // @translate
                'options' => self::options('value', self::LANGUAGES),
            ],
            [
                'term' => self::DURATION,
                'label' => 'Duración en minutos', // @translate
                'control' => 'minutes',
                'dataType' => 'literal',
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
                'help' => 'Cuánto se tarda en usarlo en clase, más o menos. Una sesión son unos 50 minutos.', // @translate
                'options' => [],
            ],
            [
                'term' => self::ACCESSIBILITY,
                'label' => 'Accesibilidad', // @translate
                'control' => 'checks',
                'dataType' => 'literal',
                'help' => 'Marca solo lo que cumple todo el recurso.', // @translate
                'options' => self::options('value', self::FEATURES),
            ],
            [
                'term' => self::AI_USE,
                'label' => 'Uso de inteligencia artificial', // @translate
                'control' => 'select',
                'dataType' => 'uri',
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
                'help' => 'Dilo si has usado IA para crear textos, imágenes, audio, vídeo o código. Si no, déjalo sin elegir.', // @translate
                'options' => self::options('uri', self::AI),
            ],
        ];
    }

    /**
     * @param array<string,string> $labels
     * @return list<array<string,string>>
     */
    private static function options(string $key, array $labels): array
    {
        $options = [];
        foreach ($labels as $value => $label) {
            $options[] = [$key => (string) $value, 'label' => $label];
        }
        return $options;
    }
}
