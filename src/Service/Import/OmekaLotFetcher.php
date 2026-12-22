<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use Doctrine\ORM\EntityManager;
use Laminas\Http\Client;
use Laminas\Http\Request;
use OERManager\Service\Wizard\WizardUploadStore;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\Asset;
use Omeka\Entity\User;
use Omeka\File\TempFileFactory;
use Omeka\File\Validator;
use Omeka\Stdlib\ErrorStore;

/**
 * TASK-072: LotFetcher. Probes with Omeka's HTTP client and redirects off; downloads with curl, over https
 * only, without following redirects and stopping past the cap while reading, so what is ingested is exactly
 * what was checked (security review of 2026-12-18). A downloaded medium is staged in WizardUploadStore for
 * the module's own ingester; a thumbnail is stored as the core's AssetAdapter stores an upload (same media
 * type validation, storeAsset), because the assets API only accepts an HTTP upload.
 */
class OmekaLotFetcher implements LotFetcher
{
    /** Seconds for one download: enough for a package of 1 GB on a slow line. A stalled one stops sooner. */
    private const TIMEOUT = 3600;
    /** Below this many bytes per second during STALL_SECONDS, the download is given up. */
    private const STALL_BYTES = 1024;
    private const STALL_SECONDS = 60;

    /**
     * @param \Closure(): Client $client Omeka\HttpClient is not shared: one per request
     * @param \Closure(): ?int $currentUserId the session user, who must own a staged file (WizardIngester)
     * @param array{allowed_media_types:list<string>, allowed_extensions:list<string>} $assetRules
     * @param array<string,mixed> $httpConfig Omeka's `http_client` config: its proxy and CA settings also
     *   apply to the curl download (code review of PR #141)
     */
    public function __construct(
        private readonly \Closure $client,
        private readonly TempFileFactory $tempFileFactory,
        private readonly WizardUploadStore $store,
        private readonly \Closure $currentUserId,
        private readonly EntityManager $entityManager,
        private readonly ApiManager $api,
        private readonly array $assetRules,
        private readonly array $httpConfig = []
    ) {
    }

    public function probe(string $url): array
    {
        try {
            $client = ($this->client)();
            $client->setOptions(['maxredirects' => 0]);
            $client->setUri($url);
            $client->setMethod(Request::METHOD_HEAD);
            $response = $client->send();
            $headers = $response->getHeaders();
            $location = $headers->get('Location');
            $length = $headers->get('Content-Length');
            return [
                'status' => $response->getStatusCode(),
                'location' => false === $location ? null : trim($location->getFieldValue()),
                'size' => false === $length ? null : (int) $length->getFieldValue(),
            ];
        } catch (\Throwable $e) {
            return ['status' => 0, 'location' => null, 'size' => null];
        }
    }

    public function download(string $url, int $maxBytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'oer-lot-');
        $handle = fopen($path, 'wb');
        if (false === $handle) {
            throw new \RuntimeException('cannot write a temporary file');
        }
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FILE => $handle,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_LOW_SPEED_LIMIT => self::STALL_BYTES,
            CURLOPT_LOW_SPEED_TIME => self::STALL_SECONDS,
            CURLOPT_MAXFILESIZE => $maxBytes,
            CURLOPT_NOPROGRESS => false,
            // Stops a body that grows past the cap even when no size was announced for this request.
            CURLOPT_XFERINFOFUNCTION => static fn ($c, int $total, int $done): int => $done > $maxBytes ? 1 : 0,
        ]);
        curl_setopt_array($curl, self::curlOptions($this->httpConfig));
        $ok = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        fclose($handle);
        if (false === $ok || $status < 200 || $status >= 300) {
            @unlink($path);
            if ($status >= 300 && $status < 400) {
                throw new \RuntimeException('redirect at download time');
            }
            throw new \RuntimeException($status > 0 && false !== $ok ? "HTTP {$status}" : 'download failed: ' . $error);
        }
        $name = rawurldecode(basename((string) parse_url($url, PHP_URL_PATH))) ?: 'fichero';
        $mediaType = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        return ['path' => $path, 'name' => $name, 'mediaType' => $mediaType];
    }

    /**
     * The http_client settings that matter to a download: CA file or path, and a proxy (as the Laminas
     * Proxy adapter names it). Pure, so it is tested on the host.
     *
     * @param array<string,mixed> $config
     * @return array<int,mixed>
     */
    public static function curlOptions(array $config): array
    {
        $options = [];
        if (!empty($config['sslcafile'])) {
            $options[CURLOPT_CAINFO] = (string) $config['sslcafile'];
        }
        if (!empty($config['sslcapath'])) {
            $options[CURLOPT_CAPATH] = (string) $config['sslcapath'];
        }
        if (!empty($config['proxy_host'])) {
            $options[CURLOPT_PROXY] = (string) $config['proxy_host'];
            if (!empty($config['proxy_port'])) {
                $options[CURLOPT_PROXYPORT] = (int) $config['proxy_port'];
            }
            if (!empty($config['proxy_user'])) {
                $options[CURLOPT_PROXYUSERPWD] = $config['proxy_user'] . ':' . ($config['proxy_pass'] ?? '');
            }
        }
        return $options;
    }

    public function stage(array $file): string
    {
        $userId = ($this->currentUserId)();
        if (null === $userId) {
            @unlink($file['path']);
            throw new \RuntimeException('no session user to stage the file for');
        }
        try {
            return $this->store->put($userId, $file['path'], $file['name'], $file['mediaType']);
        } catch (\Throwable $e) {
            @unlink($file['path']);
            throw new \RuntimeException('cannot stage the file: ' . $e->getMessage());
        }
    }

    public function unstage(string $token): void
    {
        $this->store->forget($token);
    }

    public function thumbnail(array $file, string $name, int $ownerId): int
    {
        $tempFile = $this->tempFileFactory->build();
        try {
            if (!@copy($file['path'], $tempFile->getTempPath())) {
                throw new \RuntimeException('thumbnail: cannot prepare the file');
            }
            $tempFile->setSourceName($file['name']);
            $rules = $this->assetRules;
            $validator = new Validator($rules['allowed_media_types'], $rules['allowed_extensions']);
            if (!$validator->validate($tempFile, new ErrorStore())) {
                throw new \RuntimeException('thumbnail: not an image the catalogue accepts');
            }
            $asset = new Asset();
            $asset->setName(mb_substr($name, 0, 255));
            $asset->setStorageId($tempFile->getStorageId());
            $asset->setExtension($tempFile->getExtension());
            $asset->setMediaType($tempFile->getMediaType());
            $asset->setOwner($this->entityManager->getReference(User::class, $ownerId));
            $tempFile->storeAsset();
            $this->entityManager->persist($asset);
            $this->entityManager->flush();
            return (int) $asset->getId();
        } finally {
            $tempFile->delete();
        }
    }

    /** Through the API, which also removes the stored file. */
    public function deleteAsset(int $assetId): void
    {
        $this->api->delete('assets', $assetId);
    }
}
