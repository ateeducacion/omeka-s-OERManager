<?php

declare(strict_types=1);

namespace OERManager\Test\Service;

use OERManager\Service\ReaSite;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/**
 * TASK-067 (ADR-0023 §1.4): every REA belongs to the REA site. Membership is
 * one id-only search per request, never a query per row.
 */
final class ReaSiteTest extends TestCase
{
    use RepresentationFactory;

    /** A DBAL-like connection whose `site` table holds $siteIds. */
    private static function connection(array $siteIds = []): object
    {
        return new class ($siteIds) {
            public int $queries = 0;

            public function __construct(private array $siteIds)
            {
            }

            public function fetchOne(string $sql, array $params = []): mixed
            {
                $this->queries++;
                return in_array((int) ($params[0] ?? 0), $this->siteIds, true) ? 1 : false;
            }
        };
    }

    public function testUnconfiguredSiteIsNotEvaluated(): void
    {
        $api = $this->createMock(Manager::class);
        $api->expects($this->never())->method('search');
        $site = new ReaSite($api, new Settings(), self::connection());
        $this->assertNull($site->siteId());
        $this->assertNull($site->contains(5));
    }

    public function testMembershipIsOneScalarSearchPerRequest(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '1');
        $api = $this->createMock(Manager::class);
        $api->expects($this->once())->method('read')->with('sites', 1)->willReturn($this->response($this->item(1)));
        $api->expects($this->once())->method('search')
            ->with('items', ['site_id' => 1], ['returnScalar' => 'id'])
            ->willReturn($this->response([5 => 5, 6 => 6]));
        $site = new ReaSite($api, $settings, self::connection());
        $this->assertSame(1, $site->siteId());
        $this->assertTrue($site->contains(5));
        $this->assertTrue($site->contains(6));
        $this->assertFalse($site->contains(7));
    }

    public function testForgetReadsTheMembersAgain(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '1');
        $api = $this->createMock(Manager::class);
        $api->method('read')->willReturn($this->response($this->item(1)));
        $api->expects($this->exactly(2))->method('search')
            ->willReturnOnConsecutiveCalls($this->response([5 => 5]), $this->response([5 => 5, 6 => 6]));
        $site = new ReaSite($api, $settings, self::connection());
        $this->assertFalse($site->contains(6));
        $site->forget();
        $this->assertTrue($site->contains(6));
    }

    public function testADeletedSiteIsNotEvaluated(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, 9);
        $api = $this->createMock(Manager::class);
        $api->method('read')->willThrowException(new \RuntimeException('gone'));
        $api->expects($this->never())->method('search');
        $site = new ReaSite($api, $settings, self::connection());
        $this->assertFalse($site->exists(9));
        $this->assertNull($site->contains(5));
        $this->assertNull($site->contains(6));
    }

    public function testGoverningSiteIsTheConfiguredSiteWhenItExists(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '9');
        $api = $this->createMock(Manager::class);
        $api->expects($this->never())->method('read');
        $connection = self::connection([9]);
        $site = new ReaSite($api, $settings, $connection);
        $this->assertSame(9, $site->governingSiteId());
        $this->assertSame(9, $site->governingSiteId());
        $this->assertSame(1, $connection->queries, 'one query per request');
    }

    public function testGoverningSiteIsNullWhenTheConfiguredSiteIsGone(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '9');
        $api = $this->createMock(Manager::class);
        $api->expects($this->never())->method('read');
        $site = new ReaSite($api, $settings, self::connection([4]));
        $this->assertNull($site->governingSiteId());
    }

    public function testGoverningSiteIsNullWhenUnconfigured(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '');
        $api = $this->createMock(Manager::class);
        $api->expects($this->never())->method('read');
        $connection = self::connection([9]);
        $site = new ReaSite($api, $settings, $connection);
        $this->assertNull($site->governingSiteId());
        $this->assertSame(0, $connection->queries);
    }

    /** ADR-0026 / R8: the ACL assertion asks inside isAllowed(); never the API. */
    public function testGoverningSiteFollowsTheSettingWithoutTheApi(): void
    {
        $settings = new Settings();
        $settings->set(ReaSite::SETTING, '9');
        $api = $this->createMock(Manager::class);
        $api->expects($this->never())->method($this->anything());
        $site = new ReaSite($api, $settings, self::connection([4, 9]));
        $this->assertSame(9, $site->governingSiteId());
        $settings->set(ReaSite::SETTING, '4');
        $this->assertSame(4, $site->governingSiteId());
        $settings->set(ReaSite::SETTING, '5');
        $this->assertNull($site->governingSiteId());
    }
}
