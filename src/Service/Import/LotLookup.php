<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-072: what oer:import-lot asks the catalogue, kept behind an interface so LotImporter is tested on
 * the host. OmekaLotLookup is the implementation; every lookup is read only.
 */
interface LotLookup
{
    /** The `lrmi:LearningResource` class, or null when the vocabulary is missing. */
    public function reaClassId(): ?int;

    /** The REA that already carries the import key in `dcterms:identifier`, or null. */
    public function existingItemId(string $key): ?int;

    /** The lot's item set, found by its key in `dcterms:identifier`, or null. */
    public function lotItemSetId(string $lotKey): ?int;

    /**
     * The URIs of the approved licence vocabulary (`oermanager_licence_vocab_id`), or null when it is not
     * configured, in which case no licence is written.
     *
     * @return list<string>|null
     */
    public function licenceUris(): ?array;

    /** @return list<string> the terms of the resource type vocabulary (`oermanager_resource_type_vocab_id`) */
    public function resourceTypes(): array;

    /** The data type a resource type is written with: `customvocab:N`, or `literal` without a vocabulary. */
    public function resourceTypeDataType(): string;

    /** The current `cur:` term of class $classTerm whose `dcterms:identifier` is $identifier, or null. */
    public function curriculumId(string $classTerm, string $identifier): ?int;

    /** The term of the configured axes set whose `dcterms:identifier` is $identifier, or null. */
    public function axisId(string $identifier): ?int;
}
