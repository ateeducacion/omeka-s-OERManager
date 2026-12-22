<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Ai;

use OERManager\Service\Ai\AiCataloguer;
use OERManager\Service\Ai\ContextDistiller;
use OERManager\Service\Ai\CurriculumTermResolver;
use OERManager\Service\Ai\PromptBuilder;
use OERManager\Service\Ai\ProposeRunner;
use OERManager\Service\Content\ContentExtractor;
use OERManager\Service\Content\MediaSourceInterface;
use OERManager\Service\Content\MediaVisionExtractor;
use OERManager\Service\CurriculumSearch;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use PHPUnit\Framework\TestCase;

final class ProposeRunnerTest extends TestCase
{
    use RepresentationFactory;

    public function testProposalUsesMetadataAndExistingTargetLabelsWithoutCatalogWrites(): void
    {
        $api = $this->createMock(Manager::class);
        $item = $this->item(1, 'Title', ['dcterms:description' => [$this->value('Description'), $this->value('Title'),
            $this->value(' '), $this->value('', null, 'resource:item')]]);
        $api->method('read')->willReturnCallback(function ($resource, $id) use ($item) {
            if ($id === 99) {
                throw new \RuntimeException('Deleted target');
            }
            return $this->response($id === 1 ? $item : $this->item($id, 'Term'));
        });
        $api->expects($this->never())->method('update');
        $media = $this->createMock(MediaSourceInterface::class);
        $media->expects($this->once())->method('filesFor')->with(1)->willReturn([]);
        $media->expects($this->once())->method('imagesFor')->with(1)->willReturn([]);
        $classifier = new FakeClassifier(['lrmi:teaches' => [2, 99], 'lrmi:assesses' => [99]]);
        $cataloguer = new AiCataloguer(
            new ContentExtractor(),
            new MediaVisionExtractor(new FakeLlmClient(), new PromptBuilder(), false),
            new ContextDistiller(new FakeLlmClient(['Summary']), new PromptBuilder()),
            $classifier,
            new FakeClassifier([])
        );
        $result = (new ProposeRunner($api, $cataloguer, $media))->run(1);
        $this->assertSame(['lrmi:teaches' => [['id' => 2, 'title' => 'Term']]], $result['alignment']);
        $this->assertStringContainsString("Title\nDescription", $classifier->received[0]);
        $this->assertSame([], $result['justifications']);
    }

    /** Final review of TASK-011: a stored proposal is machine data, never text for the LLM. */
    public function testTheStoredProposalIsNotSentToTheLlm(): void
    {
        $api = $this->createMock(Manager::class);
        $stored = \OERManager\Service\Ai\StoredProposal::MARKER . ' {"v":1,"created":"x","alignment":{}}';
        $item = $this->item(1, 'Title', [
            'dcterms:description' => [$this->value('Description')],
            'curation:data' => [$this->value($stored), $this->value('Otro uso')],
        ]);
        $api->method('read')->willReturn($this->response($item));
        $media = $this->createMock(MediaSourceInterface::class);
        $media->method('filesFor')->willReturn([]);
        $media->method('imagesFor')->willReturn([]);
        $classifier = new FakeClassifier([]);
        $cataloguer = new AiCataloguer(
            new ContentExtractor(),
            new MediaVisionExtractor(new FakeLlmClient(), new PromptBuilder(), false),
            new ContextDistiller(new FakeLlmClient(['Summary']), new PromptBuilder()),
            $classifier,
            new FakeClassifier([])
        );
        (new ProposeRunner($api, $cataloguer, $media))->run(1);
        $this->assertStringNotContainsString('OERManager/ai-proposal', $classifier->received[0]);
        $this->assertStringContainsString('Otro uso', $classifier->received[0]);
    }

    /** ADR-0029: the first declaring file is read and resolved; the runner passes it through. */
    public function testADeclaredAnchoringIsReadResolvedAndPassedThrough(): void
    {
        $api = $this->createMock(Manager::class);
        $api->method('read')->willReturnCallback(fn ($resource, $id) => $this->response($this->item($id, 'Term ' . $id)));
        $media = $this->createMock(MediaSourceInterface::class);
        $media->method('filesFor')->willReturn([['path' => '/a.pdf'], ['path' => '/b.elpx'], ['path' => '/c.elpx']]);
        $media->method('imagesFor')->willReturn([]);
        $read = [];
        $reader = static function (string $path) use (&$read): ?array {
            $read[] = $path;
            return '/a.pdf' === $path ? null : ['courses' => ['4º ESO'], 'knowledge' => ['K1']];
        };
        $resolver = static fn (array $declared): array => [
            'lrmi:educationalLevel' => [7], 'schema:about' => [], 'lrmi:teaches' => [30], 'lrmi:assesses' => [],
            'unresolved' => [['kind' => 'criterion', 'value' => 'C9', 'reason' => 'not_found']],
        ];
        $curricular = new FakeClassifier(['lrmi:teaches' => [999]]);
        $cataloguer = new AiCataloguer(
            new ContentExtractor(),
            new MediaVisionExtractor(new FakeLlmClient(), new PromptBuilder(), false),
            new ContextDistiller(new FakeLlmClient(['Summary']), new PromptBuilder()),
            $curricular,
            new FakeClassifier([])
        );
        $result = (new ProposeRunner($api, $cataloguer, $media, $reader, $resolver))->run(1);

        $this->assertSame(['/a.pdf', '/b.elpx'], $read, 'stops at the first declaring file');
        $this->assertSame([], $curricular->received);
        $this->assertSame([['id' => 30, 'title' => 'Term 30']], $result['alignment']['lrmi:teaches']);
        $this->assertSame([['id' => 7, 'title' => 'Term 7']], $result['alignment']['lrmi:educationalLevel']);
        $this->assertSame(
            ['source' => 'package', 'unresolved' => [['kind' => 'criterion', 'value' => 'C9']]],
            $result['declared']
        );
    }

