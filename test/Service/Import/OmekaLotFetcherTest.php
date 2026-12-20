<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\OmekaLotFetcher;
use PHPUnit\Framework\TestCase;

/** TASK-072, code review of PR #141: the curl download honours Omeka's http_client proxy and CA settings. */
final class OmekaLotFetcherTest extends TestCase
{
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
