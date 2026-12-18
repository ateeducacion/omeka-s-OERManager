<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-072: the network side of oer:import-lot, behind an interface so LotImporter is tested on the
 * host. OmekaLotFetcher is the implementation. Callers check the URL policy first (LotUrlPolicy).
 */
interface LotFetcher
{
    /** The size the server announces for $url, or null when it announces none. */
    public function contentLength(string $url): ?int;

    /**
     * Downloads $url and stores it as an asset owned by $ownerId, named $name.
     *
     * @throws \RuntimeException when the download or the storage fails
     */
    public function thumbnail(string $url, string $name, int $ownerId): int;

    public function deleteAsset(int $assetId): void;
}
