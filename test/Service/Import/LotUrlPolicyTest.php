<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\LotUrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TASK-072, spec section 2 rule 5: https only, from the hosts the operator allows. */
final class LotUrlPolicyTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function urls(): iterable
    {
        yield 'exact host' => ['https://www3.gobiernodecanarias.org/a.pdf', null];
        yield 'subdomain of a dotted entry' => ['https://www2.gobcan.es/a.pdf', null];
        yield 'the dotted domain itself' => ['https://gobcan.es/a.pdf', null];
        yield 'case does not matter' => ['HTTPS://WWW3.GobiernoDeCanarias.org/a.pdf', null];
        yield 'http' => ['http://www3.gobiernodecanarias.org/a.pdf', 'not https'];
        yield 'other host' => ['https://www.youtube.com/watch', 'host not allowed'];
        yield 'look-alike suffix' => ['https://www3.gobiernodecanarias.org.ejemplo.com/a', 'host not allowed'];
        yield 'subdomain of an exact entry' => ['https://x.www3.gobiernodecanarias.org/a', 'host not allowed'];
        yield 'look-alike of a dotted entry' => ['https://evilgobcan.es/a', 'host not allowed'];
        yield 'credentials' => ['https://u:p@www3.gobiernodecanarias.org/a', 'credentials or port in the URL'];
        yield 'port' => ['https://www3.gobiernodecanarias.org:8443/a', 'credentials or port in the URL'];
        yield 'not a URL' => ['ftp:/x', 'not https'];
    }

    #[DataProvider('urls')]
    public function testOnlyHttpsFromAllowedHosts(string $url, ?string $refusal): void
    {
        $policy = new LotUrlPolicy(['www3.gobiernodecanarias.org', '.gobcan.es', ' ', '.']);
        $this->assertSame($refusal, $policy->refusal($url));
    }

    public function testNoHostsAllowsNothing(): void
    {
        $this->assertSame('host not allowed', (new LotUrlPolicy([]))->refusal('https://www3.gobiernodecanarias.org/a'));
    }
}
