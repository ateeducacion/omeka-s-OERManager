<?php

declare(strict_types=1);

namespace OERManager\Controller\Admin;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Validator\Csrf;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use OERManager\Service\Stats\StatsLayout;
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
    private const LAYOUT_CSRF_NAME = 'oer_stats_layout';
    private const LAYOUT_CSRF_SALT = 'oermanager';

    public function __construct(private readonly StatsReport $report)
    {
    }

    public function indexAction()
    {
        $view = new ViewModel();
        $view->setTemplate('oer-manager/admin/stats/index');
        foreach ($this->report->dashboard(YearFilter::parse($this->params()->fromQuery('year'))) as $name => $value) {
            $view->setVariable($name, $value);
        }
        // Disposición de «Conteo por dimensión» de quien mira (revisión de TASK-047).
        $view->setVariable('layout', StatsLayout::sanitize($this->userSettings()->get(StatsLayout::SETTING)));
        $view->setVariable('layoutCsrf', $this->layoutCsrf()->getHash());
        $view->setVariable('layoutUrl', $this->url()->fromRoute('admin/oer-manager-stats', ['action' => 'layout']));
        return $view;
    }

    /**
     * Guarda la disposición de «Conteo por dimensión» del curador como ajuste
     * de usuario (revisión de TASK-047, 2026-10-11). Solo POST con CSRF; lo
     * guardado es siempre la forma saneada, nunca el JSON recibido.
     */
    public function layoutAction()
    {
        if (!$this->getRequest()->isPost()) {
            $this->getResponse()->setStatusCode(405);
            return new JsonModel(['saved' => false, 'error' => 'method']);
        }
        if (!$this->layoutCsrf()->isValid((string) $this->params()->fromPost('csrf'))) {
            $this->getResponse()->setStatusCode(403);
            return new JsonModel(['saved' => false, 'error' => 'csrf']);
        }
        $layout = StatsLayout::sanitize((string) $this->params()->fromPost('layout', ''));
        $this->userSettings()->set(StatsLayout::SETTING, $layout);
        return new JsonModel(['saved' => true, 'layout' => $layout]);
    }

    private function layoutCsrf(): Csrf
    {
        return new Csrf(['name' => self::LAYOUT_CSRF_NAME, 'salt' => self::LAYOUT_CSRF_SALT, 'timeout' => 3600]);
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
