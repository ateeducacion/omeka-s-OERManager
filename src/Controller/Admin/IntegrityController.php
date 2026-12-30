<?php

declare(strict_types=1);

namespace OERManager\Controller\Admin;

use Laminas\Log\LoggerInterface;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Validator\Csrf;
use Laminas\View\Model\ViewModel;
use OERManager\Job\IntegrityReportJob;
use OERManager\Service\Governance\BatchJobLookup;
use OERManager\Service\Import\JobState;
use OERManager\Service\Import\PackedJson;
use OERManager\Service\Stats\CsvExport;
use OERManager\Service\Stats\IssueBreakdown;
use Omeka\Job\Dispatcher;

/**
 * «Integridad» (TASK-118, ADR-0054): the whole report of `oer:integrity-check`, REA by REA, for whoever has no
 * console. A job makes it (IntegrityReportJob); this page shows the last one and downloads it. Global
 * administrator only (ReaAcl::ADMIN_ONLY). Curators have the totals in Estadísticas › Calidad.
 */
class IntegrityController extends AbstractActionController
{
    public const ROUTE = 'admin/oer-manager-integrity';
    private const PER_PAGE = 100;
    private const COLUMNS = ['id', 'title', 'status', 'severity', 'code', 'field', 'message'];

    public function __construct(
        private readonly BatchJobLookup $jobs,
        private readonly Dispatcher $jobDispatcher,
        private readonly CsvExport $csv,
        private readonly LoggerInterface $logger
    ) {
    }

    private function csrfValidator(): Csrf
    {
        return new Csrf(['name' => 'oer_integrity_report', 'salt' => 'oermanager', 'timeout' => 3600]);
    }

    public function indexAction()
    {
        $last = $this->jobs->latest(IntegrityReportJob::class, 1)[0] ?? null;
        $state = null === $last ? null : JobState::of($last);
        if (JobState::RUNNING === $state) {
            $this->getResponse()->getHeaders()->addHeaderLine('Refresh', '10');
        }
        $report = $this->lastReport();
        $rows = $report['rows'] ?? [];
        $byRea = [];
        foreach ($rows as $row) {
            $byRea[$row['id']][] = $row;
        }
        $pages = max(1, (int) ceil(count($rows) / self::PER_PAGE));
        $page = $this->params()->fromQuery('page');
        $page = is_string($page) && ctype_digit($page) ? min($pages, max(1, (int) $page)) : 1;
        $view = new ViewModel([
            'last' => $last,
            'state' => $state,
            'report' => null === $report ? null : ['rows' => []] + $report,
            'reasons' => (new IssueBreakdown())->build($byRea),
            'rows' => array_slice($rows, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'page' => $page,
            'pages' => $pages,
            'csrf' => $this->csrfValidator()->getHash(),
        ]);
        $view->setTemplate('oer-manager/admin/integrity/index');
        return $view;
    }

    public function launchAction()
    {
        if (!$this->getRequest()->isPost()) {
            return $this->redirect()->toRoute(self::ROUTE);
        }
        $last = $this->jobs->latest(IntegrityReportJob::class, 1)[0] ?? null;
        if (!$this->csrfValidator()->isValid((string) $this->params()->fromPost('csrf'))) {
            $this->messenger()->addError('El formulario ha caducado; vuelve a intentarlo.'); // @translate
        } elseif (null !== $last && JobState::RUNNING === JobState::of($last)) {
            $this->messenger()->addError('Ya se está preparando un informe.'); // @translate
        } else {
            try {
                $this->jobDispatcher->dispatch(IntegrityReportJob::class, []);
            } catch (\Exception $e) {
                $this->logger->err('OERManager integrity report dispatch: ' . $e->getMessage());
                $this->messenger()->addError('No se pudo lanzar el trabajo.'); // @translate
            }
        }
        return $this->redirect()->toRoute(self::ROUTE);
    }

    public function downloadAction()
    {
        $report = $this->lastReport();
        if (null === $report) {
            return $this->redirect()->toRoute(self::ROUTE);
        }
        $response = $this->getResponse();
        $response->setContent($this->csv->toCsv(self::COLUMNS, array_map(
            static fn (array $row): array => array_map(static fn (string $c) => $row[$c], self::COLUMNS),
            $report['rows']
        )));
        $headers = $response->getHeaders();
        $headers->addHeaderLine('Content-Type', 'text/csv; charset=utf-8');
        $name = 'integridad-' . substr((string) $report['date'], 0, 10) . '.csv';
        $headers->addHeaderLine('Content-Disposition', 'attachment; filename="' . $name . '"');
        return $response;
    }

    /** @return array{id:int, date:?string, counts:array<string,int>, rows:list<array<string,mixed>>}|null */
    private function lastReport(): ?array
    {
        foreach ($this->jobs->latest(IntegrityReportJob::class, 10) as $job) {
            $rows = PackedJson::unpack($job['args']['result'] ?? null);
            if (null !== $rows) {
                return ['id' => $job['id'], 'date' => $job['ended'] ?? $job['started'],
                    'counts' => $job['args']['counts'], 'rows' => $rows];
            }
        }
        return null;
    }
}
