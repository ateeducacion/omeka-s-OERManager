<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-072: the network side of oer:import-lot, behind an interface so LotImporter is tested on the
 * host. OmekaLotFetcher is the implementation. Callers check the URL policy first (LotUrlPolicy).
 */
interface LotFetcher
{
    /**
     * One HEAD request to $url that does NOT follow redirects, so the caller can check every hop against the
     * URL policy (security review of 2026-12-18: a redirect must not lead to a host that is not allowed).
     * A request that fails is status 0.
     *
     * @return array{status:int, location:?string, size:?int} size = the announced Content-Length, or null
     */
    public function probe(string $url): array;

    /**
     * Downloads $url and stores it as an asset owned by $ownerId, named $name.
     *
     * @throws \RuntimeException when the download or the storage fails
     */
    public function thumbnail(string $url, string $name, int $ownerId): int;

    public function deleteAsset(int $assetId): void;
}
