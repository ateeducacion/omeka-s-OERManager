<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowStatus;
use Omeka\Api\Representation\ItemRepresentation;
use PHPUnit\Framework\TestCase;

final class WorkflowEventTest extends TestCase
{
    /** TASK-106: who waits and since when, from the annotation of the status. */
    public function testAProposalSaysWhoSentItAndHowLongAgo(): void
    {
        $now = new \DateTimeImmutable('2026-12-26T10:00:00+00:00');
        $waiting = WorkflowEvent::waiting($this->item(WorkflowStatus::PROPOSED, '2026-12-20T09:00:00+00:00'), $now);

        $this->assertSame('Ana', $waiting['contributor']);
        $this->assertSame(6, $waiting['days']);
        $this->assertSame('2026-12-20', $waiting['when']->format('Y-m-d'));
        $future = $this->item(WorkflowStatus::PROPOSED, '2026-12-27T09:00:00+00:00');
        $this->assertSame(0, WorkflowEvent::waiting($future, $now)['days'], 'a clock ahead never gives a negative wait');
    }

    public function testNothingToSayWithoutAProposalOrAReadableDate(): void
    {
        $now = new \DateTimeImmutable('2026-12-26T10:00:00+00:00');

        $this->assertNull(WorkflowEvent::waiting($this->item(WorkflowStatus::PUBLISHED, '2026-12-20'), $now));
        $this->assertNull(WorkflowEvent::waiting($this->item(WorkflowStatus::PROPOSED, 'ayer mismo'), $now));
        $this->assertNull(WorkflowEvent::waiting($this->item(WorkflowStatus::PROPOSED, ''), $now));
        $this->assertNull(WorkflowEvent::waiting($this->item(null, ''), $now));
    }

    private function item(?string $status, string $modified): ItemRepresentation
    {
        $literal = static fn (string $text) => new class ($text) {
            public function __construct(private string $text)
            {
            }
            public function value(): string
            {
                return $this->text;
            }
        };
        $annotation = new class ($literal, $modified) {
            public function __construct(private \Closure $literal, private string $modified)
            {
            }
            public function value(string $term): object
            {
                return ($this->literal)('dcterms:modified' === $term ? $this->modified : 'Ana');
            }
        };
        $value = null === $status ? null : new class ($status, $annotation) {
            public function __construct(private string $status, private object $annotation)
            {
            }
            public function value(): string
            {
                return $this->status;
            }
            public function valueAnnotation(): object
            {
                return $this->annotation;
            }
        };
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('value')->willReturn($value);
        return $item;
    }
}
