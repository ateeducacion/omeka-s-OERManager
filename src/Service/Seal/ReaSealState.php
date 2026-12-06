<?php

declare(strict_types=1);

namespace OERManager\Service\Seal;

use OERManager\Service\Governance\GovernanceFields;
use OERManager\Service\Governance\IntegrityPolicy;

/**
 * TASK-085: the seal as the drawer's governance area shows it. Reads the
 * item representation with the same rule as ReaSealWriter (only public
 * values count) and compares it with the stored seal, so the curator sees
 * whether the REA has it and, when not, what is missing.
 *
 * Duck-typed on `ItemRepresentation::values()` and `ValueRepresentation`
 * (isPublic, uri, value, type, valueResource), so the host tests use doubles.
 */
final class ReaSealState
{
    /**
     * True when the REA stores exactly the seal, public: what the public site
     * shows and filters. The master table's icon reads it from the values the
     * row already holds, with no query per row.
     */
    public static function stored(object $item): bool
    {
        $texts = [];
        foreach ($item->values()[ReaSeal::TERM]['values'] ?? [] as $value) {
            $texts[] = 'literal' === $value->type() && $value->isPublic() ? (string) $value->value() : null;
        }
        return [ReaSeal::LABEL] === $texts;
    }

    /**
     * @return array{state:string, reasons:list<string>, stored:bool} state is
     *     ReaSeal::GRANTED, NOT_GRANTED or STALE; stored is what stored() says
     */
    public static function of(object $item): array
    {
        $licences = [];
        $hasCreator = false;
        $hasRightsHolder = false;
        $stored = [];
        foreach ($item->values() as $term => $property) {
            foreach ($property['values'] ?? [] as $value) {
                if (ReaSeal::TERM === $term) {
                    $stored[] = 'literal' === $value->type() && $value->isPublic() ? (string) $value->value() : null;
                    continue;
                }
                if (!$value->isPublic()) {
                    continue;
                }
                if (IntegrityPolicy::LICENSE_TERM === $term) {
                    $licences[] = $value->uri();
                } elseif (GovernanceFields::CREATOR === $term) {
                    $hasCreator = $hasCreator || self::isPresent($value);
                } elseif (GovernanceFields::RIGHTS_HOLDER === $term) {
                    $hasRightsHolder = $hasRightsHolder || self::isPresent($value);
                }
            }
        }
        $missing = ReaSeal::missing($licences, $hasCreator, $hasRightsHolder);
        $isStored = [ReaSeal::LABEL] === $stored;
        return [
            'state' => ReaSeal::status($missing, $isStored),
            'reasons' => $missing,
            'stored' => $isStored,
        ];
    }

    /** Same test as ReaSealWriter: a public item link, a URI or a non-blank text. */
    private static function isPresent(object $value): bool
    {
        $target = $value->valueResource();
        if (null !== $target) {
            return (bool) $target->isPublic();
        }
        return '' !== trim((string) $value->uri()) || '' !== trim((string) $value->value());
    }
}
