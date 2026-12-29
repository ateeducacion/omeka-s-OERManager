<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Stats;

use OERManager\Service\Stats\IssueBreakdown;
use PHPUnit\Framework\TestCase;

/** TASK-115: how many REA have each integrity warning, and which ones stop a publication. */
final class IssueBreakdownTest extends TestCase
{
    /** @return array{severity:string, code:string, field:string, message:string} */
    private static function issue(string $code, string $field, string $message = 'message'): array
    {
        return ['severity' => 'warning', 'code' => $code, 'field' => $field, 'message' => $message];
    }

    public function testCountsReaByReasonWhatBlocksFirst(): void
    {
        $course = self::issue('missing_alignment', 'lrmi:educationalLevel');
        $licence = self::issue('missing_license', 'dcterms:license');
        $rows = (new IssueBreakdown())->build([
            [$course, $licence],
            [$course],
            [self::issue('missing_required', 'lrmi:learningResourceType'), $course],
            [],
        ]);
        $this->assertSame([
            ['label' => 'Sin licencia', 'blocks' => true, 'count' => 1],
            ['label' => 'Sin tipo de recurso', 'blocks' => true, 'count' => 1],
            ['label' => 'Sin curso', 'blocks' => false, 'count' => 3],
        ], $rows);
    }

    public function testAReaWithTheSameWarningTwiceCountsOnce(): void
    {
        $literal = self::issue('literal_in_link_property', 'schema:about');
        $rows = (new IssueBreakdown())->build([[$literal, $literal]]);
        $this->assertSame([['label' => 'Materia escrita como texto, sin enlazar', 'blocks' => false, 'count' => 1]], $rows);
    }

    public function testRetiredTermsAreOneReasonWhateverTheTerm(): void
    {
        $rows = (new IssueBreakdown())->build([
            [self::issue('retired_term', 'schema:about', '«A»')],
            [self::issue('retired_term', 'lrmi:teaches', '«B»')],
        ]);
        $this->assertSame([2], array_column($rows, 'count'));
    }

    public function testAnotherRequiredFieldIsNamedAndAnUnknownWarningKeepsItsMessage(): void
    {
        $rows = (new IssueBreakdown())->build([[
            self::issue('missing_required', 'dcterms:audience'),
            self::issue('something_new', 'x:y', 'Aviso nuevo.'),
        ]]);
        $this->assertSame(['Sin el campo obligatorio dcterms:audience', 'Aviso nuevo.'], array_column($rows, 'label'));
    }
}
