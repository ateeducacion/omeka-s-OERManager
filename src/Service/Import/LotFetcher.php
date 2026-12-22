<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-072: the network side of oer:import-lot, behind an interface so LotImporter is tested on the
 * host. OmekaLotFetcher is the implementation. Callers check the URL policy on every hop first.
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
     * Downloads $url once, without following redirects, over https only, and stops past $maxBytes. The file is
     * then staged for the module's own ingester, so Omeka makes no request of its own (security review of
     * 2026-12-18: no gap between the check and the download).
     *
     * @return array{path:string, name:string, mediaType:string}
     * @throws \RuntimeException with the reason, when the download fails or the answer changed since the probe
     */
    public function download(string $url, int $maxBytes): array;

    /**
     * Hands a downloaded file to WizardUploadStore for the `oermanager_wizard` ingester; returns its token.
     *
     * @param array{path:string, name:string, mediaType:string} $file
     */
    public function stage(array $file): string;

    public function unstage(string $token): void;

    /**
     * Stores a downloaded image as an asset owned by $ownerId, named $name.
     *
     * @param array{path:string, name:string, mediaType:string} $file
     * @throws \RuntimeException when it is not an image the catalogue accepts
     */
    public function thumbnail(array $file, string $name, int $ownerId): int;

    public function deleteAsset(int $assetId): void;
}
