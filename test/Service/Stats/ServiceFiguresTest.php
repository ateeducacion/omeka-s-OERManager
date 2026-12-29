<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Stats;

use OERManager\Service\Stats\ServiceFigures;
use OERManager\Service\Stats\WorkflowEventReader;
use OERManager\Service\Workflow\WorkflowEvent;
use PHPUnit\Framework\TestCase;

/** TASK-111: waits, decisions and reasons, from the workflow events. */
final class ServiceFiguresTest extends TestCase
{
    /** @return array{when:\DateTimeImmutable, action:string, to:string, detail:string} */
    private static function event(string $day, string $action, string $detail = ''): array
    {
        $to = ['propose' => 'Propuesto', 'reopen' => 'Propuesto', 'unpublish' => 'Propuesto', 'reject' => 'Rechazado',
            'discard' => 'Descartado', 'publish' => 'Publicado', 'withdraw' => ''][$action];
        return ['when' => new \DateTimeImmutable($day), 'action' => $action, 'to' => $to, 'detail' => $detail];
    }

    /** @return array<string,mixed> */
    private static function figures(array $events, ?int $year = null, array $waiting = []): array
    {
        return (new ServiceFigures())->build($events, $year, $waiting);
    }

    /** TASK-115: the same proposals as the menu, also those older than the events, and those without a date. */
    public function testWhatWaitsComesFromTheProposalsAndNotFromTheEvents(): void
    {
        $events = [3 => [self::event('2026-12-16', 'propose')]];
        $figures = self::figures($events, null, [7, null, 28, 2]);
        $this->assertSame(['count' => 4, 'oldest' => 28, 'undated' => 1, 'bands' => [1, 1, 0, 1]], $figures['waiting']);
        $this->assertSame(['count' => 1, 'oldest' => null, 'undated' => 1, 'bands' => [0, 0, 0, 0]], self::figures([], null, [null])['waiting']);

        $rows = (new ServiceFigures())->toRows($figures);
        $this->assertSame(['en espera ahora', '', 4], $rows[0]);
        $this->assertSame(['en espera sin fecha conocida', '', 1], $rows[1]);
        $this->assertSame(['días de la espera más larga', '', 28], $rows[2]);
    }

    public function testWaitsDecisionsAndFirstTime(): void
    {
        $figures = self::figures([
            1 => [self::event('2026-10-01', 'propose'), self::event('2026-10-03', 'reject', 'Licencia — falta'),
                self::event('2026-10-10', 'propose'), self::event('2026-10-14', 'publish')],
            2 => [self::event('2026-11-01', 'propose'), self::event('2026-11-02', 'publish')],
            3 => [self::event('2026-12-16', 'propose')],
            4 => [self::event('2026-12-20', 'propose'), self::event('2026-12-21', 'withdraw')],
        ]);

        $this->assertSame(['publish' => 2, 'reject' => 1, 'discard' => 0, 'total' => 3], $figures['decisions']);
        $this->assertSame(['median' => 2, 'p90' => 4, 'measured' => 3], $figures['days']);
        $this->assertSame(['published' => 2, 'straight' => 1], $figures['firstTime']);
        $this->assertSame([['action' => 'reject', 'reason' => 'Licencia', 'count' => 1]], $figures['reasons']);
    }

    public function testTheYearIsThatOfTheDecisionButTheHistoryBeforeItCounts(): void
    {
        $events = [1 => [self::event('2025-12-20', 'propose'), self::event('2025-12-30', 'reject', 'Licencia'),
            self::event('2025-12-31', 'propose'), self::event('2026-01-05', 'publish')]];
        $figures = self::figures($events, 2026);
        $this->assertSame(1, $figures['decisions']['total']);
        $this->assertSame(5, $figures['days']['median']);
        $this->assertSame(['published' => 1, 'straight' => 0], $figures['firstTime']);
        $this->assertSame([], $figures['reasons']);
    }

    public function testPublishingAgainIsNotAFirstTimeAndADecisionWithoutAProposalHasNoWait(): void
    {
        $figures = self::figures([1 => [self::event('2026-01-01', 'publish'), self::event('2026-02-01', 'unpublish'),
            self::event('2026-02-03', 'publish')]]);
        $this->assertSame(['published' => 1, 'straight' => 1], $figures['firstTime']);
        $this->assertSame(['median' => 2, 'p90' => 2, 'measured' => 1], $figures['days']);
    }

    public function testReasonsAreOrderedAndTheRestAddedUp(): void
    {
        $events = [];
        for ($i = 0; $i < 12; $i++) {
            $events[] = [self::event('2026-01-01', 'discard', sprintf('Motivo %02d', $i))];
        }
        $events[] = [self::event('2026-01-01', 'discard', 'Motivo 11')];
        $events[] = [self::event('2026-01-01', 'discard')];
        $reasons = self::figures($events)['reasons'];
        $this->assertSame(['Motivo 11', 2], [$reasons[0]['reason'], $reasons[0]['count']]);
        $this->assertSame(['action' => 'discard', 'reason' => '', 'count' => 3], $reasons[10]);
    }

    public function testWithoutEventsThereAreNoFigures(): void
    {
        $figures = self::figures([]);
        $this->assertSame(['count' => 0, 'oldest' => null, 'undated' => 0, 'bands' => [0, 0, 0, 0]], $figures['waiting']);
        $this->assertNull($figures['days']['median']);
        $this->assertCount(10, (new ServiceFigures())->toRows($figures));
    }

    public function testTheRowsOfTheCsvNameTheReason(): void
    {
        $rows = (new ServiceFigures())->toRows(self::figures([
            [self::event('2026-01-01', 'reject', 'Licencia')],
            [self::event('2026-01-01', 'discard')],
        ]));
        $this->assertSame(['motivo de rechazo', 'Licencia', 1], $rows[10]);
        $this->assertSame(['motivo de descarte', 'otros o sin motivo', 1], $rows[11]);
    }

    public function testTheReaderGroupsByReaAndSkipsWhatItCannotRead(): void
    {
        $payload = WorkflowEvent::encode(WorkflowEvent::build('publish', 'Propuesto', 'Publicado'));
        $asked = null;
        $reader = new WorkflowEventReader(function (string $sql, array $params) use (&$asked, $payload): array {
            $asked = $params;
            return [
                ['id' => '7', 'moment' => '2026-01-01T10:00:00.000000+00:00', 'payload' => $payload],
                ['id' => '7', 'moment' => 'nope', 'payload' => $payload],
                ['id' => '7', 'moment' => '', 'payload' => $payload],
                ['id' => '8', 'moment' => '2026-01-01', 'payload' => '{}'],
            ];
        });
        $events = $reader->all();
        $this->assertSame([WorkflowEvent::MARKER], $asked);
        $this->assertSame([7], array_keys($events));
        $this->assertSame(['publish'], array_column($events[7], 'action'));
    }
}
