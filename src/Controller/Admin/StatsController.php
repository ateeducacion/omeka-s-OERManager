<?php

declare(strict_types=1);

namespace OERManager\Controller\Admin;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use OERManager\Service\Stats\StatsReport;
use OERManager\Service\Stats\YearFilter;

/**
 * Estadísticas del catálogo como cuadro de mando (RF-007, RF-019, ADR-0004,
 * TASK-006, TASK-047). Página de solo lectura, independiente de los filtros
 * de la vista maestra (TASK-006 spec §2.3). Every block and every CSV comes
 * from Service\Stats\StatsReport, so screen and export cannot diverge.
 */
class StatsController extends AbstractActionController
{
    public function __construct(private readonly StatsReport $report)
    {
    }

    /** One tab of the statistics (TASK-116); every parameter is part of its address. */
    public function indexAction()
    {
        $text = fn (string $name): string => is_string($value = $this->params()->fromQuery($name)) ? $value : '';
        $stage = $text('stage');
        $page = $this->report->dashboard(
            $text('tab'),
            YearFilter::parse($text('year')),
            ctype_digit($stage) && strlen($stage) < 10 ? (int) $stage : null,
            $text('a'),
            $text('b')
        );
        $view = new ViewModel($page);
        $view->setTemplate('oer-manager/admin/stats/index');
        return $view;
    }

    public function exportAction()
    {
        $query = [];
        foreach (StatsReport::EXPORT_PARAMS as $name) {
            $query[$name] = $this->params()->fromQuery($name);
        }
        $export = $this->report->export($query);
        if (null === $export) {
            return $this->unknownDimensionResponse();
        }
        $response = $this->getResponse();
        $response->setContent($export['csv']);
        $responseHeaders = $response->getHeaders();
        $responseHeaders->addHeaderLine('Content-Type', 'text/csv; charset=utf-8');
        $responseHeaders->addHeaderLine('Content-Disposition', 'attachment; filename="' . $export['filename'] . '"');
        return $response;
    }

    private function unknownDimensionResponse(): \Laminas\View\Model\JsonModel
    {
        $this->getResponse()->setStatusCode(404);
        return new \Laminas\View\Model\JsonModel(['error' => 'unknown_dimension']);
    }
}
