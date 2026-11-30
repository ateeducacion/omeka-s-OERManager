<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Wizard;

use OERManager\Service\Wizard\DeclaredAnchoring;
use PHPUnit\Framework\TestCase;

/**
 * TASK-080: the anchoring a `.elpx` declares in its `lomloe` iDevice, resolved
 * against the catalogue's curriculum, in the shape of the wizard's step ③.
 */
final class DeclaredAnchoringTest extends TestCase
{
    private const DECLARED = [
        'stage' => 'Educación Primaria',
        'courses' => ['4º Primaria'],
        'subjects' => [['course' => '4º Primaria', 'name' => 'Matemáticas']],
        'knowledge' => ['PMAT04SBI.1'],
        'criteria' => ['PMAT04CE1.1', 'XX99CE1.1'],
    ];

    /** id => [title, edges] of a tiny curriculum: stage 1, course 10, course subject 20, leaves 30 and 40. */
    private const TERMS = [
        1 => ['title' => 'Educación Primaria', 'cur:etapa' => 0, 'cur:curso' => 0, 'cur:materiaCurso' => 0],
        10 => ['title' => '4º Primaria', 'cur:etapa' => 1, 'cur:curso' => 0, 'cur:materiaCurso' => 0],
        20 => ['title' => 'Matemáticas · 4º Primaria', 'cur:etapa' => 1, 'cur:curso' => 10, 'cur:materiaCurso' => 0],
        30 => ['title' => 'Números naturales', 'cur:etapa' => 1, 'cur:curso' => 10, 'cur:materiaCurso' => 20],
        40 => ['title' => 'Resolver problemas', 'cur:etapa' => 1, 'cur:curso' => 10, 'cur:materiaCurso' => 20],
    ];

    private static function anchoring(?array $declared, ?array $resolved = null, ?\Throwable $fails = null): DeclaredAnchoring
    {
        return new DeclaredAnchoring(
            static fn (string $path): ?array => $declared,
            static function (array $declared) use ($resolved, $fails): array {
                if (null !== $fails) {
                    throw $fails;
                }
                return $resolved ?? [];
            },
            static fn (int $id): ?array => self::TERMS[$id] ?? null
        );
    }

    private static function resolved(array $overrides = []): array
    {
        return $overrides + [
            'lrmi:educationalLevel' => [10],
            'schema:about' => [20],
            'lrmi:teaches' => [30],
            'lrmi:assesses' => [40],
            'unresolved' => [['kind' => 'criterion', 'value' => 'XX99CE1.1', 'reason' => 'not_found']],
        ];
    }

    public function testResolvesTheDeclarationIntoTheWizardShape(): void
    {
        $out = self::anchoring(self::DECLARED, self::resolved())->fromFile('/tmp/x.elpx');

        self::assertSame(['id' => 1, 'title' => 'Educación Primaria'], $out['stage']);
        self::assertSame([['id' => 10, 'title' => '4º Primaria']], $out['courses']);
        self::assertSame([['id' => 20, 'title' => 'Matemáticas · 4º Primaria', 'parentTitle' => '4º Primaria']], $out['subjects']);
        self::assertSame([['id' => 30, 'title' => 'Números naturales', 'subject' => 20]], $out['teaches']);
        self::assertSame([['id' => 40, 'title' => 'Resolver problemas', 'subject' => 20]], $out['assesses']);
        self::assertSame(1, $out['unresolved']);
    }

    public function testNoDeclarationMeansNoSuggestion(): void
    {
        self::assertNull(self::anchoring(null, self::resolved())->fromFile('/tmp/x.pdf'));
    }

    public function testADeclarationNothingOfWhichResolvesStillSaysSo(): void
    {
        $out = self::anchoring(self::DECLARED, [
            'lrmi:educationalLevel' => [], 'schema:about' => [], 'lrmi:teaches' => [], 'lrmi:assesses' => [],
            'unresolved' => array_fill(0, 4, ['kind' => 'criterion', 'value' => 'x', 'reason' => 'not_found']),
        ])->fromFile('/tmp/x.elpx');

        self::assertNull($out['stage']);
        self::assertSame([], $out['courses']);
        self::assertSame([], $out['teaches']);
        self::assertSame(4, $out['unresolved']);
    }

    public function testTermsTheUserCannotReadAreLeftOut(): void
    {
        $out = self::anchoring(self::DECLARED, self::resolved(['lrmi:teaches' => [30, 999]]))->fromFile('/tmp/x.elpx');

        self::assertSame([30], array_column($out['teaches'], 'id'));
    }

    public function testALeafWithoutCourseSubjectKeepsANullSubject(): void
    {
        $out = self::anchoring(self::DECLARED, self::resolved(['lrmi:teaches' => [1]]))->fromFile('/tmp/x.elpx');

        self::assertSame([['id' => 1, 'title' => 'Educación Primaria', 'subject' => null]], $out['teaches']);
    }

    public function testAFailingResolutionNeverBreaksTheUpload(): void
    {
        self::assertNull(self::anchoring(self::DECLARED, null, new \RuntimeException('api down'))->fromFile('/tmp/x.elpx'));
    }
}
