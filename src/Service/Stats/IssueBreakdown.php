<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use OERManager\Service\Governance\IntegrityPolicy;

/**
 * Why REA have integrity warnings (TASK-115): how many have each one, those
 * that stop a publication first. Pure: it reads the issues that IntegrityPolicy
 * already found.
 */
final class IssueBreakdown
{
    /** Short names, by code and field or by code alone. */
    private const LABELS = [
        'missing_alignment|lrmi:educationalLevel' => 'Sin curso', // @translate
        'missing_alignment|schema:about' => 'Sin materia', // @translate
        'missing_alignment|lrmi:teaches' => 'Sin saberes', // @translate
        'missing_alignment|lrmi:assesses' => 'Sin criterios de evaluación', // @translate
        'literal_in_link_property|lrmi:educationalLevel' => 'Curso escrito como texto, sin enlazar', // @translate
        'literal_in_link_property|schema:about' => 'Materia escrita como texto, sin enlazar', // @translate
        'literal_in_link_property|lrmi:teaches' => 'Saberes escritos como texto, sin enlazar', // @translate
        'literal_in_link_property|lrmi:assesses' => 'Criterios escritos como texto, sin enlazar', // @translate
        'missing_required|lrmi:learningResourceType' => 'Sin tipo de recurso', // @translate
        'missing_required|dcterms:title' => 'Sin título', // @translate
        'missing_required|dcterms:description' => 'Sin descripción', // @translate
        'missing_license' => 'Sin licencia', // @translate
        'license_not_uri' => 'Licencia escrita como texto, sin dirección', // @translate
        'license_not_in_vocab' => 'Licencia fuera de la lista aprobada', // @translate
        'missing_rea_site' => 'Fuera del sitio REA', // @translate
        'missing_downloadable' => 'Sin fichero descargable', // @translate
        'published_out_of_flow' => 'Público sin el estado Publicado', // @translate
        'accessibility_warning' => 'Con un aviso de accesibilidad', // @translate
        'retired_term' => 'Enlaza con un término retirado del currículo', // @translate
        'dead_link' => 'Enlace a un recurso que ya no existe', // @translate
    ];

    /** The list of the master view with those same REA (TASK-116); a reason that is not here has no such list. */
    private const FILTERS = [
        'missing_alignment|lrmi:educationalLevel' => ['missing' => ['course']],
        'missing_alignment|schema:about' => ['missing' => ['subject']],
        'missing_alignment|lrmi:teaches' => ['missing' => ['knowledge']],
        'missing_alignment|lrmi:assesses' => ['missing' => ['criteria']],
        'missing_required|lrmi:learningResourceType' => ['missing' => ['resource_type']],
        'missing_required|dcterms:title' => ['missing' => ['title']],
        'missing_required|dcterms:description' => ['missing' => ['description']],
        'missing_license|dcterms:license' => ['missing' => ['licence']],
        'published_out_of_flow|curation:status' => ['status' => 'out_of_flow'],
    ];

    /**
     * @param iterable<list<array{severity:string, code:string, field:string, message:string}>> $issuesByRea
     * @return list<array{key:string, label:string, blocks:bool, filter:?array<string,mixed>, count:int}>
     */
    public function build(iterable $issuesByRea): array
    {
        $rows = [];
        foreach ($issuesByRea as $issues) {
            $seen = [];
            foreach ($issues as $issue) {
                $label = self::label($issue);
                if (isset($seen[$label])) {
                    continue;
                }
                $seen[$label] = true;
                $key = $issue['code'] . '|' . $issue['field'];
                $rows[$label] ??= [
                    'key' => $key,
                    'label' => $label,
                    'blocks' => IntegrityPolicy::blocksPublish($issue['code']),
                    'filter' => self::FILTERS[$key] ?? null,
                    'count' => 0,
                ];
                $rows[$label]['count']++;
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$b['blocks'], $b['count']] <=> [$a['blocks'], $a['count']]
            ?: strnatcasecmp($a['label'], $b['label']));
        return $rows;
    }

    /** The short name of a code that comes without its field, as the report of an import gives it (TASK-118). */
    public static function codeLabel(string $code): string
    {
        return self::LABELS[$code]
            ?? ('missing_required' === $code ? 'Sin un campo obligatorio' : $code); // @translate
    }

    /** @param array{severity:string, code:string, field:string, message:string} $issue */
    public static function label(array $issue): string
    {
        return self::LABELS[$issue['code'] . '|' . $issue['field']]
            ?? self::LABELS[$issue['code']]
            ?? ('missing_required' === $issue['code']
                ? 'Sin el campo obligatorio ' . $issue['field']
                : $issue['message']);
    }
}
