<?php

declare(strict_types=1);

namespace OERManager\Test\Cli;

use OERManager\Cli\StatsExportCommand;
use OERManager\Service\Curriculum\CurriculumTerms;
use OERManager\Service\IntegrityChecker;
use OERManager\Service\Stats\CatalogSnapshot;
use OERManager\Service\Stats\CompletenessAggregator;
use OERManager\Service\Stats\CsvExport;
use OERManager\Service\Stats\CurriculumOutline;
use OERManager\Service\Stats\DimensionCounter;
use OERManager\Service\Stats\DimensionCrosser;
use OERManager\Service\Stats\DimensionFacts;
use OERManager\Service\Stats\StatsReport;
use OERManager\Test\Support\CliHarness;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The CSV exports of the statistics page (StatsReport), on an empty catalogue. */
final class StatsExportCommandTest extends TestCase
{
    private CliHarness $cli;

    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturn(new Response([], 0));
        $this->cli = new CliHarness([StatsReport::class => new StatsReport(
            new CatalogSnapshot($api),
            new DimensionFacts(),
            new DimensionCounter(),
            new DimensionCrosser(),
            new CompletenessAggregator(),
            new CsvExport(),
            $this->createMock(IntegrityChecker::class),
            new CurriculumOutline($api, $this->createMock(CurriculumTerms::class))
        )]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', array_filter($this->files, 'is_file'));
    }

    /** TASK-116: every file says when, on how many REA and for which period it was computed. */
    private static function note(string $period): string
    {
        return sprintf(
            "\"# NOTA\",\"Calculado el %s con 0 de 0 recursos educativos. Periodo: %s\"\n",
            date('Y-m-d'),
            $period
        );
    }

    public function testExportsEachKindOfCsvToStdout(): void
    {
        $expected = [
            "estado,conteo\nok,0\nwarning,0\nerror,0\n" => ['type' => 'completeness'],
            "Etapa,Curso,Materia,públicos,\"sin publicar\"\n" => ['type' => 'coverage', 'stage' => '3'],
            "Licencia,conteo\n" => ['dimension' => 'licencia', 'year' => '2026'],
            "Curso,Licencia,conteo\n" => ['dimension' => 'etapa', 'cross' => 'licencia'],
        ];
        foreach ($expected as $csv => $input) {
            $this->assertSame(0, $this->cli->run(new StatsExportCommand(), $input));
            $csv .= self::note($input['year'] ?? 'todos los años');
            $this->assertSame($csv, $this->cli->stdout, json_encode($input));
            $this->assertSame([], $this->cli->messages);
        }
    }

    public function testWritesToAFile(): void
    {
        $file = $this->files[] = tempnam(sys_get_temp_dir(), 'stats');
        $this->cli->run(new StatsExportCommand(), ['dimension' => 'eje', 'output' => $file]);
        $this->assertSame('', $this->cli->stdout);
        $this->assertSame("Temática,conteo\n" . self::note('todos los años'), file_get_contents($file));
        $this->assertSame([['success', "Statistics CSV written to '{$file}'."]], $this->cli->messages);
    }

    public function testAnUnwritableFileThrows(): void
    {
        $file = sys_get_temp_dir() . '/nonexistent-dir-' . uniqid() . '/stats.csv';
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Failed to write statistics CSV to file '{$file}'.");
        $this->cli->run(new StatsExportCommand(), ['dimension' => 'eje', 'output' => $file]);
    }

    /** @return iterable<string, array{0: array<string,string>, 1: string}> */
    public static function invalidInput(): iterable
    {
        yield 'nothing chosen' => [[], 'Choose --type completeness|coverage|service|usage or --dimension'];
        yield 'unknown dimension' => [['dimension' => 'nope'], 'Choose --type'];
        yield 'cross with itself' => [['dimension' => 'etapa', 'cross' => 'etapa'], 'Choose --type'];
        yield 'bad year' => [['type' => 'completeness', 'year' => '20x6'], "Year must be a year, got: '20x6'."];
        yield 'bad stage' => [['type' => 'coverage', 'stage' => '-1'], "Stage ID must be a positive integer"];
        yield 'bad course' => [['dimension' => 'materia', 'course' => 'x'], "Course ID must be a positive integer"];
    }

    /** @param array<string,string> $input */
    #[DataProvider('invalidInput')]
    public function testRejectsInvalidInput(array $input, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->cli->run(new StatsExportCommand(), $input);
    }
}
