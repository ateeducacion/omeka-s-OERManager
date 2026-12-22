<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Curriculum;

use OERManager\Service\Curriculum\CurModel;
use OERManager\Test\Support\RepresentationFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TASK-064 slice 1: the `cur:` model of ADR-0022 as pure data and readers.
 */
final class CurModelTest extends TestCase
{
    use RepresentationFactory;

    public static function dimensions(): array
    {
        return [
            ['lrmi:educationalLevel', 'cur:Curso'],
            ['schema:about', 'cur:MateriaCurso'],
            ['lrmi:teaches', 'cur:SaberBasico'],
            ['lrmi:assesses', 'cur:CriterioEvaluacion'],
        ];
    }

    #[DataProvider('dimensions')]
    public function testEveryRecatalogDimensionHasItsClass(string $dimension, string $class): void
    {
        $this->assertSame($class, CurModel::classOf($dimension));
        $this->assertContains($dimension, CurModel::dimensions());
    }

    public function testUnknownDimensionsHaveNoClassScopeOrQualifier(): void
    {
        $this->assertNull(CurModel::classOf('dcterms:relation'));
        $this->assertSame([], CurModel::scopeEdges('dcterms:relation'));
        $this->assertNull(CurModel::scopeFor('dcterms:relation', ['etapa' => 1]));
        $this->assertNull(CurModel::parentEdge('dcterms:relation'));
        $this->assertSame([], CurModel::qualifierEdges('dcterms:relation'));
    }

    public function testScopeEdgesFollowTheOwnerCascade(): void
    {
        $this->assertSame(['etapa' => 'cur:etapa'], CurModel::scopeEdges('lrmi:educationalLevel'));
        $this->assertSame(['level' => 'cur:curso', 'etapa' => 'cur:etapa'], CurModel::scopeEdges('schema:about'));
        $leaf = ['about' => 'cur:materiaCurso', 'level' => 'cur:curso', 'etapa' => 'cur:etapa'];
        $this->assertSame($leaf, CurModel::scopeEdges('lrmi:teaches'));
        $this->assertSame($leaf, CurModel::scopeEdges('lrmi:assesses'));
        $this->assertSame('cur:etapa', CurModel::parentEdge('lrmi:educationalLevel'));
        $this->assertSame('cur:curso', CurModel::parentEdge('schema:about'));
        $this->assertSame('cur:materiaCurso', CurModel::parentEdge('lrmi:teaches'));
    }

    public function testScopeForPicksTheClosestChosenAncestorAndKeepsEveryId(): void
    {
        $context = ['etapa' => '3', 'level' => ['5', '6', '5'], 'about' => ''];
        $this->assertSame(['cur:curso', [5, 6]], CurModel::scopeFor('lrmi:teaches', $context));
        $this->assertSame(['cur:materiaCurso', [9]], CurModel::scopeFor('lrmi:teaches', ['about' => 9] + $context));
        $this->assertSame(['cur:etapa', [3]], CurModel::scopeFor('lrmi:educationalLevel', $context));
        $this->assertNull(CurModel::scopeFor('lrmi:educationalLevel', ['level' => 5]));
        $this->assertNull(CurModel::scopeFor('schema:about', []));
    }

    public function testLeavesAreQualifiedByTheirCourseSubjectOnly(): void
    {
        $this->assertSame([], CurModel::qualifierEdges('lrmi:educationalLevel'));
        $this->assertSame([], CurModel::qualifierEdges('schema:about'));
        $this->assertSame(['cur:materiaCurso'], CurModel::qualifierEdges('lrmi:teaches'));
        $this->assertSame(['cur:materiaCurso'], CurModel::qualifierEdges('lrmi:assesses'));
        $this->assertSame('cur:curso', CurModel::COURSE_EDGE);
    }

    public function testTermsQueryIsBoundedToCurrentTermsOfOneClassInTheScheme(): void
    {
        $this->assertSame([
            'item_set_id' => 46259,
            'resource_class_id' => 4764,
            'property' => [
                ['property' => 'skos:changeNote', 'type' => 'nex'],
            ],
            'sort_by' => 'title',
            'sort_order' => 'asc',
            'page' => 1,
            'per_page' => 25,
        ], CurModel::termsQuery(46259, 4764));
    }

