<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\LinkAxesCommand;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\CurriculumSearch;
use OERManager\Test\Support\CliHarness;
use Omeka\Api\Manager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Api\Representation\ValueRepresentation;
use Omeka\Api\Response;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** TASK-086: oer:link-axes. */
final class LinkAxesCommandTest extends TestCase
{
    private string $file;
    /** @var array<int,list<int>> axis => linked subjects */
    private array $stored = [101 => [1], 102 => []];
    /** @var list<array<int,mixed>> arguments of every write */
    private array $writes = [];
    /** @var array<string,mixed> */
    private array $settings = [CurriculumSearch::AXIS_SETTING => 60, CurriculumTerms::SCHEME_SETTING => 5];

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'oer_link_');
        $this->map([['id' => 't:a', 'subjects' => ['Biología', 'Física']], ['id' => 't:b', 'subjects' => ['Nada']]]);
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private function map(array $themes): void
    {
        file_put_contents($this->file, json_encode(['themes' => $themes]));
    }

    /** @param list<int> $links */
    private function item(int $id, string $title, string $identifier, array $links = []): ItemRepresentation
    {
        $literal = $this->createMock(ValueRepresentation::class);
        $literal->method('__toString')->willReturn($identifier);
        $refs = array_map(function (int $link): ValueRepresentation {
            $value = $this->createMock(ValueRepresentation::class);
            $value->method('valueResource')->willReturn($this->item($link, 'x', 'x'));
            return $value;
        }, $links);
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('id')->willReturn($id);
        $item->method('displayTitle')->willReturn($title);
        $item->method('value')->willReturnCallback(fn (string $term, array $options = []) => match ($term) {
            'dcterms:identifier' => ($options['all'] ?? false) ? [$literal] : $literal,
            CurriculumSearch::AXIS_SUBJECT_TERM => $refs,
            default => ($options['all'] ?? false) ? [] : null,
        });
        return $item;
    }

    private function cli(): CliHarness
    {
        $term = new class {
            public function id(): int
            {
                return 9;
            }
        };
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(fn (string $resource, array $query) => new Response(match (true) {
            'items' !== $resource => [$term],
            isset($query['resource_class_id']) => [$this->item(1, 'Biología (ESO)', 'materia:BIO'),
                $this->item(2, 'Física (ESO)', 'materia:FIS'), $this->item(3, 'Latín (ESO)', 'materia:LAT')],
            '60' === $query['property'][0]['text'] => [$this->item(101, 'A', 't:a', $this->stored[101]),
                $this->item(102, 'B', 't:b', $this->stored[102])],
            default => [],
        }));
        $api->method('update')->willReturnCallback(function (...$arguments): Response {
            $this->writes[] = $arguments;
            return new Response(null);
        });
        $settings = $this->createMock(Settings::class);
        $settings->method('get')->willReturnCallback(fn (string $name) => $this->settings[$name] ?? null);
        return new CliHarness(['Omeka\\ApiManager' => $api, 'Omeka\\Settings' => $settings]);
    }

    public function testItOnlyReportsUnlessToldToWrite(): void
    {
        $cli = $this->cli();
        $this->assertSame(0, $cli->run(new LinkAxesCommand(), ['source' => $this->file]));
        $this->assertSame([], $this->writes);
        $this->assertSame([[101, 1, 1, 'Física (ESO)'], [102, 0, 0, '']], array_map(
            static fn (array $row): array => [$row['axis'], $row['linked'], $row['added'], $row['subjects']],
            json_decode($cli->stdout, true)
        ));
        $messages = implode(' ', array_column($cli->messages, 1));
        $this->assertStringContainsString('name no current subject: Nada.', $messages);
        $this->assertStringContainsString('without an axis: Latín (ESO).', $messages);
        $this->assertStringContainsString('Simulation, nothing written: 1 links added', $messages);
    }

    /** Only the missing link, appended: whatever the axis already has stays. */
    public function testItAddsOnlyTheMissingLinks(): void
    {
        $this->cli()->run(new LinkAxesCommand(), ['source' => $this->file, 'write' => true]);
        $this->assertSame([['items', 101, ['skos:relatedMatch' => [
            ['type' => 'resource:item', 'property_id' => 9, 'value_resource_id' => 2],
        ]], [], ['isPartial' => true, 'collectionAction' => 'append']]], $this->writes);

        $this->stored[101] = [1, 2];
        $this->writes = [];
        $this->cli()->run(new LinkAxesCommand(), ['source' => $this->file, 'write' => true]);
        $this->assertSame([], $this->writes, 'a second run writes nothing');
    }

    /** @return array<string,array{array<string,mixed>,array<string,mixed>,string}> */
    public static function refusals(): array
    {
        return [
            'an axis outside the set' => [['t:zzz'], [], 't:zzz'],
            'another set' => [['t:a'], ['set' => '61'], 'not in the set 61'],
            'a set that is not an id' => [['t:a'], ['set' => 'x'], 'Axes set'],
            'no themes' => [[], [], 'with themes'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testItWritesNothingWhenTheFileOrTheSetIsWrong(array $ids, array $input, string $message): void
    {
        $this->map(array_map(static fn (string $id): array => ['id' => $id, 'subjects' => ['Física']], $ids));
        try {
            $this->cli()->run(new LinkAxesCommand(), $input + ['source' => $this->file, 'write' => true]);
            $this->fail('It must refuse.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame([], $this->writes);
    }

    public function testItNeedsTheCurriculum(): void
    {
        unset($this->settings[CurriculumTerms::SCHEME_SETTING]);
        $this->expectExceptionMessage('curriculum item set');
        $this->cli()->run(new LinkAxesCommand(), ['source' => $this->file]);
    }
}
