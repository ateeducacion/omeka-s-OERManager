<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

use Doctrine\ORM\EntityManager;
use Laminas\Http\Client;
use Laminas\Http\Request;
use Omeka\Api\Manager as ApiManager;
use Omeka\Entity\Asset;
use Omeka\Entity\User;
use Omeka\File\Downloader;
use Omeka\File\Validator;
use Omeka\Stdlib\ErrorStore;

/**
 * TASK-072: LotFetcher on Omeka's own HTTP client and file storage. A thumbnail is stored as the core's
 * AssetAdapter stores an upload (same media type validation, storeAsset), because the assets API only
 * accepts an HTTP upload, which the command line cannot make.
 */
class OmekaLotFetcher implements LotFetcher
{
    /**
     * @param \Closure(): Client $client Omeka\HttpClient is not shared: one per request
     * @param array{allowed_media_types:list<string>, allowed_extensions:list<string>} $assetRules
     */
    public function __construct(
        private readonly \Closure $client,
        private readonly Downloader $downloader,
        private readonly EntityManager $entityManager,
        private readonly ApiManager $api,
        private readonly array $assetRules
    ) {
    }

    public function probe(string $url): array
    {
        try {
            $client = ($this->client)();
            $client->setOptions(['maxredirects' => 0]);
            $client->setUri($url)->setMethod(Request::METHOD_HEAD);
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

    public function thumbnail(string $url, string $name, int $ownerId): int
    {
        $errors = new ErrorStore();
        $tempFile = $this->downloader->download($url, $errors);
        if (false === $tempFile) {
            throw new \RuntimeException('thumbnail: the download failed');
        }
        try {
            $rules = $this->assetRules;
            $validator = new Validator($rules['allowed_media_types'], $rules['allowed_extensions']);
            if (!$validator->validate($tempFile, $errors)) {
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