    public function testTermsQueryFiltersByPrefLabelAndPaginates(): void
    {
        $query = CurModel::termsQuery(1, 2, '  geometría ', 10, 3);
        $this->assertSame(
            ['property' => 'skos:prefLabel', 'type' => 'in', 'text' => 'geometría', 'joiner' => 'and'],
            $query['property'][1]
        );
        $this->assertSame(3, $query['page']);
        $this->assertSame(10, $query['per_page']);
        $this->assertSame(1, CurModel::termsQuery(1, 2, '', 0, 0)['per_page']);
        $this->assertSame(1, CurModel::termsQuery(1, 2, '', 0, 0)['page']);
    }

    public function testScopeRowsAreScalarAndAppended(): void
    {
        $base = CurModel::termsQuery(1, 2);
        $scoped = CurModel::withResource($base, 'cur:curso', 7);
        $this->assertSame(
            ['property' => 'cur:curso', 'type' => 'res', 'text' => '7', 'joiner' => 'and'],
            end($scoped['property'])
        );
        $named = CurModel::withLabel($scoped, 'cur:materia', ' Matemáticas (ESO) ');
        $this->assertSame(
            ['property' => 'cur:materia', 'type' => 'eq', 'text' => 'Matemáticas (ESO)', 'joiner' => 'and'],
            end($named['property'])
        );
        $this->assertCount(3, $named['property']);
    }

    /** TASK-064 slice 6: a declared code or label is one current term of one class, by exact value. */
    public function testExactQueryLooksUpOneCurrentTermByALiteral(): void
    {
        $query = CurModel::exactQuery(46259, 4769, 'skos:notation', ' SMAT01CE1.1 ');
        $base = CurModel::termsQuery(46259, 4769, '', 2);
        $this->assertSame($base['item_set_id'], $query['item_set_id']);
        $this->assertSame($base['resource_class_id'], $query['resource_class_id']);
        $this->assertSame(['property' => 'skos:changeNote', 'type' => 'nex'], $query['property'][0]);
        $this->assertSame(
            ['property' => 'skos:notation', 'type' => 'eq', 'text' => 'SMAT01CE1.1', 'joiner' => 'and'],
            $query['property'][1]
        );
        $this->assertCount(2, $query['property']);
        // Two rows are enough to tell a unique match from an ambiguous one.
        $this->assertSame([1, 2], [$query['page'], $query['per_page']]);
    }

    public function testCourseSubjectLabelIsSubjectThenCourse(): void
    {
        $this->assertSame('Matemáticas · 4º Primaria', CurModel::courseSubjectLabel(' Matemáticas ', ' 4º Primaria'));
        $this->assertSame(
            'Matemáticas',
            CurModel::courseSubjectName(CurModel::courseSubjectLabel('Matemáticas', '1º ESO'), '1º ESO')
        );
    }

    public function testLookupQueriesForSchemeRetiredSetAndClass(): void
    {
        $this->assertSame([
            'property' => [['property' => 'dcterms:identifier', 'type' => 'ew', 'text' => '/id/curriculo']],
            'page' => 1,
            'per_page' => 10,
        ], CurModel::schemeQuery());
        $this->assertSame([
            'property' => [[
                'property' => 'dcterms:identifier',
                'type' => 'eq',
                'text' => 'https://example.org/id/curriculo/retirados',
            ]],
            'page' => 1,
            'per_page' => 1,
        ], CurModel::retiredSetQuery('https://example.org/id/curriculo'));
        $this->assertSame(['term' => 'cur:Curso'], CurModel::classQuery('cur:Curso'));
    }

    public function testCourseSubjectNameDropsTheCourseSuffixOnly(): void
    {
        $this->assertSame('Matemáticas', CurModel::courseSubjectName('Matemáticas · 1º ESO', '1º ESO'));
        $this->assertSame('Matemáticas · 1º ESO', CurModel::courseSubjectName('Matemáticas · 1º ESO', ''));
        $this->assertSame('Matemáticas · 2º ESO', CurModel::courseSubjectName('Matemáticas · 2º ESO', '1º ESO'));
        $this->assertSame('Matemáticas', CurModel::courseSubjectName(' Matemáticas ', '1º ESO'));
        $this->assertSame('· 1º ESO', CurModel::courseSubjectName(' · 1º ESO', '1º ESO'));
    }

