<?php

declare(strict_types=1);

namespace OERManager\Job;

use OERManager\Service\Import\PackedJson;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use Omeka\Api\Exception\NotFoundException;
use Omeka\Job\AbstractJob;

/**
 * TASK-118 (ADR-0054): the integrity report of every REA, launched from the administration by a global
 * administrator. It only reads. It adds to its arguments `counts` and `result`, the rows of
 * `oer:integrity-check` (PackedJson); Omeka saves them with the job when it ends.
 */
class IntegrityReportJob extends AbstractJob
{
    public function perform(): void
    {
        $services = $this->getServiceLocator();
        $api = $services->get('Omeka\ApiManager');
        $report = self::report(
            ResyncDerivedValues::reaIds($services) ?? [],
            static function (int $id) use ($api): ?object {
                try {
                    return $api->read('items', $id)->getContent();
                } catch (NotFoundException $e) {
                    return null;
                }
            },
            $services->get(IntegrityChecker::class),
            fn (): bool => (bool) $this->shouldStop()
        );
        if (null === $report) {
            $services->get('Omeka\Logger')->warn('OERManager integrity report: stopped, no report kept.');
            return;
        }
        $this->job->setArgs(array_merge((array) $this->job->getArgs(), [
            'counts' => $report['counts'],
            'result' => PackedJson::pack($report['rows']),
        ]));
    }

    /**
     * The check of the master view and the panel, with the live-link rule on, over the given REA. Shared with
     * `oer:integrity-check`. Null when it was stopped: half a catalogue would read as a whole one.
     *
     * @param list<int> $ids
     * @param callable(int):?object $read null when the item is gone
     * @param (callable():bool)|null $shouldStop
     * @return array{counts:array{checked:int, error:int, warning:int}, rows:list<array{id:int, title:string,
     *   status:string, severity:string, code:string, field:string, message:string}>}|null
     */
    public static function report(
        array $ids,
        callable $read,
        IntegrityChecker $checker,
        ?callable $shouldStop = null
    ): ?array {
        $counts = ['checked' => 0, IntegrityResult::STATUS_ERROR => 0, IntegrityResult::STATUS_WARNING => 0];
        $rows = [];
        foreach ($ids as $id) {
            if (null !== $shouldStop && $shouldStop()) {
                return null;
            }
            $rea = $read($id);
            if (null === $rea) {
                continue;
            }
            $counts['checked']++;
            $result = $checker->check($rea, true);
            if ($result->isOk()) {
                continue;
            }
            $counts[$result->getStatus()]++;
            foreach ($result->getIssues() as $issue) {
                $rows[] = ['id' => $id, 'title' => (string) $rea->displayTitle(), 'status' => $result->getStatus(),
                    'severity' => $issue['severity'], 'code' => $issue['code'], 'field' => $issue['field'],
                    'message' => $issue['message']];
            }
        }
        return ['counts' => $counts, 'rows' => $rows];
    }
}
