<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\GovernanceService;
use OERManager\Service\Import\LotFetcher;
use OERManager\Service\Import\LotFile;
use OERManager\Service\Import\LotImporter;
use OERManager\Service\Import\LotLookup;
use OERManager\Service\Import\LotUrlPolicy;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\IntegrityResult;
use OERManager\Service\RecatalogService;
use OERManager\Service\Workflow\WorkflowService;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Exception\ValidationException;
use Omeka\Api\Manager as ApiManager;
use Omeka\Stdlib\ErrorStore;
use PHPUnit\Framework\TestCase;

/** TASK-072: oer:import-lot creates each record through the module's own services (spec 2026-12-18). */
final class LotImporterTest extends TestCase
{
    use RepresentationFactory;

    private const PROPS = ['dcterms:title' => 1, 'dcterms:identifier' => 10, 'dcterms:provenance' => 51,
        'dcterms:description' => 4, 'dcterms:created' => 7, 'schema:targetPopulation' => 30, 'schema:url' => 60,
        'lrmi:learningResourceType' => 50, 'curation:status' => 90, 'curation:note' => 91];
    private const HOST = 'https://www3.gobiernodecanarias.org/';

    private $api;
    private $writer;
    private $governance;
    private $recatalog;
    private $checker;
    /** @var list<array{string,array}> */
    private array $creates = [];
    /** @var list<array> */
    private array $deletes = [];
    /** @var list<array> */
    private array $commits = [];
    /** @var list<array> */
    private array $governed = [];
    /** @var list<array> */
    private array $aligned = [];
    private array $existing = [];
    private ?int $lotSet = null;
    private array $issues = [];
    private ?\Throwable $scormFails = null;
    private bool $failPropose = false;
    private bool $templateRefused = false;
    private bool $deleteFails = false;
    private bool $checkFails = false;
    /** @var list<string> freshen and check calls, in order */
    private array $reportCalls = [];
    public bool $thumbnailFails = false;
    public int $classLookups = 0;
    private array $sizes = [];
    /** @var list<int> */
    public array $assetsDeleted = [];

    protected function setUp(): void
    {
        $this->api = $this->createMock(ApiManager::class);
        $this->api->method('create')->willReturnCallback(function (string $resource, array $data) {
            $this->creates[] = [$resource, $data];
            if (null !== $this->scormFails && 'LearningObject' === ($data['o:ingester'] ?? null)) {
                throw $this->scormFails;
            }
            return $this->response('items' === $resource ? $this->item(500 + count($this->creates), 'x')
                : $this->item(800 + count($this->creates)));
        });
        $this->api->method('read')->willReturnCallback(fn (string $r, $id) => $this->response($this->item((int) $id, 'x')));
        $this->api->method('delete')->willReturnCallback(function (...$args) {
            if ($this->deleteFails) {
                throw new \RuntimeException('delete refused');
            }
            $this->deletes[] = $args;
            return $this->response(null);
        });
        $this->writer = $this->createMock(CurationWriter::class);
        $this->writer->method('propertyId')->willReturnCallback(fn (string $t) => self::PROPS[$t] ?? null);
        $this->writer->method('stamp')->willReturn('2026-12-18T10:00:00.000000+00:00');
        $this->writer->method('annotation')->willReturn([]);
        $this->writer->method('commit')->willReturnCallback(function (int $id, array $clear, array $data) {
            if ($this->failPropose && isset($data['curation:status'])) {
                throw new \RuntimeException('database is gone');
            }
            if ($this->templateRefused && isset($data['o:resource_template'])) {
                throw new ValidationException('required property missing');
            }
            $this->commits[] = [$id, $clear, $data];
        });
        $this->governance = $this->createMock(GovernanceService::class);
        $this->governance->method('apply')->willReturnCallback(function (int $id, array $raw, string $who) {
            $this->governed[] = [$id, $raw, $who];
            return ['updated' => true];
        });
        $this->recatalog = $this->createMock(RecatalogService::class);
        $this->recatalog->method('apply')->willReturnCallback(function (int $id, array $ids, string $who) {
            $this->aligned[] = [$id, $ids, $who];
            return ['updated' => true, 'properties' => []];
        });
        $this->checker = $this->createMock(IntegrityChecker::class);
        $this->checker->method('check')->willReturnCallback(function ($item) {
            $this->reportCalls[] = 'check:' . $item->id();
            if ($this->checkFails) {
                throw new \RuntimeException('curriculum unreadable');
            }
            $result = $this->createMock(IntegrityResult::class);
            $result->method('getIssues')->willReturn($this->issues);
            return $result;
        });
    }

