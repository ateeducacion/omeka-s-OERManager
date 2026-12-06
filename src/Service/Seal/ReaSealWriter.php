<?php

declare(strict_types=1);

namespace OERManager\Service\Seal;

use OERManager\Service\DerivedValueWriter;
use OERManager\Service\Governance\GovernanceFields;
use OERManager\Service\Governance\IntegrityPolicy;
use OERManager\Service\MasterViewQuery;
use OERManager\Service\Workflow\StatusGuard;

/**
 * TASK-085: keeps the REA seal (`schema:additionalType` = ReaSeal::LABEL)
 * equal to what ReaSeal derives from the REA's licence, creator and rights
 * holder. Runs on the hydrated entity (`api.hydrate.post`), like
 * DerivedSubjectWriter, so every save path derives from the final values and
 * the same flush persists the change. Only public values count, because the
 * seal is public. Not a curation dimension: no annotations, no curation
 * event (ADR-0002, ADR-0015).
 *
 * Entities are duck-typed so the host tests can use doubles.
 */
class ReaSealWriter implements DerivedValueWriter
{
    /**
     * @param \Closure():?object $sealProperty the managed `schema:additionalType` Property, or null
     * @param \Closure():object $newValue a new `Omeka\Entity\Value`
     */
    public function __construct(
        private readonly \Closure $sealProperty,
        private readonly \Closure $newValue
    ) {
    }

    public function isRea(object $entity): bool
    {
        return MasterViewQuery::LEARNING_RESOURCE_CLASS_TERM === StatusGuard::term($entity->getResourceClass());
    }

    public function inSync(object $entity): bool
    {
        return !$this->isRea($entity) || $this->storedTexts($entity) === $this->desired($entity);
    }

    public function apply(object $entity): bool
    {
        if ($this->inSync($entity)) {
            return false;
        }
        $property = ($this->sealProperty)();
        if (null === $property) {
            return false;
        }
        $values = $entity->getValues();
        foreach ($this->stored($entity) as $value) {
            $values->removeElement($value);
        }
        foreach ($this->desired($entity) as $text) {
            $value = ($this->newValue)();
            $value->setResource($entity);
            $value->setProperty($property);
            $value->setType('literal');
            $value->setValue($text);
            $value->setIsPublic(true);
            $values->add($value);
        }
        return true;
    }

    /** @return list<string> [LABEL] when the REA qualifies, else none */
    private function desired(object $entity): array
    {
        $licences = [];
        $hasCreator = false;
        $hasRightsHolder = false;
        foreach ($entity->getValues() as $value) {
            if (!$value->isPublic()) {
                continue;
            }
            $term = StatusGuard::term($value->getProperty());
            if (IntegrityPolicy::LICENSE_TERM === $term) {
                $licences[] = $value->getUri();
            } elseif (GovernanceFields::CREATOR === $term) {
                $hasCreator = $hasCreator || self::isPresent($value);
            } elseif (GovernanceFields::RIGHTS_HOLDER === $term) {
                $hasRightsHolder = $hasRightsHolder || self::isPresent($value);
            }
        }
        return ReaSeal::qualifies($licences, $hasCreator, $hasRightsHolder) ? [ReaSeal::LABEL] : [];
    }

    /** A public item link, a URI or a non-blank text; a link to a private item says nothing public. */
    private static function isPresent(object $value): bool
    {
        $target = $value->getValueResource();
        if (null !== $target) {
            return (bool) $target->isPublic();
        }
        return '' !== trim((string) $value->getUri()) || '' !== trim((string) $value->getValue());
    }

    /** @return list<?string> one entry per stored seal value: its text when public and literal, else null */
    private function storedTexts(object $entity): array
    {
        return array_map(
            static fn (object $value): ?string => 'literal' === $value->getType() && $value->isPublic()
                ? (string) $value->getValue()
                : null,
            $this->stored($entity)
        );
    }

    /** @return list<object> the entity's stored values of ReaSeal::TERM */
    private function stored(object $entity): array
    {
        $stored = [];
        foreach ($entity->getValues() as $value) {
            if (ReaSeal::TERM === StatusGuard::term($value->getProperty())) {
                $stored[] = $value;
            }
        }
        return $stored;
    }
}
