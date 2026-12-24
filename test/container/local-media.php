<?php

// CLI only, like the harnesses that require it.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * A media with a real file for a throwaway REA: ADR-0028 publishes nothing
 * without one (`missing_downloadable`). Omeka's own theme image goes through
 * the wizard's upload store, because Omeka's `url` ingester refuses private
 * hosts such as localhost. The file is deleted with its item.
 *
 * @param int $userId the user authenticated when the item is created
 * @return array<string,mixed> one entry of `o:media`
 */
function localImageMedia(\Laminas\ServiceManager\ServiceLocatorInterface $services, int $userId): array
{
    $copy = (string) tempnam(sys_get_temp_dir(), 'oer');
    copy('/var/www/html/application/asset/img/theme.jpg', $copy);
    $store = $services->get(\OERManager\Service\Wizard\WizardUploadStore::class);
    $token = $store->put($userId, $copy, 'theme.jpg', 'image/jpeg');
    register_shutdown_function(static fn () => $store->forget($token));
    return [
        'o:ingester' => \OERManager\Media\Ingester\WizardIngester::NAME,
        \OERManager\Media\Ingester\WizardIngester::TOKEN_KEY => $token,
        'o:is_public' => false,
    ];
}