    private function importer(): LotImporter
    {
        $lookup = new class ($this) implements LotLookup {
            public function __construct(private LotImporterTest $t)
            {
            }
            public function reaClassId(): ?int
            {
                $this->t->classLookups++;
                return 9;
            }
            public function existingItemId(string $key): ?int
            {
                return $this->t->existingFor($key);
            }
            public function lotItemSetId(string $lotKey): ?int
            {
                return $this->t->lotSetFor();
            }
            public function licenceUris(): ?array
            {
                return ['https://creativecommons.org/licenses/by-nc-sa/4.0/'];
            }
            public function resourceTypes(): array
            {
                return ['Materiales visuales: Láminas educativas'];
            }
            public function resourceTypeDataType(): string
            {
                return 'customvocab:1';
            }
            public function curriculumId(string $classTerm, string $identifier): ?int
            {
                return ['cur:Curso|curso:P05' => 15, 'cur:MateriaCurso|asig:PCNA05' => 151][$classTerm . '|' . $identifier]
                    ?? null;
            }
            public function axisId(string $identifier): ?int
            {
                return 'eje:patrimonio' === $identifier ? 700 : null;
            }
        };
        $fetcher = new class ($this) implements LotFetcher {
            public function __construct(private LotImporterTest $t)
            {
            }
            public function probe(string $url): array
            {
                return $this->t->probeFor($url);
            }
            public function download(string $url, int $maxBytes): array
            {
                return $this->t->downloadFor($url);
            }
            public function stage(array $file): string
            {
                return 'token-' . basename($file['path']);
            }
            public function unstage(string $token): void
            {
                $this->t->unstaged[] = $token;
            }
            public function thumbnail(array $file, string $name, int $ownerId): int
            {
                if ($this->t->thumbnailFails) {
                    throw new \RuntimeException('thumbnail: not an image the catalogue accepts');
                }
                return 300;
            }
            public function deleteAsset(int $assetId): void
            {
                $this->t->assetsDeleted[] = $assetId;
            }
        };
        return new LotImporter(
            $this->api,
            $this->writer,
            $this->governance,
            $this->recatalog,
            new WorkflowService($this->api, $this->writer),
            $this->checker,
            $lookup,
            $fetcher,
            42,
            4,
            function (int $id): void {
                $this->reportCalls[] = 'freshen:' . $id;
            }
        );
    }

    public function existingFor(string $key): ?int
    {
        return $this->existing[$key] ?? null;
    }

    public function lotSetFor(): ?int
    {
        return $this->lotSet;
    }

    /** @var array<string,array{status:int,location:?string,size:?int}> */
    public array $probes = [];
    /** @var list<string> */
    public array $probed = [];
    /** @var list<string> */
    public array $unstaged = [];
    /** @var array<string,string> url => reason the download fails with */
    public array $downloadFails = [];

    public function downloadFor(string $url): array
    {
        if (isset($this->downloadFails[$url])) {
            throw new \RuntimeException($this->downloadFails[$url]);
        }
        return ['path' => '/tmp/' . basename((string) parse_url($url, PHP_URL_PATH)), 'name' => 'f', 'mediaType' => 'x'];
    }

    public function probeFor(string $url): array
    {
        $this->probed[] = $url;
        return $this->probes[$url] ?? ['status' => 200, 'location' => null, 'size' => $this->sizes[$url] ?? 1000];
    }

    /** @param array<string,mixed> ...$resources */
    private static function parsed(array ...$resources): array
    {
        return LotFile::parse(json_encode([
            'format' => 'oermanager-lot/1',
            'lot' => ['key' => 'rd-01', 'title' => 'Lote 1'],
            'resources' => $resources,
        ]));
    }

