<?php

declare(strict_types=1);

namespace OERManager\Service;

use OERManager\Service\Curriculum\CurModel;
use OERManager\Service\Curriculum\CurriculumSite;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\Governance\VocabEntries;
use Omeka\Api\Manager as ApiManager;

/**
 * What each drop-down of the configuration page offers (TASK-092): id => name,
 * and URI => name for the default licence. The stored value is still the id
 * (ADR-0013); the name is only what the administrator reads.
 *
 * Each list holds only what its field can use: a reason to reject is a plain
 * term, so a vocabulary of URIs is not offered there (CustomVocabTerms), and an
 * item set is offered as the curriculum only if it is identified as one.
 *
 * A list that cannot be read is null, not empty: CustomVocab is a soft
 * dependency, and the page must work and say so when it is inactive.
 */
final class ConfigChoices
{
    /** Vocabulary types each setting's reader understands; null = any. */
    private const VOCAB_TYPES = [
        GovernanceSettings::LICENCE_VOCAB_ID => ['uri'],
        GovernanceSettings::RESOURCE_TYPE_VOCAB_ID => null,
        GovernanceSettings::PUBLISHER_VOCAB_ID => ['uri', 'literal'],
        GovernanceSettings::REJECT_REASON_VOCAB_ID => ['literal'],
        GovernanceSettings::DISCARD_REASON_VOCAB_ID => ['literal'],
    ];

    public function __construct(private readonly ApiManager $api, private readonly VocabEntries $licences)
    {
    }

    /** @return array<string, array<int|string,string>|null> options by setting */
    public function all(): array
    {
        $sites = $this->names('sites', 'title');
        return $this->vocabularies() + [
            CurriculumSearch::AXIS_SETTING => $this->names('items', 'title', [
                'resource_class_term' => 'schema:DefinedTermSet',
            ]),
            CurriculumTerms::SCHEME_SETTING => $this->curricula(),
            GovernanceSettings::REA_TEMPLATE_ID => $this->names('resource_templates', 'label'),
            ReaSite::SETTING => $sites,
            CurriculumSite::SETTING => $sites,
            GovernanceSettings::DEFAULT_LICENCE => $this->licences(),
        ];
    }

    /** @return array<string, array<int,string>|null> */
    private function vocabularies(): array
    {
        $vocabs = $this->attempt(fn (): array => $this->api
            ->search('custom_vocabs', ['sort_by' => 'label', 'sort_order' => 'asc'])->getContent());
        $choices = [];
        foreach (self::VOCAB_TYPES as $setting => $types) {
            if (null === $vocabs) {
                $choices[$setting] = null;
                continue;
            }
            $names = [];
            foreach ($vocabs as $vocab) {
                if (null === $types || in_array($vocab->type(), $types, true)) {
                    $names[(int) $vocab->id()] = (string) $vocab->label();
                }
            }
            $choices[$setting] = self::distinct($names);
        }
        return $choices;
    }

    /**
     * Names only, never the resources: production has more than 800 sites.
     *
     * @param array<string,mixed> $query
     * @return array<int,string>|null
     */
    private function names(string $resource, string $field, array $query = []): ?array
    {
        return $this->attempt(fn (): array => self::distinct($this->api->search(
            $resource,
            $query + ['sort_by' => $field, 'sort_order' => 'asc'],
            ['returnScalar' => $field]
        )->getContent()));
    }

    /** @return array<int,string>|null */
    private function curricula(): ?array
    {
        return $this->attempt(function (): array {
            $names = [];
            foreach ($this->api->search('item_sets', CurModel::schemeQuery())->getContent() as $itemSet) {
                if ('' !== CurModel::schemeUri($itemSet)) {
                    $names[(int) $itemSet->id()] = (string) $itemSet->displayTitle();
                }
            }
            return self::distinct($names);
        });
    }

    /** @return array<string,string> URI => label; empty without a licence vocabulary */
    public function licences(): array
    {
        $names = [];
        foreach ($this->licences->entries() as $entry) {
            $uri = trim((string) ($entry['uri'] ?? ''));
            if ('' !== $uri) {
                $names[$uri] = (string) ($entry['label'] ?? $uri);
            }
        }
        return $names;
    }

    /**
     * Two sites may share a title: the id tells them apart.
     *
     * @param array<int,mixed> $names
     * @return array<int,string>
     */
    private static function distinct(array $names): array
    {
        $names = array_map(static fn (mixed $name): string => trim((string) $name), $names);
        $times = array_count_values($names);
        foreach ($names as $id => $name) {
            if ('' === $name || $times[$name] > 1) {
                $names[$id] = trim("$name (id $id)");
            }
        }
        return $names;
    }

    /** @param callable():array $read */
    private function attempt(callable $read): ?array
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
