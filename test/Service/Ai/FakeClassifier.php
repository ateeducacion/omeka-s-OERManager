<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Ai;

use OERManager\Service\Ai\ClassifierInterface;
use OERManager\Service\Content\ItemContext;

/**
 * Clasificador falso: registra el texto fino del contexto recibido y devuelve un
 * mapa fijo, para TDD del orquestador AiCataloguer.
 */
final class FakeClassifier implements ClassifierInterface
{
    /** @var array<string,int[]> */
    private array $result;
    /** @var array<string,array<int,string>> */
    private array $justifications;
    /** @var array<string,list<int>> */
    private array $suggestions;
    /** @var string[] */
    public array $received = [];
    /** @var list<array{courses:list<int>, subjects:list<int>}> */
    public array $hints = [];

    /**
     * @param array<string,int[]> $result
     * @param array<string,array<int,string>> $justifications
     * @param array<string,list<int>> $suggestions
     */
    public function __construct(array $result = [], array $justifications = [], array $suggestions = [])
    {
        $this->result = $result;
        $this->justifications = $justifications;
        $this->suggestions = $suggestions;
    }

    public function classify(ItemContext $context): array
    {
        $this->received[] = $context->fineText();
        $this->hints[] = $context->hint();
        return $this->result;
    }

    /** @return array<string,array<int,string>> */
    public function getJustifications(): array
    {
        return $this->justifications;
    }

    /** @return array<string,list<int>> */
    public function getSuggestions(): array
    {
        return $this->suggestions;
    }
}
