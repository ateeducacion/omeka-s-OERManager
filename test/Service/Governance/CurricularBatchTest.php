<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Governance;

use OERManager\Service\Governance\CurricularBatch;
use PHPUnit\Framework\TestCase;

/** TASK-108, ADR-0048. */
final class CurricularBatchTest extends TestCase
{
    private const COURSE_ONLY = [CurricularBatch::COURSE => ['5']];
    private const WITH_SUBJECT = [CurricularBatch::COURSE => ['5'], CurricularBatch::SUBJECT => ['7']];

    /** @param list<string> $present */
    private function written(array $raw, bool $onlyEmpty, array $present): array
    {
        return array_keys(CurricularBatch::forRea(
            $raw,
            $onlyEmpty,
            static fn (string $term): bool => in_array($term, $present, true)
        )['write']);
    }

    public function testFillWritesCourseAndSubjectOnlyWhenTheReaHasNoAnchoringAtAll(): void
    {
        $both = array_keys(self::WITH_SUBJECT);
        $this->assertSame($both, $this->written(self::WITH_SUBJECT, true, [CurricularBatch::THEME]));
        foreach ([CurricularBatch::COURSE, CurricularBatch::SUBJECT, 'lrmi:teaches', 'lrmi:assesses'] as $term) {
            $this->assertSame([], $this->written(self::WITH_SUBJECT, true, [$term]), $term);
        }
    }

    public function testReplaceNeverSeparatesACourseFromWhatDependsOnIt(): void
    {
        $this->assertSame([CurricularBatch::COURSE], $this->written(self::COURSE_ONLY, false, [CurricularBatch::COURSE]));
        $this->assertSame([], $this->written(self::COURSE_ONLY, false, [CurricularBatch::SUBJECT]));
        $this->assertCount(2, $this->written(self::WITH_SUBJECT, false, [CurricularBatch::SUBJECT]));
        $this->assertSame([], $this->written(self::WITH_SUBJECT, false, ['lrmi:assesses']));
    }

    public function testThemesDoNotDependOnTheAnchoring(): void
    {
        $raw = self::COURSE_ONLY + [CurricularBatch::THEME => ['1']];
        $has = static fn (string $term): bool => 'lrmi:teaches' === $term;
        $this->assertSame(
            ['write' => [CurricularBatch::THEME => ['1']], 'skipped' => [CurricularBatch::COURSE]],
            CurricularBatch::forRea($raw, true, $has)
        );
        $this->assertSame([], $this->written([CurricularBatch::THEME => ['1']], true, [CurricularBatch::THEME]));
    }

    public function testErrorsOfTheBatchItself(): void
    {
        $this->assertSame([], CurricularBatch::errors(self::WITH_SUBJECT));
        $this->assertSame(
            [CurricularBatch::SUBJECT => 'course-required'],
            CurricularBatch::errors([CurricularBatch::SUBJECT => ['7']])
        );
        $this->assertSame(
            [CurricularBatch::THEME => 'too-many-themes'],
            CurricularBatch::errors([CurricularBatch::THEME => ['1', '2', '3', '4']])
        );
        $this->assertSame([], CurricularBatch::errors([CurricularBatch::THEME => ['1', '2', '3', '3']]));
        $this->assertSame([CurricularBatch::THEME => 'invalid'], CurricularBatch::errors([CurricularBatch::THEME => ['x']]));
        $this->assertSame(
            [CurricularBatch::COURSE => 'too-many-anchors'],
            CurricularBatch::errors([CurricularBatch::COURSE => array_map('strval', range(1, 21))])
        );
    }
}
