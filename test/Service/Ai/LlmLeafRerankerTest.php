<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Ai;

use OERManager\Service\Ai\JevLeafSelector;
use OERManager\Service\Ai\LlmLeafReranker;
use OERManager\Service\Ai\PromptBuilder;
use OERManager\Service\Ai\ResponseParser;
use OERManager\Service\Llm\LlmException;
use PHPUnit\Framework\TestCase;

/**
 * TASK-068 (second pass): a capable LLM re-orders Jev's most likely candidates.
 * Off unless wired (the evaluation set builds it in memory).
 */
final class LlmLeafRerankerTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private function candidates(int $n, int $from = 100): array
    {
        $rows = [];
        for ($i = 0; $i < $n; $i++) {
            $rows[] = ['id' => $from + $i, 'title' => 'Saber ' . $i, 'description' => 'Texto ' . $i];
        }
        return $rows;
    }

    public function testTheModelOrderIsKeptAndIndicesBecomeIds(): void
    {
        $llm = new FakeLlmClient(['{"selected": [{"i": 3, "why": "a"}, {"i": 1, "why": "b"}, {"i": 9, "why": "x"}]}']);
        $reranker = new LlmLeafReranker($llm, new PromptBuilder(), new ResponseParser());
        $out = $reranker->rerank('Ficha', $this->candidates(4), 'lrmi:teaches', 10);

        $this->assertSame([102, 100], $out['ids'], 'model order, out-of-range index dropped');
        $this->assertCount(1, $llm->calls);
        $this->assertStringContainsString('ordénalos', $llm->calls[0]['options']['system'] . $llm->calls[0]['messages'][0]['content']);
        $this->assertNotNull($out['usage']);
    }

    public function testAnUnreadableAnswerGivesNoRanking(): void
    {
        $reranker = new LlmLeafReranker(new FakeLlmClient(['no json']), new PromptBuilder(), new ResponseParser());
        $this->assertSame([], $reranker->rerank('Ficha', $this->candidates(3), 'lrmi:assesses', 10)['ids']);
    }

    /** Jev scores every candidate; the reranker sees only its pool of most likely and decides the proposal. */
    public function testJevWithARerankerProposesTheRerankedHeadOfItsPool(): void
    {
        // Jev: candidate c{i} has P = 0.9 - i*0.02 (100 most likely, then 101, ...).
        $model = new FakeDecisionModel(static fn (string $id): float => 0.9 - ((int) substr($id, 1)) * 0.02);
        // The reranker answers with indices into the pool of 5 it was shown: 4th, then 2nd.
        $llm = new FakeLlmClient(['{"selected": [{"i": 4, "why": "a"}, {"i": 2, "why": "b"}]}']);
        $selector = new JevLeafSelector(
            $model,
            new PromptBuilder(),
            0.6,
            200,
            ['lrmi:teaches' => 4],
            new LlmLeafReranker($llm, new PromptBuilder(), new ResponseParser()),
            5
        );
        $out = $selector->select('Ficha', $this->candidates(12), 'lrmi:teaches');

        $this->assertSame([103, 101], array_map(static fn (array $r): int => (int) $r['id'], $out['selected']));
        $this->assertSame([103, 101], $out['reranked']);
        $this->assertCount(12, $out['probabilities'], 'Jev still scores every candidate');
        $this->assertCount(2, $out['usage'], 'one Jev request and the rerank call');
        // Only the pool of 5 reached the reranker.
        $prompt = $llm->calls[0]['messages'][0]['content'];
        $this->assertStringContainsString('Saber 4', $prompt);
        $this->assertStringNotContainsString('Saber 5', $prompt);
    }

    public function testIfTheRerankerFailsJevDecidesAsBefore(): void
    {
        $model = new FakeDecisionModel(static fn (string $id): float => 0.9 - ((int) substr($id, 1)) * 0.02);
        $failing = new class implements \OERManager\Service\Llm\LlmClientInterface {
            public function chat(array $messages, array $options = []): \OERManager\Service\Llm\ChatResult
            {
                throw new LlmException('provider down');
            }

            public function supportsImages(): bool
            {
                return false;
            }

            public function supportsPdf(): bool
            {
                return false;
            }
        };
        $selector = new JevLeafSelector(
            $model,
            new PromptBuilder(),
            0.6,
            200,
            ['lrmi:teaches' => 2],
            new LlmLeafReranker($failing, new PromptBuilder(), new ResponseParser()),
            5
        );
        $out = $selector->select('Ficha', $this->candidates(6), 'lrmi:teaches');
        $this->assertSame([100, 101], array_map(static fn (array $r): int => (int) $r['id'], $out['selected']));
        $this->assertSame([], $out['reranked']);
    }
}
