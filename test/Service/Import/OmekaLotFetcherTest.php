<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use Doctrine\ORM\EntityManager;
use Laminas\Http\Client;
use Laminas\Http\Response;
use OERManager\Service\Import\OmekaLotFetcher;
use OERManager\Service\Wizard\WizardUploadStore;
use Omeka\Api\Manager as ApiManager;
use Omeka\File\TempFileFactory;
use PHPUnit\Framework\TestCase;

/** TASK-072: the network side of oer:import-lot, as far as it runs without the network. */
final class OmekaLotFetcherTest extends TestCase
{
    private string $dir;
    private ?int $userId = 42;
    private $api;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/oer_lot_fetcher_' . bin2hex(random_bytes(6));
        Client::$nextResponse = null;
        Client::$nextException = null;
        $this->api = $this->createMock(ApiManager::class);
    }

    protected function tearDown(): void
    {
        Client::$nextResponse = null;
        Client::$nextException = null;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($this->dir);
        @rmdir($this->dir);
    }

    private function fetcher(?string $storeDir = null): OmekaLotFetcher
    {
        return new OmekaLotFetcher(
            static fn () => new Client(),
            $this->createMock(TempFileFactory::class),
            new WizardUploadStore($storeDir ?? $this->dir),
            fn (): ?int => $this->userId,
            new EntityManager(),
            $this->api,
            ['allowed_media_types' => [], 'allowed_extensions' => []],
            []
        );
    }

    private function tempFile(): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'oer-lot-test-');
        file_put_contents($path, 'pdf');
        return ['path' => $path, 'name' => 'a.pdf', 'mediaType' => 'application/pdf'];
    }

    public function testTheProbeDoesNotFollowRedirects(): void
    {
        Client::$nextResponse = (new Response())->setStatusCode(302)
            ->addHeaderLine('Location', ' https://h/b.pdf ')->addHeaderLine('Content-Length', '12');
        $probe = $this->fetcher()->probe('https://h/a.pdf');

        $this->assertSame(['status' => 302, 'location' => 'https://h/b.pdf', 'size' => 12], $probe);
        $this->assertSame(['maxredirects' => 0], Client::$last->record['options']);
        $this->assertSame('HEAD', Client::$last->record['method']);
        $this->assertSame('https://h/a.pdf', Client::$last->record['uri']);
    }

    public function testAProbeThatFailsIsStatusZero(): void
    {
        Client::$nextException = new \RuntimeException('timeout');
        $this->assertSame(['status' => 0, 'location' => null, 'size' => null], $this->fetcher()->probe('https://h/a'));
        Client::$nextException = null;
        Client::$nextResponse = (new Response())->setStatusCode(200);
        $this->assertSame(['status' => 200, 'location' => null, 'size' => null], $this->fetcher()->probe('https://h/a'));
    }

    public function testAStagedFileBelongsToTheSessionUserAndIsForgotten(): void
    {
        $fetcher = $this->fetcher();
        $file = $this->tempFile();
        $token = $fetcher->stage($file);
        $store = new WizardUploadStore($this->dir);
        $this->assertSame('a.pdf', $store->get(42, $token)['name']);
        $this->assertNull($store->get(7, $token), 'another user cannot ingest it');
        $fetcher->unstage($token);
        $this->assertNull($store->get(42, $token));
    }

    public function testAFileThatCannotBeStagedLeavesNoTemporaryFile(): void
    {
        $this->userId = null;
        $file = $this->tempFile();
        try {
            $this->fetcher()->stage($file);
            $this->fail('expected a refusal without a session user');
        } catch (\RuntimeException $e) {
            $this->assertFileDoesNotExist($file['path']);
        }

        $this->userId = 42;
        file_put_contents($this->dir, 'a file where the store directory should be');
        $file = $this->tempFile();
        try {
            $this->fetcher($this->dir)->stage($file);
            $this->fail('expected a refusal when the store cannot write');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('cannot stage the file', $e->getMessage());
            $this->assertFileDoesNotExist($file['path']);
        }
    }

    public function testAnAssetIsDeletedThroughTheApi(): void
    {
        $this->api->expects($this->once())->method('delete')->with('assets', 300);
        $this->fetcher()->deleteAsset(300);
    }

    public function testProxyAndCaSettingsReachTheDownload(): void
    {
        $this->assertSame([], OmekaLotFetcher::curlOptions(['adapter' => 'Socket', 'sslcapath' => null, 'sslcafile' => null]));
        $this->assertSame([
            CURLOPT_CAINFO => '/etc/ca.pem',
            CURLOPT_PROXY => 'proxy.gobcan.es',
            CURLOPT_PROXYPORT => 8080,
            CURLOPT_PROXYUSERPWD => 'u:p',
        ], OmekaLotFetcher::curlOptions(['sslcafile' => '/etc/ca.pem', 'proxy_host' => 'proxy.gobcan.es',
            'proxy_port' => '8080', 'proxy_user' => 'u', 'proxy_pass' => 'p']));
    }
}
