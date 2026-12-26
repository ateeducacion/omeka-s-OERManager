<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\PublicationRecord;
use OERManager\Service\Workflow\WorkflowEvent;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ResourceClassRepresentation;
use PHPUnit\Framework\TestCase;

/** TASK-113, ADR-0052: the record says only what the catalogue holds. */
final class PublicationRecordTest extends TestCase
{
    /** @param array<string,string> $annotation */
    private static function value(string $text, bool $public = true, array $annotation = [], string $uri = ''): object
    {
        return new class ($text, $public, $annotation, $uri) {
            public function __construct(
                private string $text,
                private bool $public,
                private array $annotation,
                private string $uri
            ) {
            }
            public function value(): string
            {
                return $this->text;
            }
            public function uri(): string
            {
                return $this->uri;
            }
            public function isPublic(): bool
            {
                return $this->public;
            }
            public function valueAnnotation(): ?object
            {
                return [] === $this->annotation ? null : new class ($this->annotation) {
                    public function __construct(private array $terms)
                    {
                    }
                    public function value(string $term): ?object
                    {
                        return !isset($this->terms[$term]) ? null : new class ($this->terms[$term]) {
                            public function __construct(private string $text)
                            {
                            }
                            public function value(): string
                            {
                                return $this->text;
                            }
                        };
                    }
                };
            }
        };
    }

    private static function event(string $action, string $when): object
    {
        return self::value('…', false, [
            'dcterms:provenance' => WorkflowEvent::MARKER,
            'dcterms:modified' => $when,
            'dcterms:replaces' => WorkflowEvent::encode(WorkflowEvent::build($action, null, null)),
        ]);
    }

    /** @param array<string, list<object>> $values */
    private function item(string $status, string $stamp, array $values = [], bool $public = true, bool $rea = true): ItemRepresentation
    {
        $values['curation:status'] = '' === $status
            ? []
            : [self::value($status, false, '' === $stamp ? [] : ['dcterms:modified' => $stamp])];
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('displayTitle')->willReturn('Fracciones');
        $item->method('isPublic')->willReturn($public);
        $item->method('resourceClass')->willReturn($rea ? new ResourceClassRepresentation() : null);
        $item->method('value')->willReturnCallback(static fn (string $term, array $options = []) =>
            empty($options['all']) ? ($values[$term][0] ?? null) : ($values[$term] ?? []));
        return $item;
    }

    public function testItGivesTheFirstPublicationAndOnlyPublicValues(): void
    {
        $record = PublicationRecord::of($this->item('Publicado', '2026-12-20T10:00:00+00:00', [
            'dcterms:provenance' => [
                self::event('publish', '2026-10-02T10:00:00+00:00'),
                self::event('unpublish', '2026-11-02T10:00:00+00:00'),
                self::event('publish', '2026-12-20T10:00:00+00:00'),
            ],
            'dcterms:creator' => [self::value('Ana'), self::value('Interno', false), self::value('Luis')],
            'dcterms:license' => [self::value('', true, [], 'https://creativecommons.org/licenses/by/4.0/')],
        ]));
        $this->assertSame('Fracciones', $record['title']);
        $this->assertSame(['Ana', 'Luis'], $record['creators']);
        $this->assertSame('https://creativecommons.org/licenses/by/4.0/', $record['licence']);
        $this->assertSame('2026-10-02', $record['when']->format('Y-m-d'));
    }

    public function testWithoutEventsTheDateIsThatOfTheStatus(): void
    {
        $record = PublicationRecord::of($this->item('Publicado', '2026-09-01T10:00:00+00:00'));
        $this->assertSame('2026-09-01', $record['when']->format('Y-m-d'));
    }

    public function testThereIsNoRecordWithoutAPublicationOrItsDate(): void
    {
        $stamp = '2026-09-01T10:00:00+00:00';
        $this->assertNull(PublicationRecord::of($this->item('', $stamp)));
        $this->assertNull(PublicationRecord::of($this->item('Propuesto', $stamp)));
        $this->assertNull(PublicationRecord::of($this->item('Publicado', $stamp, [], false)));
        $this->assertNull(PublicationRecord::of($this->item('Publicado', '')));
        // Nothing guards the status of an item that is not a REA: anyone may have written it.
        $this->assertNull(PublicationRecord::of($this->item('Publicado', $stamp, [], true, false)));
        $this->assertNull(PublicationRecord::of($this->item('Publicado', 'nope')));
    }
}