    public function testSuggestionsArePassedThroughAsIds(): void
    {
        $api = $this->createMock(Manager::class);
        $api->method('read')->willReturnCallback(fn ($resource, $id) => $this->response($this->item($id, 'Term ' . $id)));
        $media = $this->createMock(MediaSourceInterface::class);
        $media->method('filesFor')->willReturn([]);
        $media->method('imagesFor')->willReturn([]);
        $cataloguer = new AiCataloguer(
            new ContentExtractor(),
            new MediaVisionExtractor(new FakeLlmClient(), new PromptBuilder(), false),
            new ContextDistiller(new FakeLlmClient(['Summary']), new PromptBuilder()),
            new FakeClassifier(['lrmi:teaches' => [30]], [], ['lrmi:teaches' => [31, 32]]),
            new FakeClassifier([])
        );
        $result = (new ProposeRunner($api, $cataloguer, $media))->run(1);

        $this->assertSame(['lrmi:teaches' => [31, 32]], $result['suggestions']);
    }

    public function testResolverUsesBoundedSearchForEveryDimension(): void
    {
        $search = $this->createMock(CurriculumSearch::class);
        $search->expects($this->once())->method('searchEtapas')->with('', 300)->willReturn([['id' => 1]]);
        $search->expects($this->once())->method('searchAxes')->with('', 300)->willReturn([['id' => 2]]);
        $search->expects($this->once())->method('searchDimension')->with(
            'schema:about',
            '',
            ['level' => 3],
            300
        )->willReturn([['id' => 4]]);
        $search->expects($this->once())->method('searchSubjectFamilies')->with(
            1,
            300
        )->willReturn([['name' => 'Math']]);
        $search->expects($this->once())->method('searchLeaves')->with(
            'lrmi:teaches',
            1,
            'Math',
            300
        )->willReturn([['id' => 5]]);
        $resolver = new CurriculumTermResolver($search);
        $this->assertSame([['id' => 1]], $resolver->listCandidates('etapa'));
        $this->assertSame([['id' => 2]], $resolver->listCandidates('dcterms:relation'));
        $this->assertSame([['id' => 4]], $resolver->listCandidates('schema:about', ['level' => 3]));
        $this->assertSame([['name' => 'Math']], $resolver->listSubjectFamilies(1));
        $this->assertSame([['id' => 5]], $resolver->listLeaves('lrmi:teaches', 1, 'Math'));
    }

    /** Decision 2026-12-16: the REA's own courses and subjects reach the classifier as a hint; the setting turns it off. */
    public function testTheReaOwnCourseAndSubjectReachTheClassifierAsAHint(): void
    {
        foreach ([true => ['courses' => [15], 'subjects' => [151]], false => ['courses' => [], 'subjects' => []]] as $use => $expected) {
            $api = $this->createMock(Manager::class);
            $item = $this->item(1, 'Title', [
                'lrmi:educationalLevel' => [$this->value('', $this->item(15, '5º Primaria'), 'resource:item')],
                'schema:about' => [$this->value('', $this->item(151, 'Medio · 5º Primaria'), 'resource:item')],
            ]);
            $api->method('read')->willReturn($this->response($item));
            $media = $this->createMock(MediaSourceInterface::class);
            $media->method('filesFor')->willReturn([]);
            $media->method('imagesFor')->willReturn([]);
            $classifier = new FakeClassifier([]);
            $cataloguer = new AiCataloguer(
                new ContentExtractor(),
                new MediaVisionExtractor(new FakeLlmClient(), new PromptBuilder(), false),
                new ContextDistiller(new FakeLlmClient(['Summary']), new PromptBuilder()),
                $classifier,
                new FakeClassifier([])
            );
            (new ProposeRunner($api, $cataloguer, $media, null, null, (bool) $use))->run(1);
            $this->assertSame($expected, $classifier->hints[0], $use ? 'on' : 'off');
        }
    }
}
