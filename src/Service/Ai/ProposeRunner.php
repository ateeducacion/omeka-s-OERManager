<?php

namespace OERManager\Service\Ai;

use OERManager\Service\Content\MediaSourceInterface;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;

/**
 * Ensambla el payload de propuesta para el navegador a partir de un itemId: lee el
 * item, construye el texto de metadatos, obtiene medios, llama al propose y
 * enriquece el alineamiento a chips {id,title}. Centraliza lo que antes estaba en
 * IndexController para que el AiProposeJob (2º plano) lo reutilice (TASK-020). No
 * escribe nada en el catálogo.
 */
final class ProposeRunner
{
    private ?\Closure $declaredReader;
    private ?\Closure $declaredResolver;

    /**
     * @param (callable(string):?array)|null $declaredReader ADR-0029: the declaration of a file
     *     (ElpxDeclaredAlignment::fromFile); null reads none
     * @param (callable(array):array)|null $declaredResolver DeclaredAlignmentResolver::resolve
     */
    public function __construct(
        private ApiManager $api,
        private AiCataloguer $cataloguer,
        private MediaSourceInterface $mediaSource,
        ?callable $declaredReader = null,
        ?callable $declaredResolver = null,
        private bool $useExistingAnchor = true
    ) {
        $this->declaredReader = null === $declaredReader ? null : \Closure::fromCallable($declaredReader);
        $this->declaredResolver = null === $declaredResolver ? null : \Closure::fromCallable($declaredResolver);
    }

    /** @return array<string,mixed> */
    public function run(int $itemId, ?ProgressReporter $progress = null): array
    {
        $item = $this->api->read('items', $itemId)->getContent();
        $files = $this->mediaSource->filesFor($itemId);
        $proposal = $this->cataloguer->propose(
            $this->itemMetadataText($item),
            $files,
            $this->mediaSource->imagesFor($itemId),
            $progress,
            $this->declared($files),
            // Decision 2026-12-16: the REA's own courses and subjects start the search.
            $this->useExistingAnchor ? self::existingAnchor($item) : []
        );

        $payload = [
            'alignment' => $this->enrichLabels($proposal['alignment']),
            'justifications' => $proposal['justifications'] ?? [],
            'content' => $proposal['content'],
            'debug' => $proposal['debug'],
        ];
        if (isset($proposal['declared'])) {
            $payload['declared'] = $proposal['declared'];
        }
        // TASK-068 option 2: ids only; the review takes their text from the curriculum tree.
        if (!empty($proposal['suggestions'])) {
            $payload['suggestions'] = $proposal['suggestions'];
        }
        return $payload;
    }

    /**
     * The REA's own course and course-subject ids (resource values only; a
     * literal is not an anchor). Ids, never text: the classifier resolves them
     * in the curriculum and searches inside them first.
     *
     * @return array{courses:list<int>, subjects:list<int>}
     */
    private static function existingAnchor(ItemRepresentation $item): array
    {
        $ids = static function (string $term) use ($item): array {
            $out = [];
            foreach ($item->value($term, ['all' => true, 'default' => []]) as $value) {
                $target = $value->valueResource();
                if (null !== $target) {
                    $out[] = (int) $target->id();
                }
            }
            return $out;
        };
        return ['courses' => $ids('lrmi:educationalLevel'), 'subjects' => $ids('schema:about')];
    }

    /**
     * ADR-0029: the anchoring the first declaring file (an eXeLearning package
     * with a `lomloe` iDevice) declares, resolved in the curriculum. Package
     * data: read in memory with ElpxDeclaredAlignment's caps, and only its
     * codes and labels reach the resolver, which accepts nothing it cannot find.
     *
     * @param array<int,array{path?:string}> $files
     * @return array{alignment: array<string,list<int>>, unresolved: list<array<string,string>>}|null
     */
    private function declared(array $files): ?array
    {
        if (null === $this->declaredReader || null === $this->declaredResolver) {
            return null;
        }
        foreach ($files as $file) {
            $path = (string) ($file['path'] ?? '');
            if ('' === $path) {
                continue;
            }
            $declaration = ($this->declaredReader)($path);
            if (null === $declaration) {
                continue;
            }
            $resolved = ($this->declaredResolver)($declaration);
            $unresolved = (array) ($resolved['unresolved'] ?? []);
            unset($resolved['unresolved']);
            return ['alignment' => $resolved, 'unresolved' => array_values($unresolved)];
        }
        return null;
    }

    private function itemMetadataText(ItemRepresentation $item): string
    {
        $parts = [];
        $title = trim((string) $item->displayTitle(''));
        if ('' !== $title) {
            $parts[] = $title;
        }
        foreach ($item->values() as $info) {
            foreach ($info['values'] as $value) {
                if ('literal' !== $value->type()) {
                    continue;
                }
                $text = trim((string) $value->value());
                // TASK-011: a stored AI proposal is machine data, not text about the resource.
                if ('' !== $text && !StoredProposal::isProposal($text)) {
                    $parts[] = $text;
                }
            }
        }
        return implode("\n", array_values(array_unique($parts)));
    }

    /**
     * @param array<string,int[]> $alignment
     * @return array<string,array<int,array{id:int,title:string}>>
     */
    private function enrichLabels(array $alignment): array
    {
        $out = [];
        foreach ($alignment as $term => $ids) {
            $list = [];
            foreach ($ids as $id) {
                try {
                    $title = (string) $this->api->read('items', (int) $id)->getContent()->displayTitle();
                } catch (\Exception $e) {
                    continue;
                }
                $list[] = ['id' => (int) $id, 'title' => $title];
            }
            if ($list) {
                $out[$term] = $list;
            }
        }
        return $out;
    }
}
