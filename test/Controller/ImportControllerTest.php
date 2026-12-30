<?php

declare(strict_types=1);

namespace OERManager\Test\Controller;

use OERManager\Controller\Admin\ImportController;
use OERManager\Job\ImportLotJob;
use OERManager\Service\Governance\BatchJobLookup;
use OERManager\Service\Import\PackedJson;
use OERManager\Service\ReaSite;
use OERManager\Test\Support\AdminActionPlugins;
use OERManager\Test\Support\TemplateRenderer;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use Omeka\Job\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TASK-118: «Importar lote» in the administration. */
final class ImportControllerTest extends TestCase
{
    use AdminActionPlugins;

    private const LOT = [
        'format' => 'oermanager-lot/1',
        'lot' => ['key' => 'rd-01', 'title' => 'Lote 1'],
        'resources' => [['key' => 'formidable:1', 'dcterms:title' => 'El <b>volcán</b>']],
    ];

    private ImportController $controller;
    /** @var list<array{string, array}> */
    private array $dispatched = [];
    /** @var array<int, array<string,mixed>> the jobs of Omeka, by id */
    private array $jobs = [];
    private ?int $siteId = 3;
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'oer-lot-test-');
        file_put_contents($this->file, json_encode(self::LOT));

        $lookup = $this->createMock(BatchJobLookup::class);
        $lookup->method('latest')->willReturnCallback(fn (string $class): array => array_values(array_filter(
            array_reverse($this->jobs),
            static fn (array $job): bool => $class === $job['class']
        )));
        $lookup->method('find')->willReturnCallback(fn (int $id): ?array => $this->jobs[$id] ?? null);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (string $class, array $args): object {
            $this->dispatched[] = [$class, $args];
            $job = $this->createMock(\Omeka\Entity\Job::class);
            $job->method('getId')->willReturn(77);
            return $job;
        });
        $users = [self::user(5, 'Admin', 'global_admin'), self::user(42, 'Curadora', 'rea_curador'),
            self::user(43, 'Ya no está', 'rea_curador', false)];
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(static fn (string $resource, array $query): Response
            => new Response(array_values(array_filter(
                $users,
                static fn (object $user): bool => $user->role() === $query['role']
            ))));
        $site = $this->createMock(ReaSite::class);
        $site->method('siteId')->willReturnCallback(fn (): ?int => $this->siteId);
        $site->method('exists')->willReturn(true);

        $this->controller = new ImportController(
            $lookup,
            $dispatcher,
            $api,
            $site,
            $this->createMock(\Laminas\Log\LoggerInterface::class)
        );
        $this->setUpPlugins($this->controller);
        $this->post = ['csrf' => 'valid', 'curator' => '42', 'hosts' => "www3.gobiernodecanarias.org,\n .example.org",
            'max_mb' => '1024'];
        $this->files = ['lot' => ['tmp_name' => $this->file, 'error' => UPLOAD_ERR_OK, 'size' => 200]];
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private static function user(int $id, string $name, string $role, bool $active = true): object
    {
        return new class ($id, $name, $role, $active) {
            public function __construct(
                private int $id,
                private string $name,
                private string $role,
                private bool $active
            ) {
            }
            public function id(): int
            {
                return $this->id;
            }
            public function name(): string
            {
                return $this->name;
            }
            public function email(): string
            {
                return "u{$this->id}@example.org";
            }
            public function role(): string
            {
                return $this->role;
            }
            public function isActive(): bool
            {
                return $this->active;
            }
        };
    }

    /** @param array<string,mixed> $args */
    private function addJob(int $id, string $status, array $args = [], ?array $result = null, string $class = ImportLotJob::class): void
    {
        $this->jobs[$id] = ['id' => $id, 'class' => $class, 'status' => $status, 'ownerId' => 5,
            'started' => date(DATE_ATOM), 'ended' => null, 'args' => $args + [
                'lot_key' => 'rd-01', 'lot' => PackedJson::pack(self::LOT), 'dry_run' => true, 'site' => 3,
                'curator' => 42, 'hosts' => ['www3.gobiernodecanarias.org'], 'max_mb' => 50,
            ] + (null === $result ? [] : ['result' => PackedJson::pack($result),
                'counts' => array_count_values(array_column($result['resources'], 'outcome'))])];
    }

    private static function report(bool $dryRun, array ...$rows): array
    {
        return ['format' => 'oermanager-lot-result/1', 'lot' => 'rd-01', 'item_set' => $dryRun ? null : 90,
            'dry_run' => $dryRun, 'unknown_keys' => [], 'resources' => $rows];
    }

    private static function html(object $view): string
    {
        return (new TemplateRenderer())->render($view->getTemplate(), $view->getVariables());
    }

    public function testTheFormOffersOnlyActiveCurators(): void
    {
        $html = self::html($this->controller->indexAction());
        $this->assertStringContainsString('Curadora (u42@example.org)', $html);
        $this->assertStringContainsString('Admin (u5@example.org)', $html);
        $this->assertStringNotContainsString('Ya no está', $html);
        $this->assertStringContainsString('enctype="multipart/form-data"', $html);
    }

    public function testTheFormRemembersTheLastCuratorAndHosts(): void
    {
        $this->addJob(8, 'completed', ['hosts' => ['a.example.org', '.b.example.org']]);
        $html = self::html($this->controller->indexAction());
        $this->assertStringContainsString("a.example.org\n.b.example.org", $html);
        $this->assertMatchesRegularExpression('/value="42"\s+selected/', $html);
    }

    public function testUploadingALotLaunchesASimulation(): void
    {
        $this->controller->simulateAction();

        [$class, $args] = $this->dispatched[0];
        $this->assertSame(ImportLotJob::class, $class);
        $this->assertTrue($args['dry_run']);
        $this->assertSame(self::LOT, PackedJson::unpack($args['lot']));
        unset($args['lot'], $args['dry_run']);
        $this->assertSame(['lot_key' => 'rd-01', 'site' => 3, 'curator' => 42,
            'hosts' => ['www3.gobiernodecanarias.org', '.example.org'], 'max_mb' => 1024], $args);
        $this->assertSame(['admin/oer-manager-import', ['action' => 'result'], ['query' => ['id' => 77]]],
            $this->redirected);
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function badForms(): iterable
    {
        yield 'expired' => [['csrf' => 'old'], 'caducado'];
        yield 'nobody' => [['curator' => ''], 'curador'];
        yield 'inactive' => [['curator' => '43'], 'curador'];
        yield 'no hosts' => [['hosts' => " ,\n"], 'servidor'];
        yield 'a URL' => [['hosts' => 'https://example.org/a'], 'https://example.org/a'];
        yield 'an IP address' => [['hosts' => '10.0.0.1'], '10.0.0.1'];
        yield 'an IP address in hexadecimal' => [['hosts' => '0x7f.0.0.0x1'], '0x7f.0.0.0x1'];
        yield 'a whole top-level domain' => [['hosts' => '.org'], '.org'];
        yield 'size' => [['max_mb' => '0'], 'tamaño'];
    }

    #[DataProvider('badForms')]
    public function testABadFormLaunchesNothingAndKeepsWhatWasWritten(array $post, string $message): void
    {
        $this->post = $post + $this->post;
        $view = $this->controller->simulateAction();
        $this->assertSame([], $this->dispatched);
        $this->assertStringContainsString($message, implode(' ', $this->errors));
        $this->assertSame($this->post['hosts'], $view->getVariables()['form']['hosts']);
    }

    public function testAFileThatIsNotALotLaunchesNothing(): void
    {
        foreach (['{"format": "otro"}' => 'formato', 'no json' => 'JSON'] as $content => $message) {
            file_put_contents($this->file, $content);
            $this->errors = [];
            $this->controller->simulateAction();
            $this->assertStringContainsString($message, implode(' ', $this->errors));
        }
        $this->errors = [];
        $this->files = ['lot' => ['tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]];
        $this->controller->simulateAction();
        $this->files = ['lot' => ['tmp_name' => $this->file, 'error' => UPLOAD_ERR_OK, 'size' => 6 * 1024 * 1024]];
        $this->controller->simulateAction();
        $this->assertCount(2, $this->errors);
        $this->assertSame([], $this->dispatched);
    }

    public function testWithoutAReaSiteThereIsNoImport(): void
    {
        $this->siteId = null;
        $html = self::html($this->controller->indexAction());
        $this->assertStringNotContainsString('type="file"', $html);
        $this->assertStringContainsString('sitio REA', $html);
        $this->controller->simulateAction();
        $this->assertSame([], $this->dispatched);
    }

    public function testImportsWhatWasSimulated(): void
    {
        $this->addJob(8, 'completed', [], self::report(true, ['key' => 'formidable:1', 'outcome' => 'would_create']));
        $this->post = ['csrf' => 'valid', 'simulation' => '8'];
        $this->controller->importAction();

        $args = $this->dispatched[0][1];
        $this->assertFalse($args['dry_run']);
        $this->assertSame([42, ['www3.gobiernodecanarias.org'], 50, 3, 8], [$args['curator'], $args['hosts'],
            $args['max_mb'], $args['site'], $args['simulation']]);
        $this->assertSame(self::LOT, PackedJson::unpack($args['lot']));
        $this->assertArrayNotHasKey('result', $args, 'the report of the simulation is not that of the import');
        $this->assertArrayNotHasKey('counts', $args);
    }

    public function testOnlyAFinishedSimulationCanBeImported(): void
    {
        $done = self::report(true, ['key' => 'formidable:1', 'outcome' => 'would_create']);
        $this->addJob(1, 'in_progress');
        $this->addJob(2, 'completed', ['dry_run' => false], self::report(false));
        $this->addJob(3, 'completed', [], $done, 'OERManager\Job\ResyncDerivedValues');
        $this->addJob(4, 'stopped', [], $done + ['stopped' => true]);
        $this->jobs[1]['status'] = 'completed';
        foreach ([1, 2, 3, 4, 99] as $id) {
            $this->post = ['csrf' => 'valid', 'simulation' => (string) $id];
            $this->controller->importAction();
        }
        $this->addJob(8, 'completed', [], $done);
        $this->post = ['csrf' => 'old', 'simulation' => '8'];
        $this->controller->importAction();
        $this->assertSame([], $this->dispatched);
        $this->assertCount(6, $this->errors);
        $this->assertStringContainsString('caducado', $this->errors[5], 'the simulation is good; the form is not');
    }

    public function testASecondImportWaitsForTheFirst(): void
    {
        $this->addJob(8, 'completed', [], self::report(true, ['key' => 'formidable:1', 'outcome' => 'would_create']));
        $this->addJob(9, 'in_progress', ['dry_run' => false]);
        $this->post = ['csrf' => 'valid', 'simulation' => '8'];
        $this->controller->importAction();
        $this->assertSame([], $this->dispatched);
        $this->assertStringContainsString('en curso', $this->errors[0]);
    }

    public function testTheResultOfASimulationSaysWhatIsLeftOutAndOffersTheImport(): void
    {
        $this->addJob(8, 'completed', [], self::report(true, [
            'key' => 'formidable:1', 'outcome' => 'would_create',
            'dropped' => [['field' => 'schema:about', 'value' => '<i>asig</i>', 'reason' => 'no current cur: term']],
            'media' => [['url' => 'https://h.example/a.pdf', 'role' => 'resource', 'outcome' => 'refused',
                'reason' => 'HTTP 404']],
        ], ['key' => 'formidable:2', 'outcome' => 'failed', 'reason' => 'dcterms:title is required.']));
        $this->query = ['id' => '8'];
        $html = self::html($this->controller->resultAction());

        $this->assertStringContainsString('El &lt;b&gt;volcán&lt;/b&gt;', $html, 'the title, from the lot, escaped');
        $this->assertStringContainsString('&lt;i&gt;asig&lt;/i&gt;', $html);
        $this->assertStringNotContainsString('<i>asig', $html);
        $this->assertStringContainsString('no hay un término vigente del currículo', $html);
        $this->assertStringContainsString('el servidor responde con el código 404', $html);
        $this->assertStringContainsString('Falta dcterms:title.', $html);
        $this->assertStringContainsString('name="simulation" value="8"', $html);
    }

    public function testASimulationWithNothingToCreateOffersNoImport(): void
    {
        $this->addJob(8, 'completed', [], self::report(true, ['key' => 'formidable:1', 'outcome' => 'skipped', 'item' => 4]));
        $this->query = ['id' => '8'];
        $this->assertStringNotContainsString('name="simulation"', self::html($this->controller->resultAction()));
    }

    public function testTheResultOfAnImportLinksTheResourcesAndSaysWhatStopsThePublication(): void
    {
        $this->addJob(9, 'completed', ['dry_run' => false], self::report(false, ['key' => 'formidable:1',
            'outcome' => 'created', 'item' => 12, 'media' => [], 'blocks_publishing' => ['missing_license'],
            'warnings' => ['only_gallery_media'], 'dropped' => []]));
        $this->query = ['id' => '9'];
        $html = self::html($this->controller->resultAction());
        $this->assertStringContainsString('/admin/id/item/show/12', $html);
        $this->assertStringContainsString('Sin licencia', $html);
        $this->assertStringContainsString('Solo tiene imágenes de galería', $html);
        $this->assertStringNotContainsString('name="simulation"', $html);
    }

    public function testAJobStillWorkingRefreshesItsPage(): void
    {
        $this->addJob(9, 'in_progress', ['dry_run' => false]);
        $this->query = ['id' => '9'];
        $html = self::html($this->controller->resultAction());
        $this->assertStringContainsString('en curso', $html);
        $this->assertSame('10', $this->response->headers['Refresh']);
    }

    public function testOnlyJobsOfThisScreenAreShown(): void
    {
        $this->addJob(3, 'completed', [], self::report(true), 'OERManager\Job\ResyncDerivedValues');
        foreach (['3', '99', 'x', ''] as $id) {
            $this->query = ['id' => $id];
            $this->redirected = null;
            $this->controller->resultAction();
            $this->assertSame('admin/oer-manager-import', $this->redirected[0]);
        }
    }

    /** The file is the one oer:import-lot writes. */
    public function testDownloadsTheReport(): void
    {
        $report = self::report(false, ['key' => 'formidable:1', 'outcome' => 'created', 'item' => 12]);
        $this->addJob(9, 'completed', ['dry_run' => false], $report);
        $this->query = ['id' => '9'];
        $response = $this->controller->downloadAction();
        $this->assertSame($report, json_decode($response->getContent(), true));
        $this->assertSame('attachment; filename="resultado-rd-01.json"', $this->response->headers['Content-Disposition']);
    }
}
