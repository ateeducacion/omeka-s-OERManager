<?php

declare(strict_types=1);

namespace OERManager\Service\Stats;

use Omeka\Api\Representation\ItemRepresentation;
use OERManager\Service\Governance\IntegrityPolicy;

/**
 * Extrae los "hechos" de las 5 dimensiones de RF-007/ADR-0004 de un item, en
 * la forma plana que consumen DimensionCounter/DimensionCrosser (puros). Es
 * la frontera puerto/adaptador: la única pieza de Stats que toca
 * ItemRepresentation — todo lo que sigue trabaja sobre arrays.
 */
final class DimensionFacts
{
    /**
     * Dimensiones resource:item (ADR-0004). La licencia no es un enlace a
     * item y se trata aparte.
     */
    public const DIMENSION_TERMS = [
        'etapa' => 'lrmi:educationalLevel',
        'materia' => 'schema:about',
        'eje' => 'dcterms:relation',
        'proyecto' => 'schema:isPartOf',
    ];

    /** ADR-0019: una sola fuente para el término de licencia. */
    public const LICENCE_TERM = IntegrityPolicy::LICENSE_TERM;

    /**
     * @param ItemRepresentation[] $items
     * @return array<int, array{etapa:int[],materia:int[],eje:int[],proyecto:int[],licencia:?string,
     *     licenceUris:list<string>,public:bool,year:?int,month:?string}>
     */
    public function extract(array $items): array
    {
        $facts = [];
        foreach ($items as $item) {
            $row = [];
            foreach (self::DIMENSION_TERMS as $key => $term) {
                $ids = [];
                foreach ($item->value($term, ['all' => true, 'default' => []]) as $value) {
                    $resource = $value->valueResource();
                    // Un literal en una property de enlace (D-3, ADR-0016) no
                    // resuelve a término: se omite del conteo en vez de romper.
                    if (null !== $resource) {
                        $ids[] = (int) $resource->id();
                    }
                }
                $row[$key] = array_values(array_unique($ids));
            }
            // TASK-115: grouped by the URI, not by the text stored with it, which varies.
            $licenceValue = $item->value(self::LICENCE_TERM);
            $row['licencia'] = null !== $licenceValue
                ? LicenceLabel::of($licenceValue->value(), $licenceValue->uri())
                : null;
            if ('' === $row['licencia']) {
                $row['licencia'] = null;
            }
            $row['licenceUris'] = array_values(array_unique(array_filter(array_map(
                static fn ($value): string => trim((string) $value->uri()),
                $item->value(self::LICENCE_TERM, ['all' => true, 'default' => []])
            ))));
            $row['public'] = (bool) $item->isPublic();
            $created = self::createdOf($item);
            $row['year'] = null === $created ? null : (int) $created->format('Y');
            $row['month'] = $created?->format('Y-m');
            $facts[(int) $item->id()] = $row;
        }
        return $facts;
    }

    /**
     * Creation date for the year filter (TASK-047, spec D6): the native
     * `o:created`, present on every item. `dcterms:created` is on 0 of the 20
     * container REA, so it is not read. Note it is the catalogue entry date.
     */
    private static function createdOf(ItemRepresentation $item): ?\DateTimeInterface
    {
        $created = $item->created();
        return $created instanceof \DateTimeInterface ? $created : null;
    }

    /**
     * Ids de término distintos usados en los hechos (etapa/materia/eje/proyecto),
     * para resolver sus títulos en UNA sola llamada batch (spec §4).
     *
     * @param array<int, array<string, int[]|string|null>> $facts
     * @return int[]
     */
    public function distinctResourceIds(array $facts): array
    {
        $ids = [];
        foreach ($facts as $row) {
            foreach (array_keys(self::DIMENSION_TERMS) as $key) {
                foreach ((array) ($row[$key] ?? []) as $id) {
                    $ids[(int) $id] = true;
                }
            }
        }
        return array_map('intval', array_keys($ids));
    }
}