    public function testRetiredMembersQueryListsTheWholeRetiredSet(): void
    {
        // No page: the caller asks for ids only (returnScalar), so the whole
        // set is one scalar query, not a page of representations.
        $this->assertSame(['item_set_id' => 46260], CurModel::retiredMembersQuery(46260));
    }

    public function testSchemeUriIsTheIdentifierUriEndingInCurriculo(): void
    {
        $set = $this->item(46259, 'Currículo', ['dcterms:identifier' => [
            $this->value('cur', null, 'literal'),
            $this->value('', null, 'uri', 'https://example.org/id/curriculo/retirados'),
            $this->value('', null, 'uri', 'https://example.org/id/curriculo'),
        ]]);
        $this->assertSame('https://example.org/id/curriculo', CurModel::schemeUri($set));
        $this->assertTrue(CurModel::isSchemeUri('https://x/id/curriculo'));
        $this->assertFalse(CurModel::isSchemeUri('https://x/id/curriculo/retirados'));
        $this->assertSame('', CurModel::schemeUri($this->item(1)));
    }

    public function testLiteralReadersPreferSkosAndFallBackToTheTitle(): void
    {
        $item = $this->item(1, 'Display', [
            'skos:prefLabel' => [$this->value('', null, 'uri'), $this->value(' SMAT01CE1.1 · Interpretar… ')],
            'skos:notation' => [$this->value('SMAT01CE1.1')],
            'skos:definition' => [$this->value('Interpretar problemas')],
        ]);
        $this->assertSame('SMAT01CE1.1 · Interpretar…', CurModel::label($item));
        $this->assertSame('SMAT01CE1.1', CurModel::notation($item));
        $this->assertSame('Interpretar problemas', CurModel::definition($item));
        $bare = $this->item(2, ' Bare ');
        $this->assertSame('Bare', CurModel::label($bare));
        $this->assertSame('', CurModel::notation($bare));
        $this->assertSame('', CurModel::definition($bare));
    }

    public function testRetirementAndReplacement(): void
    {
        $successor = $this->item(8, 'New');
        $retired = $this->item(1, 'Old', [
            'skos:changeNote' => [$this->value('Retirado en la versión 1.2.0')],
            'dcterms:isReplacedBy' => [$this->value(), $this->value('', $successor, 'resource:item')],
        ]);
        $this->assertTrue(CurModel::isRetired($retired));
        $this->assertSame([8], CurModel::replacedBy($retired));
        $this->assertFalse(CurModel::isRetired($this->item(2)));
        $this->assertSame([], CurModel::replacedBy($this->item(2)));
    }

    public function testRefsReadResourceEdges(): void
    {
        $course = $this->item(5, '1º ESO');
        $other = $this->item(6, '2º ESO');
        $item = $this->item(1, 'Materia', ['cur:curso' => [
            $this->value('literal'),
            $this->value('', $course, 'resource:item'),
            $this->value('', $other, 'resource:item'),
        ]]);
        $this->assertSame(['id' => 5, 'title' => '1º ESO'], CurModel::ref($item, 'cur:curso'));
        $this->assertSame(
            [['id' => 5, 'title' => '1º ESO'], ['id' => 6, 'title' => '2º ESO']],
            CurModel::refs($item, 'cur:curso')
        );
        $this->assertSame(['id' => 0, 'title' => ''], CurModel::ref($item, 'cur:etapa'));
        $this->assertSame($course, CurModel::target($item, 'cur:curso'));
        $this->assertNull(CurModel::target($item, 'cur:etapa'));
    }

    public function testRefIdReadsOnlyTheTargetId(): void
    {
        $block = $this->item(30, 'Bloque');
        $item = $this->item(1, 'Saber', ['skos:broader' => [$this->value('', $block, 'resource:item')]]);
        $this->assertSame(30, CurModel::refId($item, 'skos:broader'));
        $this->assertSame(0, CurModel::refId($item, 'cur:bloqueCompetencial'));
    }

