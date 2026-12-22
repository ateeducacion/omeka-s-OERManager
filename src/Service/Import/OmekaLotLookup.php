<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\ResourceTypeVocab;
use Omeka\Api\Manager as ApiManager;

/**
 * TASK-072: LotLookup on the catalogue. Read only. A curriculum or axis identifier resolves only when it
 * names exactly one term (CurModel::exactQuery asks for two rows to tell a unique match from an ambiguous
 * one); current curriculum terms only, as everywhere else (ADR-0022).
 */
class OmekaLotLookup implements LotLookup
{
    public function __construct(
        private readonly ApiManager $api,
        private readonly CurriculumTerms $terms,
        private readonly VocabEntries $licences,
        private readonly ResourceTypeVocab $resourceTypes,
        private readonly ?int $resourceTypeVocabId,
        private readonly ?int $axisSetId
    ) {
    }

    public function reaClassId(): ?int
    {
        $classes = $this->api->search('resource_classes', ['term' => 'lrmi:LearningResource'])->getContent();
        return $classes ? (int) $classes[0]->id() : null;
    }

    public function existingItemId(string $key): ?int
    {
        return $this->firstId('items', $this->byIdentifier($key));
    }

    public function lotItemSetId(string $lotKey): ?int
    {
        return $this->firstId('item_sets', $this->byIdentifier($lotKey));
    }

    public function licenceUris(): ?array
    {
        return $this->licences->uris();
    }

    public function resourceTypes(): array
    {
        return $this->resourceTypes->values();
    }

    public function resourceTypeDataType(): string
    {
        return null !== $this->resourceTypeVocabId && $this->resourceTypeVocabId > 0
            ? 'customvocab:' . $this->resourceTypeVocabId
            : 'literal';
    }

    public function curriculumId(string $classTerm, string $identifier): ?int
    {
        $schemeId = $this->terms->schemeId();
        $classId = $this->terms->classId($classTerm);
        if (null === $schemeId || null === $classId) {
            return null;
        }
        $matches = $this->api->search(
            'items',
            CurModel::exactQuery($schemeId, $classId, CurModel::IDENTIFIER, $identifier)
        )->getContent();
        return 1 === count($matches) ? (int) $matches[0]->id() : null;
    }

    public function axisId(string $identifier): ?int
    {
        if (null === $this->axisSetId || $this->axisSetId <= 0) {
            return null;
        }
        $query = $this->byIdentifier($identifier);
        $query['property'][] = ['property' => CurriculumSearch::IN_TERMSET_TERM, 'type' => 'res',
            'text' => (string) $this->axisSetId, 'joiner' => 'and'];
        $query['per_page'] = 2;
        $matches = $this->api->search('items', $query)->getContent();
        return 1 === count($matches) ? (int) $matches[0]->id() : null;
    }

    /** @return array<string,mixed> `text` must be scalar: the core trims it */
    private function byIdentifier(string $value): array
    {
        return [
            'property' => [['property' => 'dcterms:identifier', 'type' => 'eq', 'text' => $value]],
            'page' => 1,
            'per_page' => 1,
        ];
    }

    /** @param array<string,mixed> $query */
    private function firstId(string $resource, array $query): ?int
    {
        $found = $this->api->search($resource, $query)->getContent();
        return $found ? (int) $found[0]->id() : null;
    }
}
