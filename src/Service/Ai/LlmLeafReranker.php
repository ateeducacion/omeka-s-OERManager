<?php

declare(strict_types=1);

namespace OERManager\Service\Ai;

use OERManager\Service\Llm\LlmClientInterface;
use OERManager\Service\Llm\LlmException;
use OERManager\Service\Llm\LlmUsage;

/**
 * TASK-068, second pass (owner, 2026-12-10): a capable LLM re-orders the
 * candidates Jev found most likely. Jev scores every candidate cheaply; this
 * model reads the resource and only the pool of Jev's most likely ones, and
 * returns them ranked, most relevant first. Experimental: nothing wires it in
 * production; the evaluation set builds it in memory (`--rerank=model`).
 *
 * The answer is model output: indices outside the pool are dropped, and an
 * unreadable or failed answer gives no ranking (the caller keeps Jev's).
 */
final class LlmLeafReranker
{
    private const LABELS = [
        'lrmi:teaches' => 'Saberes básicos',
        'lrmi:assesses' => 'Criterios de evaluación',
    ];

    private const GUIDANCE = 'Elige solo los que el recurso trabaja de verdad (no los que solo se mencionan) '
        . 'y ordénalos del más pertinente al menos pertinente. Como mucho %d.';

    public function __construct(
        private LlmClientInterface $llm,
        private PromptBuilder $prompts,
        private ResponseParser $parser,
        private int $maxTokens = 1024
    ) {
    }

    /**
     * @param list<array<string,mixed>> $pool Jev's most likely candidates, most likely first
     * @return array{ids: list<int>, usage: array<string,mixed>|null} ranked ids, most relevant first
     */
    public function rerank(string $content, array $pool, string $dimension, int $max): array
    {
        $pool = array_values($pool);
        if (!$pool) {
            return ['ids' => [], 'usage' => null];
        }
        $prompt = $this->prompts->buildSelectionPrompt(
            self::LABELS[$dimension] ?? self::LABELS['lrmi:teaches'],
            $pool,
            $content,
            0,
            sprintf(self::GUIDANCE, max(1, $max)),
            true
        );
        $startedAt = microtime(true);
        try {
            $response = $this->llm->chat(
                [['role' => 'user', 'content' => $prompt['user']]],
                ['system' => $prompt['system'], 'json' => true, 'max_tokens' => $this->maxTokens]
            );
        } catch (LlmException $e) {
            return ['ids' => [], 'usage' => null];
        }
        $ids = [];
        foreach (array_keys($this->parser->parseSelections($response->text())) as $index) {
            $row = $pool[$index - 1] ?? null;
            if (null !== $row && count($ids) < max(1, $max)) {
                $ids[] = (int) $row['id'];
            }
        }
        return ['ids' => $ids, 'usage' => LlmUsage::of($response, $startedAt)];
    }
}