    public function testTreeShapesForKnowledgeAndCriteria(): void
    {
        $this->assertSame(['lrmi:teaches', 'lrmi:assesses'], CurModel::treeDimensions());
        $this->assertSame(
            ['block' => 'cur:BloqueSaberes', 'leaf' => 'cur:SaberBasico', 'parent' => 'skos:broader'],
            CurModel::treeShape('lrmi:teaches')
        );
        $this->assertSame(
            ['block' => 'cur:BloqueCompetencial', 'leaf' => 'cur:CriterioEvaluacion', 'parent' => 'cur:bloqueCompetencial'],
            CurModel::treeShape('lrmi:assesses')
        );
        $this->assertNull(CurModel::treeShape('schema:about'));
    }

    public function testCourseSubjectQueryIsATermsQueryScopedByTheCourseSubject(): void
    {
        $this->assertSame(
            CurModel::withResource(CurModel::termsQuery(46259, 4771, '', 200, 2), 'cur:materiaCurso', 123),
            CurModel::courseSubjectQuery(46259, 4771, 123, 200, 2)
        );
        $query = CurModel::courseSubjectQuery(1, 2, 3, 50);
        $this->assertSame(1, $query['page']);
        $this->assertSame(50, $query['per_page']);
        $this->assertSame(['property' => 'skos:changeNote', 'type' => 'nex'], $query['property'][0]);
    }

    public function testClassTermIsEmptyWithoutClass(): void
    {
        $this->assertSame('', CurModel::classTerm($this->item(1)));
        $this->assertSame('cur:Curso', CurModel::classTerm($this->curItem(1, 'cur:Curso')));
    }

    public function testCriterionBlockIsItsCompetenceBlock(): void
    {
        $block = $this->curItem(30, 'cur:BloqueCompetencial', 'Matemáticas · 1º ESO · bloque competencial C1');
        $criterion = $this->curItem(1, 'cur:CriterioEvaluacion', 'SMAT01CE1.1', [
            'cur:bloqueCompetencial' => [$this->value('', $block, 'resource:item')],
        ]);
        $this->assertSame('Matemáticas · 1º ESO · bloque competencial C1', CurModel::block($criterion));
    }

    public function testKnowledgeBlockIsItsKnowledgeBlockAtAnyDepth(): void
    {
        $block = $this->curItem(40, 'cur:BloqueSaberes', 'SMAT01SBI · I. Sentido numérico');
        $parent = $this->curItem(41, 'cur:SaberBasico', 'SMAT01SBI.1', [
            'skos:broader' => [$this->value('', $block, 'resource:item')],
        ]);
        $leaf = $this->curItem(42, 'cur:SaberBasico', 'SMAT01SBI.1.1', [
            'skos:broader' => [$this->value('', $parent, 'resource:item')],
        ]);
        $this->assertSame('SMAT01SBI · I. Sentido numérico', CurModel::block($leaf));
        $this->assertSame('SMAT01SBI · I. Sentido numérico', CurModel::block($parent));
    }

    public function testBlockIsEmptyForOtherClassesAndBrokenChains(): void
    {
        $this->assertSame('', CurModel::block($this->curItem(1, 'cur:Curso', '1º ESO')));
        $orphan = $this->curItem(2, 'cur:SaberBasico', 'X');
        $this->assertSame('', CurModel::block($orphan));
        // A loop in skos:broader must not hang the reader.
        $loop = $this->curItem(3, 'cur:SaberBasico', 'Loop');
        $self = $this->curItem(4, 'cur:SaberBasico', 'Self', [
            'skos:broader' => [$this->value('', $loop, 'resource:item')],
        ]);
        $deep = $self;
        for ($i = 0; $i < 10; $i++) {
            $deep = $this->curItem(100 + $i, 'cur:SaberBasico', 'D' . $i, [
                'skos:broader' => [$this->value('', $deep, 'resource:item')],
            ]);
        }
        $this->assertSame('', CurModel::block($deep));
    }

