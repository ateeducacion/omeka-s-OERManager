<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Curriculum;

use OERManager\Service\Curriculum\CurriculumSite;
use PHPUnit\Framework\TestCase;

/**
 * TASK-069 (c): the configuration page warns when the curriculum or the
 * thematic axes are outside the «Currículo» site, because IsolatedSites hides
 * them from every curator and proposer who is not a global administrator.
 */
final class CurriculumSiteTest extends TestCase
{
    private const SITE = 7;
    private const SCHEME = 100;
    private const RETIRED = 101;
    private const AXES = 500;

    /** @var list<array{0:string,1:array<string,mixed>}> */
    private array $queries = [];

    /**
     * A catalogue where the curriculum has 10 terms (8 in the site), the
     * retired set 3 (all in), the axes 4 (none in); the scheme item set is in
     * the site and the retired one is not.
     */
    private function site(array $counts = []): CurriculumSite
    {
        $counts += [
            'items:scheme' => 10, 'items:scheme:site' => 8,
            'items:retired' => 3, 'items:retired:site' => 3,
            'items:axes' => 4, 'items:axes:site' => 0,
            'item_sets:scheme:site' => 1, 'item_sets:retired:site' => 0,
        ];
        return new CurriculumSite(function (string $resource, array $query) use ($counts): int {
            $this->queries[] = [$resource, $query];
            $what = match (true) {
                isset($query['property']) => 'axes',
                self::SCHEME === ($query['item_set_id'] ?? $query['id'] ?? null) => 'scheme',
                default => 'retired',
            };
            $key = $resource . ':' . $what . (isset($query['site_id']) ? ':site' : '');
            return $counts[$key];
        });
    }

    /** @return list<string> the message templates, in order */
    private static function templates(array $warnings): array
    {
        return array_column($warnings, 0);
    }

    public function testWithoutIsolationThereIsNothingToWarnAndNothingIsCounted(): void
    {
        $this->assertSame([], $this->site()->warnings(false, null, self::SCHEME, self::RETIRED, self::AXES));
        $this->assertSame([], $this->queries);
    }

    public function testUnderIsolationAMissingSiteIsTheOnlyWarning(): void
    {
        $warnings = $this->site()->warnings(true, null, self::SCHEME, self::RETIRED, self::AXES);

        $this->assertSame([[CurriculumSite::NO_SITE, []]], $warnings);
        $this->assertSame([], $this->queries);
    }

    public function testCountsTheTermsAndTheItemSetsOutsideTheSite(): void
    {
        $warnings = $this->site()->warnings(true, self::SITE, self::SCHEME, self::RETIRED, self::AXES);

        $this->assertSame([
            [CurriculumSite::SET_OUTSIDE, [self::RETIRED, self::SITE]],
            [CurriculumSite::TERMS_OUTSIDE, [2, 10, self::SITE]],
            [CurriculumSite::AXES_OUTSIDE, [4, 4, self::SITE]],
        ], $warnings);
    }

    public function testAllInsideMeansNoWarning(): void
    {
        $site = $this->site([
            'items:scheme:site' => 10, 'items:axes:site' => 4, 'item_sets:retired:site' => 1,
        ]);

        $this->assertSame([], $site->warnings(true, self::SITE, self::SCHEME, self::RETIRED, self::AXES));
    }

    public function testRetiredTermsOutsideHaveTheirOwnWarning(): void
    {
        $site = $this->site([
            'items:scheme:site' => 10, 'items:axes:site' => 4, 'item_sets:retired:site' => 1,
            'items:retired:site' => 1,
        ]);

        $this->assertSame(
            [[CurriculumSite::RETIRED_OUTSIDE, [2, 3, self::SITE]]],
            $site->warnings(true, self::SITE, self::SCHEME, self::RETIRED, self::AXES)
        );
    }

    public function testWhatIsNotConfiguredIsNotChecked(): void
    {
        $this->assertSame([], $this->site()->warnings(true, self::SITE, null, null, null));
        $this->assertSame([], $this->queries);
    }

    public function testCountsFilterBySite(): void
    {
        $this->site()->warnings(true, self::SITE, self::SCHEME, null, null);

        $this->assertContains(['item_sets', ['id' => self::SCHEME, 'site_id' => self::SITE]], $this->queries);
        $this->assertContains(['items', ['item_set_id' => self::SCHEME]], $this->queries);
        $this->assertContains(['items', ['item_set_id' => self::SCHEME, 'site_id' => self::SITE]], $this->queries);
    }

    public function testAxesAreTheTermsOfTheConfiguredTermSet(): void
    {
        $this->site()->warnings(true, self::SITE, null, null, self::AXES);

        $this->assertSame(['items', ['property' => [[
            'property' => 'schema:inDefinedTermSet', 'type' => 'res', 'text' => (string) self::AXES,
        ]]]], $this->queries[0]);
    }

    public function testACountThatFailsSkipsOnlyThatCheck(): void
    {
        $site = new CurriculumSite(static function (string $resource, array $query): int {
            if (isset($query['property'])) {
                throw new \RuntimeException('api down');
            }
            return isset($query['site_id']) ? 0 : 5;
        });

        $warnings = $site->warnings(true, self::SITE, self::SCHEME, null, self::AXES);

        $this->assertSame([CurriculumSite::SET_OUTSIDE, CurriculumSite::TERMS_OUTSIDE], self::templates($warnings));
    }
}
