<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Axis;

use OERManager\Service\Axis\AxisSubjects;
use PHPUnit\Framework\TestCase;

/** TASK-086, ADR-0036: which subjects each axis groups. */
final class AxisSubjectsTest extends TestCase
{
    private const SUBJECTS = [
        1 => ['title' => 'Biología (Bachillerato)', 'identifiers' => ['materia:BIO']],
        2 => ['title' => 'Lengua Extranjera II (Inglés) (Bachillerato)', 'identifiers' => ['materia:ING']],
        3 => ['title' => 'Física y Química (ESO)', 'identifiers' => ['materia:FYQ']],
        4 => ['title' => 'Religión (ESO)', 'identifiers' => ['materia:REL']],
    ];

    public function testASubjectIsFoundWithoutItsStageLanguageOrYear(): void
    {
        $plan = AxisSubjects::plan(self::SUBJECTS, ['themes' => [
            ['id' => 't:ciencias', 'subjects' => ['biología', 'Física y Química']],
            ['id' => 't:lenguas', 'subjects' => ['Lengua Extranjera']],
            ['id' => 't:transversal'],
        ]]);
        $this->assertSame(['t:ciencias' => [1, 3], 't:lenguas' => [2], 't:transversal' => []], $plan['links']);
        $this->assertSame(['Religión (ESO)'], $plan['without']);
        $this->assertSame([], $plan['unmatched']);
    }

    public function testASubjectMayBelongToTwoAxes(): void
    {
        $plan = AxisSubjects::plan(self::SUBJECTS, ['themes' => [
            ['id' => 'a', 'subjects' => ['Biología']], ['id' => 'b', 'subjects' => ['Biología', 'Biología']],
        ]]);
        $this->assertSame(['a' => [1], 'b' => [1]], $plan['links']);
    }

    /** The most specific name wins, and the identifier wins over any name. */
    public function testTheMostSpecificEntryWins(): void
    {
        $themes = [
            ['id' => 'general', 'subjects' => ['Lengua Extranjera', 'Biología']],
            ['id' => 'ingles', 'subjects' => ['Lengua Extranjera II (Inglés)']],
            ['id' => 'codigo', 'subjects' => ['materia:BIO']],
        ];
        $plan = AxisSubjects::plan(self::SUBJECTS, ['themes' => $themes]);
        $this->assertSame(['general' => [], 'ingles' => [2], 'codigo' => [1]], $plan['links']);
    }

    public function testAnEntryThatNamesNoSubjectIsReported(): void
    {
        $plan = AxisSubjects::plan(self::SUBJECTS, ['themes' => [
            ['id' => 'a', 'subjects' => ['Biolojía', 'materia:XXX', 'Biología', 7]],
        ]]);
        $this->assertSame(['Biolojía', 'materia:XXX'], $plan['unmatched']);
        $this->assertSame(['a' => [1]], $plan['links']);
    }
}
