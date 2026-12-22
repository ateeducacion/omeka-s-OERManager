<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Ai;

use OERManager\Service\Ai\PromptBuilder;
use OERManager\Service\Ai\ResponseParser;
use OERManager\Service\Ai\TagClassifier;
use OERManager\Service\Content\ItemContext;
use PHPUnit\Framework\TestCase;

/**
 * TDD del clasificador de ejes temáticos (dcterms:relation): los ejes en un
 * único prompt; el LLM devuelve índices que se mapean a ids por posición.
 */
final class TagClassifierTest extends TestCase
{
    private function make(FakeTermResolver $resolver, FakeLlmClient $llm): TagClassifier
    {
        return new TagClassifier($llm, $resolver, new PromptBuilder(), new ResponseParser());
    }

    public function testSelectsAxesAndMapsToIds(): void
    {
        $resolver = new FakeTermResolver([
            'dcterms:relation' => [
                ['id' => 50, 'title' => 'Patrimonio'],
                ['id' => 51, 'title' => 'STEAM'],
                ['id' => 52, 'title' => 'AICLE'],
            ],
        ]);
        $llm = new FakeLlmClient(['{"selected":[2,1]}']); // STEAM, Patrimonio

        $result = $this->make($resolver, $llm)->classify(new ItemContext('recurso STEAM sobre patrimonio', ''));

        $this->assertSame([51, 50], $result['dcterms:relation']);
        $this->assertCount(1, $resolver->calls);
        $this->assertSame('dcterms:relation', $resolver->calls[0]['dimension']);
    }

    /** TASK-086: a REA has three axes at most; the model's order is its relevance. */
    public function testKeepsTheFirstThreeAxesAndAsksForThreeAtMost(): void
    {
        $resolver = new FakeTermResolver(['dcterms:relation' => array_map(
            static fn (int $id): array => ['id' => $id, 'title' => 'Eje ' . $id],
            range(50, 55)
        )]);
        $llm = new FakeLlmClient(['{"selected":[5,1,4,2,3]}']);

        $result = $this->make($resolver, $llm)->classify(new ItemContext('contenido', ''));

        $this->assertSame([54, 50, 53], $result['dcterms:relation']);
        $this->assertStringContainsString('Elige como máximo 3', $llm->calls[0]['messages'][0]['content']);
    }

    /** TASK-086: the model classifies against each axis's definition, not only its name. */
    public function testSendsTheDefinitionOfEachAxis(): void
    {
        $resolver = new FakeTermResolver(['dcterms:relation' => [
            ['id' => 50, 'title' => 'Cultura clásica', 'description' => 'Recursos sobre latín y griego.'],
        ]]);
        $llm = new FakeLlmClient(['{"selected":[1]}']);

        $this->make($resolver, $llm)->classify(new ItemContext('contenido', ''));

        $this->assertStringContainsString(
            'Recursos sobre latín y griego. (Cultura clásica)',
            $llm->calls[0]['messages'][0]['content']
        );
    }

    public function testNoAxesConfiguredReturnsEmpty(): void
    {
        $resolver = new FakeTermResolver([]);
        $llm = new FakeLlmClient(['{"selected":[1]}']);
        $this->assertSame([], $this->make($resolver, $llm)->classify(new ItemContext('contenido', '')));
    }

    public function testNoSelectionOmitsDimension(): void
    {
        $resolver = new FakeTermResolver(['dcterms:relation' => [['id' => 50, 'title' => 'Patrimonio']]]);
        $llm = new FakeLlmClient(['{"selected":[]}']);
        $this->assertSame([], $this->make($resolver, $llm)->classify(new ItemContext('contenido', '')));
    }

    public function testPassesTemperatureToLlmWhenConfigured(): void
    {
        // Perfil de inferencia compartido (paridad entre proveedores).
        $resolver = new FakeTermResolver(['dcterms:relation' => [['id' => 50, 'title' => 'Patrimonio']]]);
        $llm = new FakeLlmClient(['{"selected":[1]}']);
        $classifier = new TagClassifier($llm, $resolver, new PromptBuilder(), new ResponseParser(), 1024, 0.2);

        $classifier->classify(new ItemContext('contenido', ''));

        $this->assertSame(0.2, $llm->calls[0]['options']['temperature']);
    }

    public function testOmitsTemperatureWhenNotConfigured(): void
    {
        // Sin temperatura configurada NO se envía (los Opus 4.6+ la rechazan).
        $resolver = new FakeTermResolver(['dcterms:relation' => [['id' => 50, 'title' => 'Patrimonio']]]);
        $llm = new FakeLlmClient(['{"selected":[1]}']);

        $this->make($resolver, $llm)->classify(new ItemContext('contenido', ''));

        $this->assertArrayNotHasKey('temperature', $llm->calls[0]['options']);
    }
}
