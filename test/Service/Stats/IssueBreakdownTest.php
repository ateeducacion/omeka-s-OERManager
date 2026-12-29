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
            ['key' => 'missing_license|dcterms:license', 'label' => 'Sin licencia', 'blocks' => true,
                'filter' => ['missing' => ['licence']], 'count' => 1],
            ['key' => 'missing_required|lrmi:learningResourceType', 'label' => 'Sin tipo de recurso', 'blocks' => true,
                'filter' => ['missing' => ['resource_type']], 'count' => 1],
            ['key' => 'missing_alignment|lrmi:educationalLevel', 'label' => 'Sin curso', 'blocks' => false,
                'filter' => ['missing' => ['course']], 'count' => 3],
        ], $rows);
    }

    public function testAReaWithTheSameWarningTwiceCountsOnce(): void
    {
        $literal = self::issue('literal_in_link_property', 'schema:about');
        $rows = (new IssueBreakdown())->build([[$literal, $literal]]);
        $this->assertSame(['Materia escrita como texto, sin enlazar'], array_column($rows, 'label'));
        $this->assertSame([1], array_column($rows, 'count'));
        // The list has no filter for this one: no link rather than a wrong one.
        $this->assertNull($rows[0]['filter']);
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