    /** TASK-090: a criteria block reads as the competence it groups. */
    public function testBlockDescriptionPrefersTheGroupedCompetence(): void
    {
        $competence = $this->curItem(9, 'cur:CompetenciaEspecifica', 'C1', [
            'skos:definition' => [$this->value('Generar ideas de proyecto')],
        ]);
        $block = $this->curItem(8, 'cur:BloqueCompetencial', 'BC1', [
            'cur:agrupa' => [$this->value('', $competence, 'resource:item')],
            'skos:scopeNote' => [$this->value('Con este bloque se comprobará…')],
        ]);
        $this->assertSame('Generar ideas de proyecto', CurModel::blockDescription($block));
    }

    public function testBlockDescriptionFallsBackToDefinitionThenScopeNote(): void
    {
        $emptyCompetence = $this->curItem(9, 'cur:CompetenciaEspecifica', 'C1', []);
        $withDefinition = $this->curItem(8, 'cur:BloqueCompetencial', 'BC1', [
            'cur:agrupa' => [$this->value('', $emptyCompetence, 'resource:item')],
            'skos:definition' => [$this->value('Definición del bloque')],
            'skos:scopeNote' => [$this->value('Nota de alcance')],
        ]);
        $this->assertSame('Definición del bloque', CurModel::blockDescription($withDefinition));

        $onlyScope = $this->curItem(7, 'cur:BloqueCompetencial', 'BC2', [
            'skos:scopeNote' => [$this->value('Nota de alcance')],
        ]);
        $this->assertSame('Nota de alcance', CurModel::blockDescription($onlyScope));
        $this->assertSame('', CurModel::blockDescription($this->curItem(6, 'cur:BloqueCompetencial', 'BC3', [])));
    }

    /** Final review of 2a, I2: 59 real blocks group two competences; both are shown. */
    public function testBlockDescriptionJoinsEveryGroupedCompetence(): void
    {
        $first = $this->curItem(9, 'cur:CompetenciaEspecifica', 'C1', ['skos:definition' => [$this->value('Primera')]]);
        $second = $this->curItem(10, 'cur:CompetenciaEspecifica', 'C2', ['skos:definition' => [$this->value('Segunda')]]);
        $block = $this->curItem(8, 'cur:BloqueCompetencial', 'BC1', [
            'cur:agrupa' => [$this->value('', $first, 'resource:item'), $this->value('', $second, 'resource:item')],
        ]);
        $this->assertSame("Primera\nSegunda", CurModel::blockDescription($block));
    }

    /** Decision 2026-12-16: the REA's subjects and courses as the classifier's starting point. */
    public function testAnchorHintResolvesSubjectsAndCourses(): void
    {
        $stage = $this->curItem(1, 'cur:Etapa', 'Primaria');
        $course5 = $this->curItem(15, 'cur:Curso', '5º Primaria', ['cur:etapa' => [$this->value('', $stage, 'resource:item')]]);
        $course6 = $this->curItem(16, 'cur:Curso', '6º Primaria', ['cur:etapa' => [$this->value('', $stage, 'resource:item')]]);
        $materia = $this->curItem(40, 'cur:Materia', 'Conocimiento del Medio (Primaria)', [
            'skos:prefLabel' => [$this->value('Conocimiento del Medio (Primaria)')],
        ]);
        $subject = $this->curItem(151, 'cur:MateriaCurso', 'Medio · 5º Primaria', [
            'cur:etapa' => [$this->value('', $stage, 'resource:item')],
            'cur:curso' => [$this->value('', $course5, 'resource:item')],
            'cur:materia' => [$this->value('', $materia, 'resource:item')],
        ]);
        $notACourse = $this->curItem(99, 'cur:Materia', 'X', []);

        $this->assertSame(
            ['etapaIds' => [1], 'subjectNames' => ['Conocimiento del Medio (Primaria)'], 'courseIds' => [15]],
            CurModel::anchorHint([$subject], [$course5, $course6, $notACourse])
        );
        $this->assertSame(
            ['etapaIds' => [1], 'subjectNames' => [], 'courseIds' => [15, 16]],
            CurModel::anchorHint([], [$course5, $course6, $notACourse])
        );
        $this->assertSame(['etapaIds' => [], 'subjectNames' => [], 'courseIds' => []], CurModel::anchorHint([$notACourse], []));
    }
}