    private static function record(array $extra = []): array
    {
        return $extra + [
            'key' => 'formidable:1234',
            'identifiers' => ['formidable-clave:abc'],
            'dcterms:title' => 'El volcán',
            'dcterms:creator' => ['Ana'],
            'dcterms:license' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
            'dcterms:provenance' => 'Migrado de Recursos Digitales (Formidable 1234).',
            'lrmi:learningResourceType' => 'Materiales visuales: Láminas educativas',
            'lrmi:educationalLevel' => ['curso:P05', 'curso:XX'],
            'schema:about' => ['asig:PCNA05'],
            'dcterms:relation' => ['eje:patrimonio'],
            'links' => [['url' => self::HOST . 'portada', 'label' => 'Portada']],
            'thumbnail' => self::HOST . 't.jpg',
            'media' => [
                ['url' => self::HOST . 'lamina.pdf', 'role' => 'resource', 'kind' => 'file'],
                ['url' => self::HOST . 'paquete.zip', 'role' => 'resource', 'kind' => 'scorm'],
                ['url' => 'https://evil.example.org/x.pdf', 'role' => 'resource', 'kind' => 'file'],
                ['url' => 'http://www3.gobiernodecanarias.org/y.pdf', 'role' => 'gallery', 'kind' => 'file'],
            ],
        ];
    }

    private static function options(bool $dryRun = false): array
    {
        return ['site' => 3, 'contributor' => 'Curadora', 'policy' => new LotUrlPolicy(['www3.gobiernodecanarias.org']),
            'maxBytes' => 100 * 1024 * 1024, 'dryRun' => $dryRun];
    }

