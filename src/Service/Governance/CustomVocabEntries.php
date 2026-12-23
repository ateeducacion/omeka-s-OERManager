<?php

declare(strict_types=1);

namespace OERManager\Service\Governance;

use Omeka\Api\Manager as ApiManager;

/**
 * Reader for VocabEntries over a CustomVocab of URIs (`uri`, `label`) or of
 * terms (`value`). A vocabulary made from an item set yields no entries. A
 * missing vocabulary, or an inactive CustomVocab, throws, and VocabEntries
 * turns that into «unresolved».
 */
final class CustomVocabEntries
{
    public function __construct(private readonly ApiManager $api)
    {
    }

    /** @return list<array<string,string>> */
    public function __invoke(int $id): array
    {
        $vocab = $this->api->read('custom_vocabs', $id)->getContent();
        $entries = [];
        if ('uri' === $vocab->type()) {
            foreach (($vocab->listUriLabels() ?? []) as $uri => $label) {
                $entry = ['uri' => (string) $uri];
                if (null !== $label && '' !== (string) $label) {
                    $entry['label'] = (string) $label;
                }
                $entries[] = $entry;
            }
            return $entries;
        }
        foreach (($vocab->listTerms() ?? []) as $term) {
            $entries[] = ['value' => (string) $term];
        }
        return $entries;
    }
}
