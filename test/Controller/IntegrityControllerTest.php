<?php

declare(strict_types=1);

namespace OERManager\Test\Controller;

use OERManager\Controller\Admin\IntegrityController;
use OERManager\Job\IntegrityReportJob;
use OERManager\Service\Governance\BatchJobLookup;
use OERManager\Service\Import\PackedJson;
use OERManager\Service\Stats\CsvExport;
use OERManager\Test\Support\AdminActionPlugins;
use OERManager\Test\Support\TemplateRenderer;
use Omeka\Job\Dispatcher;
use PHPUnit\Framework\TestCase;

/** TASK-118: the whole integrity report in the administration. */
final class IntegrityControllerTest extends TestCase
{
    use AdminActionPlugins;

    private IntegrityController $controller;
    /** @var list<string> */
    private array $dispatched = [];
    /** @var list<array<string,mixed>> newest first */
    private array $jobs = [];

    protected function setUp(): void
    {
        $lookup = $this->createMock(BatchJobLookup::class);
        $lookup->method('latest')->willReturnCallback(fn (): array => $this->jobs);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (string $class): object {
            $this->dispatched[] = $class;
            return new \Omeka\Entity\Job();
        });
        $this->controller = new IntegrityController(
            $lookup,
            $dispatcher,
            new CsvExport(),
            $this->createMock(\Laminas\Log\LoggerInterface::class)
        );
        $this->setUpPlugins($this->controller);
        $this->post = ['csrf' => 'valid'];
    }

    private function addReport(int $id, int $rows, string $status = 'completed'): void
    {
        $issues = [];
        for ($n = 1; $n <= $rows; $n++) {
            $issues[] = ['id' => $n, 'title' => "<b>REA</b> $n", 'status' => 'warning', 'severity' => 'warning',
                'code' => 'missing_license', 'field' => 'dcterms:license', 'message' => 'Falta la licencia'];
        }
        array_unshift($this->jobs, ['id' => $id, 'status' => $status, 'started' => date(DATE_ATOM),
            'ended' => date(DATE_ATOM), 'args' => 'completed' !== $status ? [] : [
                'counts' => ['checked' => 500, 'error' => 0, 'warning' => $rows],
                'result' => PackedJson::pack($issues),
            ]]);
    }

    private function html(): string
    {
        $view = $this->controller->indexAction();
        return (new TemplateRenderer())->render($view->getTemplate(), $view->getVariables());
    }

    public function testWithoutAReportItOffersToMakeOne(): void
    {
        $html = $this->html();
        $this->assertStringContainsString('name="csrf"', $html);
        $this->assertStringNotContainsString('<table', $html);
    }

    public function testShowsTheLastReportByPages(): void
    {
        $this->addReport(4, 130);
        $first = $this->html();
        $this->assertStringContainsString('500', $first);
        $this->assertStringContainsString('Sin licencia', $first);
        $this->assertStringContainsString('&lt;b&gt;REA&lt;/b&gt; 100<', $first);
        $this->assertStringNotContainsString('REA&lt;/b&gt; 101<', $first);
        $this->query = ['page' => '2'];
        $second = $this->html();
        $this->assertStringContainsString('REA&lt;/b&gt; 130<', $second);
        $this->assertStringNotContainsString('REA&lt;/b&gt; 100<', $second);
        $this->query = ['page' => '99'];
        $this->assertStringContainsString('REA&lt;/b&gt; 130<', $this->html(), 'past the end, the last page');
    }

    public function testWhileANewReportIsMadeTheEarlierOneStays(): void
    {
        $this->addReport(4, 1);
        $this->addReport(5, 0, 'in_progress');
        $html = $this->html();
        $this->assertStringContainsString('REA&lt;/b&gt; 1<', $html);
        $this->assertSame('10', $this->response->headers['Refresh']);
        $this->controller->launchAction();
        $this->assertSame([], $this->dispatched, 'one report at a time');
    }

    public function testLaunchesTheReport(): void
    {
        $this->controller->launchAction();
        $this->assertSame([IntegrityReportJob::class], $this->dispatched);
        $this->post = ['csrf' => 'old'];
        $this->controller->launchAction();
        $this->isPost = false;
        $this->controller->launchAction();
        $this->assertCount(1, $this->dispatched);
    }

    /** The columns of `oer:integrity-check --csv`. */
    public function testDownloadsEveryRow(): void
    {
        $this->addReport(4, 130);
        $lines = explode("\n", trim($this->controller->downloadAction()->getContent()));
        $this->assertSame('id,title,status,severity,code,field,message', $lines[0]);
        $this->assertCount(131, $lines);
        $this->assertStringStartsWith('attachment; filename="integridad-', $this->response->headers['Content-Disposition']);
    }

    public function testWithoutAReportThereIsNothingToDownload(): void
    {
        $this->controller->downloadAction();
        $this->assertSame('admin/oer-manager-integrity', $this->redirected[0]);
    }
}