    private function createsOf(string $resource): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c[1],
            array_filter($this->creates, static fn (array $c): bool => $c[0] === $resource)
        ));
    }

    public function testCreatesTheRecordPrivateInItsLotAndProposesItThroughTheWorkflow(): void
    {
        $this->issues = [['code' => 'missing_required', 'severity' => 'error'], ['code' => 'retired_term']];
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $this->assertSame('oermanager-lot-result/1', $result['format']);
        $this->assertSame('rd-01', $result['lot']);
        $set = $this->createsOf('item_sets')[0];
        $this->assertFalse($set['o:is_public']);
        $this->assertSame('rd-01', $set['dcterms:identifier'][0]['@value']);

        $item = $this->createsOf('items')[0];
        $this->assertFalse($item['o:is_public']);
        $this->assertSame(['o:id' => 9], $item['o:resource_class']);
        $this->assertSame([['o:id' => 3]], $item['o:site']);
        $this->assertSame([['o:id' => $result['item_set']]], $item['o:item_set']);
        $this->assertSame(['o:id' => 42], $item['o:owner']);
        $this->assertSame(['o:id' => 300], $item['o:thumbnail']);
        $this->assertArrayNotHasKey('curation:status', $item);
        $ids = array_map(static fn (array $v): array => [$v['@value'], $v['is_public']], $item['dcterms:identifier']);
        $this->assertSame([['formidable:1234', false], ['formidable-clave:abc', true]], $ids);
        $this->assertFalse($item['dcterms:provenance'][0]['is_public']);
        $this->assertSame('customvocab:1', $item['lrmi:learningResourceType'][0]['type']);
        $this->assertSame(
            ['type' => 'uri', 'property_id' => 60, '@id' => self::HOST . 'portada', 'o:label' => 'Portada', 'is_public' => true],
            $item['schema:url'][0]
        );
        $this->assertArrayNotHasKey('dcterms:license', $item, 'governance writes the licence');

        $this->assertSame([
            'dcterms:license' => ['https://creativecommons.org/licenses/by-nc-sa/4.0/'],
            'dcterms:creator' => ['Ana'],
        ], $this->governed[0][1]);
        $this->assertSame('Curadora', $this->governed[0][2]);
        $this->assertSame(['lrmi:educationalLevel' => [15], 'schema:about' => [151], 'dcterms:relation' => [700]],
            $this->aligned[0][1]);

        $media = $this->createsOf('media');
        $this->assertCount(2, $media, 'the disallowed host and the http URL are refused');
        // Downloaded once, by the import, and ingested from the local copy: Omeka makes no request of its own.
        $this->assertSame('oermanager_wizard', $media[0]['o:ingester']);
        $this->assertSame('token-lamina.pdf', $media[0]['wizard_token']);
        $this->assertSame(self::HOST . 'lamina.pdf', $media[0]['o:source']);
        $this->assertArrayNotHasKey('ingest_url', $media[0]);
        $this->assertSame('LearningObject', $media[1]['o:ingester'], 'SCORM is deployed by its own module');
        $this->assertSame(self::HOST . 'paquete.zip', $media[1]['ingest_url']);
        $this->assertSame(self::HOST . 'paquete.zip', $media[1]['o:source']);
        $this->assertArrayNotHasKey('file_index', $media[1]);
        $this->assertSame(['token-lamina.pdf'], $this->unstaged, 'the import does not download the package itself');

        $templates = array_values(array_filter($this->commits, static fn (array $c): bool => isset($c[2]['o:resource_template'])));
        $this->assertSame(['o:id' => 4], $templates[0][2]['o:resource_template']);
        $statuses = array_values(array_filter($this->commits, static fn (array $c): bool => isset($c[2]['curation:status'])));
        $this->assertSame('Propuesto', $statuses[0][2]['curation:status'][0]['@value']);

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertSame([['field' => 'lrmi:educationalLevel', 'value' => 'curso:XX', 'reason' => 'no current cur: term']],
            $row['dropped']);
        $this->assertSame(['missing_required'], $row['blocks_publishing']);
        $this->assertNotContains('scorm_as_zip', $row['warnings']);
        $outcomes = array_map(static fn (array $m): string => $m['outcome'], $row['media']);
        $this->assertSame(['created', 'created', 'refused', 'refused'], $outcomes);
        $this->assertSame('host not allowed', $row['media'][2]['reason']);
        $this->assertSame('not https', $row['media'][3]['reason']);
    }

    /** @return iterable<string, array{\Throwable, string}> */
    public static function scormFailures(): iterable
    {
        $refusal = static function (string $message): ValidationException {
            $store = new ErrorStore();
            $store->addError('scorm', $message);
            $exception = new ValidationException();
            $exception->setErrorStore($store);
            return $exception;
        };
        yield 'module missing' => [$refusal('Media must set a valid ingester.'), 'Media must set a valid ingester.'];
        yield 'module without ingest_url' => [$refusal('No files were uploaded'), 'No files were uploaded'];
        yield 'not a SCORM package' => [$refusal('Invalid SCORM package'), 'Invalid SCORM package'];
        yield 'no zip extension' => [new \Error('Class "ZipArchive" not found'), 'Class "ZipArchive" not found'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scormFailures')]
    public function testAScormThatCannotBeDeployedIsLoadedAsAZipWithTheReason(\Throwable $failure, string $reason): void
    {
        $this->scormFails = $failure;
        $result = $this->importer()->import(self::parsed(self::scormRecord()), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertCount(1, $row['media']);
        $this->assertSame(['created', $reason], [$row['media'][0]['outcome'], $row['media'][0]['scorm_reason']]);
        $this->assertContains('scorm_as_zip', $row['warnings']);
        $media = $this->createsOf('media');
        $this->assertSame(['LearningObject', 'oermanager_wizard'], array_column($media, 'o:ingester'));
        $this->assertSame('token-paquete.zip', $media[1]['wizard_token']);
        $this->assertSame('Actividad', $media[1]['dcterms:title'][0]['@value']);
        $this->assertSame(['token-paquete.zip'], $this->unstaged);
    }

    public function testAScormWhoseZipAlsoFailsIsReportedWithBothReasonsAndTheRecordGoesOn(): void
    {
        $this->scormFails = new ValidationException('refused');
        $this->downloadFails = [self::HOST . 'paquete.zip' => 'HTTP 500'];
        $result = $this->importer()->import(self::parsed(self::scormRecord()), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertSame(['failed', 'refused', 'HTTP 500'],
            [$row['media'][0]['outcome'], $row['media'][0]['scorm_reason'], $row['media'][0]['reason']]);
        $this->assertNotContains('scorm_as_zip', $row['warnings'], 'nothing was loaded');
    }

    public function testAScormIsVettedBeforeItReachesTheIngester(): void
    {
        $this->sizes = [self::HOST . 'grande.zip' => 200 * 1024 * 1024];
        $this->probes = [
            self::HOST . 'movido.zip' => ['status' => 302, 'location' => self::HOST . 'real.zip', 'size' => null],
            self::HOST . 'fuera.zip' => ['status' => 302, 'location' => 'https://evil.example.org/x.zip', 'size' => null],
        ];
        $medium = static fn (string $url): array => ['url' => $url, 'role' => 'resource', 'kind' => 'scorm'];
        $result = $this->importer()->import(self::parsed(self::record(['thumbnail' => null, 'media' => [
            $medium('https://evil.example.org/x.zip'),
            $medium(self::HOST . 'grande.zip'),
            $medium(self::HOST . 'fuera.zip'),
            $medium(self::HOST . 'movido.zip'),
        ]])), self::options());

        $this->assertSame(['refused', 'refused', 'refused', 'created'],
            array_column($result['resources'][0]['media'], 'outcome'));
        $this->assertSame([self::HOST . 'real.zip'], array_column($this->createsOf('media'), 'ingest_url'));
    }

    /** @return array<string,mixed> */
    private static function scormRecord(): array
    {
        return self::record(['thumbnail' => null, 'media' => [
            ['url' => self::HOST . 'paquete.zip', 'role' => 'resource', 'kind' => 'scorm', 'title' => 'Actividad'],
        ]]);
    }

    public function testNothingIsInventedValuesTheModuleCannotResolveAreDropped(): void
    {
        $result = $this->importer()->import(self::parsed(self::record([
            'dcterms:license' => 'https://creativecommons.org/licenses/by-nc-sa/3.0/',
            'lrmi:learningResourceType' => 'Tipo inventado',
            'dcterms:relation' => ['eje:otro'],
        ])), self::options());

        $this->assertArrayNotHasKey('dcterms:license', $this->governed[0][1]);
        $this->assertArrayNotHasKey('lrmi:learningResourceType', $this->createsOf('items')[0]);
        $this->assertArrayNotHasKey('dcterms:relation', $this->aligned[0][1]);
        $fields = array_map(static fn (array $d): string => $d['field'], $result['resources'][0]['dropped']);
        $this->assertSame(['dcterms:license', 'lrmi:learningResourceType', 'lrmi:educationalLevel',
            'dcterms:relation'], $fields);
    }

    public function testADryRunResolvesEverythingAndWritesOrFetchesNothing(): void
    {
        $result = $this->importer()->import(self::parsed(self::record()), self::options(true));

        $this->assertSame([], $this->creates);
        $this->assertSame([], $this->commits);
        $this->assertSame([], $this->governed);
        $this->assertTrue($result['dry_run']);
        $this->assertNull($result['item_set']);
        $row = $result['resources'][0];
        $this->assertSame('would_create', $row['outcome']);
        $this->assertSame('curso:XX', $row['dropped'][0]['value']);
        $this->assertSame(['would_create', 'would_create', 'refused', 'refused'],
            array_map(static fn (array $m): string => $m['outcome'], $row['media']));
    }

    public function testARerunSkipsAnExistingKeyAndReusesTheLotItemSet(): void
    {
        $this->existing = ['formidable:1234' => 77];
        $this->lotSet = 812;
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $this->assertSame([], $this->creates);
        $this->assertSame(812, $result['item_set']);
        $this->assertSame(['key' => 'formidable:1234', 'outcome' => 'skipped', 'item' => 77],
            array_intersect_key($result['resources'][0], ['key' => 1, 'outcome' => 1, 'item' => 1]));
    }

    public function testAFailureAfterCreationLeavesNothingHalfCreated(): void
    {
        $this->failPropose = true;
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $row = $result['resources'][0];
        $this->assertSame('failed', $row['outcome']);
        $this->assertStringContainsString('database is gone', $row['reason']);
        $item = $this->createsOf('items');
        $this->assertCount(1, $item);
        $this->assertSame('items', $this->deletes[0][0]);
        $this->assertGreaterThan(500, $this->deletes[0][1]);
        $this->assertArrayNotHasKey('item', $row);
    }

    public function testAnInvalidRecordFailsWithoutWritingAndTheOthersGoOn(): void
    {
        $result = $this->importer()->import(self::parsed(
            ['key' => 'formidable:1', 'dcterms:title' => ''],
            self::record(['key' => 'formidable:2', 'media' => [], 'thumbnail' => null]),
        ), self::options());

        $this->assertSame('failed', $result['resources'][0]['outcome']);
        $this->assertStringContainsString('dcterms:title', $result['resources'][0]['reason']);
        $this->assertSame('created', $result['resources'][1]['outcome']);
        $this->assertCount(1, $this->createsOf('items'));
    }

    public function testOversizeMediaAreRefusedAndOnlyGalleryMediaIsWarned(): void
    {
        $this->sizes = [self::HOST . 'grande.zip' => 200 * 1024 * 1024];
        $result = $this->importer()->import(self::parsed(self::record(['media' => [
            ['url' => self::HOST . 'grande.zip', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'captura.png', 'role' => 'gallery', 'kind' => 'file'],
        ]])), self::options());

        $row = $result['resources'][0];
        $this->assertSame('refused', $row['media'][0]['outcome']);
        $this->assertSame('larger than the limit', $row['media'][0]['reason']);
        $this->assertContains('only_gallery_media', $row['warnings']);

        // A refused resource file and no gallery: the refusal says it all, not «only gallery» (first local run).
        $result = $this->importer()->import(self::parsed(self::record(['key' => 'formidable:2', 'media' => [
            ['url' => self::HOST . 'grande.zip', 'role' => 'resource', 'kind' => 'file'],
        ]])), self::options());
        $row = $result['resources'][0];
        $this->assertSame('refused', $row['media'][0]['outcome']);
        $this->assertNotContains('only_gallery_media', $row['warnings']);
    }

    public function testRedirectsAreFollowedHopByHopAndAnUnsafeHopIsRefused(): void
    {
        $this->probes = [
            self::HOST . 'a.pdf' => ['status' => 302, 'location' => self::HOST . 'real/a.pdf', 'size' => null],
            self::HOST . 'b.pdf' => ['status' => 301, 'location' => 'http://169.254.169.254/latest/meta-data/', 'size' => null],
            self::HOST . 'c.pdf' => ['status' => 302, 'location' => '/relative/c.pdf', 'size' => null],
            self::HOST . 'loop.pdf' => ['status' => 302, 'location' => self::HOST . 'loop.pdf', 'size' => null],
        ];
        $result = $this->importer()->import(self::parsed(self::record(['thumbnail' => null, 'media' => [
            ['url' => self::HOST . 'a.pdf', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'b.pdf', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'c.pdf', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'loop.pdf', 'role' => 'resource', 'kind' => 'file'],
        ]])), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['media'][0]['outcome']);
        $this->assertSame(self::HOST . 'real/a.pdf', $this->createsOf('media')[0]['o:source'], 'the final URL is fetched');
        $this->assertSame(['refused', 'redirect: not https'], [$row['media'][1]['outcome'], $row['media'][1]['reason']]);
        $this->assertSame(self::HOST . 'relative/c.pdf', $this->createsOf('media')[1]['o:source']);
        $this->assertSame(['refused', 'too many redirects'], [$row['media'][3]['outcome'], $row['media'][3]['reason']]);
    }

    public function testAnUnknownSizeOrAFailedProbeIsRefusedAndTheThumbnailIsCheckedToo(): void
    {
        $this->probes = [
            self::HOST . 'sin-tamano.pdf' => ['status' => 200, 'location' => null, 'size' => null],
            self::HOST . 'roto.pdf' => ['status' => 404, 'location' => null, 'size' => null],
            self::HOST . 't.jpg' => ['status' => 200, 'location' => null, 'size' => 500 * 1024 * 1024],
        ];
        $result = $this->importer()->import(self::parsed(self::record(['media' => [
            ['url' => self::HOST . 'sin-tamano.pdf', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'roto.pdf', 'role' => 'resource', 'kind' => 'file'],
        ]])), self::options());

        $row = $result['resources'][0];
        $this->assertSame('size not announced', $row['media'][0]['reason']);
        $this->assertSame('HTTP 404', $row['media'][1]['reason']);
        $this->assertArrayNotHasKey('o:thumbnail', $this->createsOf('items')[0]);
        $this->assertContains('thumbnail_refused', $row['warnings']);
    }

    public function testADownloadThatChangesAfterTheProbeFailsThatMediumOnly(): void
    {
        $this->downloadFails = [self::HOST . 'lamina.pdf' => 'redirect at download time'];
        $result = $this->importer()->import(self::parsed(self::record(['media' => [
            ['url' => self::HOST . 'lamina.pdf', 'role' => 'resource', 'kind' => 'file'],
            ['url' => self::HOST . 'otro.pdf', 'role' => 'resource', 'kind' => 'file'],
        ]])), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertSame(['failed', 'redirect at download time'], [$row['media'][0]['outcome'], $row['media'][0]['reason']]);
        $this->assertSame('created', $row['media'][1]['outcome']);
    }

    public function testAFailedRollbackIsReportedAndTheLotGoesOn(): void
    {
        $this->failPropose = true;
        $this->deleteFails = true;
        $result = $this->importer()->import(self::parsed(
            self::record(['thumbnail' => null, 'media' => []]),
            self::record(['key' => 'formidable:2', 'thumbnail' => null, 'media' => []]),
        ), self::options());

        $this->assertCount(2, $result['resources']);
        $row = $result['resources'][0];
        $this->assertSame('failed', $row['outcome']);
        $this->assertStringContainsString('rollback failed: delete refused', $row['reason']);
        $this->assertGreaterThan(500, $row['item'], 'the half-built item is named so it can be removed by hand');
        $this->assertSame('failed', $result['resources'][1]['outcome']);
    }

    public function testAThumbnailThatCannotBeStoredOnlyWarns(): void
    {
        $this->thumbnailFails = true;
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertContains('thumbnail_failed', $row['warnings']);
        $this->assertArrayNotHasKey('o:thumbnail', $this->createsOf('items')[0]);
    }

    public function testAFailingIntegrityReportNeverDeletesACreatedRea(): void
    {
        $this->checkFails = true;
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $row = $result['resources'][0];
        $this->assertSame('created', $row['outcome']);
        $this->assertNull($row['blocks_publishing']);
        $this->assertContains('integrity_check_failed', $row['warnings']);
        $this->assertSame([], $this->deletes);
    }

    public function testTheItemIsFreshenedBeforeItsReport(): void
    {
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $id = $result['resources'][0]['item'];
        $this->assertSame(['freshen:' . $id, 'check:' . $id], $this->reportCalls);
    }

    public function testTheReaClassIsLookedUpOncePerLot(): void
    {
        $this->importer()->import(self::parsed(
            self::record(['thumbnail' => null, 'media' => []]),
            self::record(['key' => 'formidable:2', 'thumbnail' => null, 'media' => []]),
        ), self::options());
        $this->assertSame(1, $this->classLookups);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function locations(): iterable
    {
        yield 'relative in a directory' => ['https://h/files/', 'a.pdf', 'https://h/files/a.pdf'];
        yield 'relative to a file' => ['https://h/files/x.php', 'a.pdf', 'https://h/files/a.pdf'];
        yield 'dot segments' => ['https://h/a/b/c', '../d/./e.pdf', 'https://h/a/d/e.pdf'];
        yield 'absolute path' => ['https://h/a/b', '/c.pdf', 'https://h/c.pdf'];
        yield 'query only' => ['https://h/dir/f.php?x=1', '?v=2', 'https://h/dir/f.php?v=2'];
        yield 'network path' => ['https://h/a', '//g/b.pdf', 'https://g/b.pdf'];
        yield 'absolute URL' => ['https://h/a', 'http://g/b', 'http://g/b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locations')]
    public function testRelativeRedirectsResolveAsRfc3986Says(string $base, string $location, string $expected): void
    {
        $this->assertSame($expected, LotImporter::resolveLocation($base, $location));
    }

    public function testATemplateTheItemDoesNotMeetIsLeftOutAndWarned(): void
    {
        $this->templateRefused = true;
        $result = $this->importer()->import(self::parsed(self::record()), self::options());

        $this->assertSame('created', $result['resources'][0]['outcome']);
        $this->assertContains('template_not_set', $result['resources'][0]['warnings']);
    }

    /** TASK-118: a job can be stopped between two resources; what is already created stays reported. */
    public function testAStopRequestEndsTheLotBetweenResources(): void
    {
        $rows = [];
        $result = $this->importer()->import(
            self::parsed(
                ['key' => 'formidable:1', 'dcterms:title' => 'Uno'],
                ['key' => 'formidable:2', 'dcterms:title' => 'Dos']
            ),
            self::options() + [
                'shouldStop' => static function () use (&$rows): bool {
                    return 1 === count($rows);
                },
                'onRow' => static function (array $row, int $done, int $total) use (&$rows): void {
                    $rows[] = [$row['key'], $row['outcome'], $done, $total];
                },
            ]
        );
        $this->assertSame([['formidable:1', 'created', 1, 2]], $rows);
        $this->assertCount(1, $this->createsOf('items'));
        $this->assertCount(1, $result['resources']);
        $this->assertTrue($result['stopped']);
    }

    public function testALotThatIsNotStoppedDoesNotSayIt(): void
    {
        $result = $this->importer()->import(
            self::parsed(['key' => 'formidable:1', 'dcterms:title' => 'Uno']),
            self::options()
        );
        $this->assertArrayNotHasKey('stopped', $result);
    }

    /** TASK-118: with `probe`, a dry run asks for the size of each medium, and still downloads and writes nothing. */
    public function testADryRunWithProbeReportsTheMediaThatCannotBeFetched(): void
    {
        $lost = self::HOST . 'lost.pdf';
        $this->probes[$lost] = ['status' => 404, 'location' => null, 'size' => null];
        $lot = self::parsed(['key' => 'formidable:1', 'dcterms:title' => 'Uno', 'media' => [
            ['url' => self::HOST . 'a.pdf', 'role' => 'resource'],
            ['url' => $lost, 'role' => 'resource'],
        ]]);

        $result = $this->importer()->import($lot, self::options(true) + ['probe' => true]);
        $media = $result['resources'][0]['media'];
        $this->assertSame(['would_create', 'refused'], array_column($media, 'outcome'));
        $this->assertSame('HTTP 404', $media[1]['reason']);
        $this->assertSame([], $this->creates);

        $this->probed = [];
        $this->importer()->import($lot, self::options(true));
        $this->assertSame([], $this->probed, 'without probe a dry run asks for nothing (oer:import-lot)');
    }

    /** The import only warns about a thumbnail it cannot fetch, so the simulation has to say it before. */
    public function testADryRunWithProbeReportsAThumbnailThatCannotBeFetched(): void
    {
        $this->probes[self::HOST . 't.jpg'] = ['status' => 404, 'location' => null, 'size' => null];
        $lot = self::parsed(self::record(['media' => []]));

        $result = $this->importer()->import($lot, self::options(true) + ['probe' => true]);
        $this->assertSame('would_create', $result['resources'][0]['outcome']);
        $this->assertSame(['thumbnail_refused'], $result['resources'][0]['warnings']);
        $this->assertSame([], $this->creates);

        $this->probed = [];
        $result = $this->importer()->import($lot, self::options(true));
        $this->assertSame([], $this->probed);
        $this->assertArrayNotHasKey('warnings', $result['resources'][0]);
    }
}
