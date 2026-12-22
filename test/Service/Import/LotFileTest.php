<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Import;

use OERManager\Service\Import\LotFile;
use PHPUnit\Framework\TestCase;

/** TASK-072: the `oermanager-lot/1` contract (spec 2026-12-18, sections 3 and 4). */
final class LotFileTest extends TestCase
{
    /** @param array<string,mixed> $resources */
    private static function lot(array ...$resources): string
    {
        return json_encode([
            'format' => 'oermanager-lot/1',
            'lot' => ['key' => 'rd-patrimonio-01', 'title' => 'Piloto', 'description' => 'Lote piloto'],
            'resources' => $resources ?: [['key' => 'formidable:1', 'dcterms:title' => 'Uno']],
        ], JSON_UNESCAPED_UNICODE);
    }

    public function testAValidLotIsNormalised(): void
    {
        $parsed = LotFile::parse(self::lot([
            'key' => 'formidable:1234',
            'identifiers' => ['formidable-clave:abc'],
            'dcterms:title' => '  El volcán  ',
            'dcterms:description' => 'Texto',
            'dcterms:creator' => ['Ana', 'Luis'],
            'dcterms:license' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
            'dcterms:created' => '2015-03-02',
            'lrmi:learningResourceType' => 'Materiales visuales: Láminas educativas',
            'lrmi:educationalLevel' => ['curso:P05'],
            'schema:about' => ['asig:PCNA05'],
            'links' => [['url' => 'https://www3.gobiernodecanarias.org/x', 'label' => 'Ver']],
            'thumbnail' => 'https://www3.gobiernodecanarias.org/t.jpg',
            'media' => [
                ['url' => 'https://www3.gobiernodecanarias.org/a.zip', 'role' => 'resource', 'kind' => 'scorm',
                    'title' => 'Actividad'],
                ['url' => 'https://www3.gobiernodecanarias.org/c.png', 'role' => 'gallery', 'kind' => 'file'],
            ],
        ]));

        $this->assertSame([], $parsed['errors']);
        $this->assertSame(['key' => 'rd-patrimonio-01', 'title' => 'Piloto', 'description' => 'Lote piloto'], $parsed['lot']);
        $record = $parsed['records'][0];
        $this->assertSame('formidable:1234', $record['key']);
        $this->assertSame([], $record['errors']);
        $this->assertSame(['El volcán'], $record['values']['dcterms:title']);
        $this->assertSame(['Ana', 'Luis'], $record['values']['dcterms:creator']);
        $this->assertSame(['formidable-clave:abc'], $record['values']['dcterms:identifier']);
        $this->assertSame(['curso:P05'], $record['values']['lrmi:educationalLevel']);
        $this->assertSame([['url' => 'https://www3.gobiernodecanarias.org/x', 'label' => 'Ver']], $record['links']);
        $this->assertSame('https://www3.gobiernodecanarias.org/t.jpg', $record['thumbnail']);
        $this->assertSame('scorm', $record['media'][0]['kind']);
        $this->assertSame('Actividad', $record['media'][0]['title']);
        $this->assertSame('', $record['media'][1]['title']);
        $this->assertSame([], $parsed['unknown']);
    }

    public function testFileLevelProblemsRefuseTheWholeLot(): void
    {
        $this->assertNotSame([], LotFile::parse('not json')['errors']);
        $this->assertNotSame([], LotFile::parse('[]')['errors']);
        $wrong = json_decode(self::lot(), true);
        $wrong['format'] = 'oermanager-lot/2';
        $this->assertStringContainsString('format', implode(' ', LotFile::parse(json_encode($wrong))['errors']));
        $wrong = json_decode(self::lot(), true);
        $wrong['lot']['key'] = 'Lote Uno';
        $this->assertStringContainsString('lot.key', implode(' ', LotFile::parse(json_encode($wrong))['errors']));
        $wrong = json_decode(self::lot(), true);
        $wrong['resources'] = [];
        $this->assertStringContainsString('resources', implode(' ', LotFile::parse(json_encode($wrong))['errors']));
        $wrong['resources'] = array_fill(0, LotFile::MAX_RESOURCES + 1, ['key' => 'x:1', 'dcterms:title' => 't']);
        $this->assertStringContainsString('500', implode(' ', LotFile::parse(json_encode($wrong))['errors']));
    }

    public function testARecordProblemFailsOnlyThatRecord(): void
    {
        $parsed = LotFile::parse(self::lot(
            ['key' => 'formidable:1', 'dcterms:title' => ''],
            ['key' => 'formidable:2', 'dcterms:title' => 'Bien'],
            ['key' => 'formidable:2', 'dcterms:title' => 'Repetido'],
            ['key' => 'sin dos puntos', 'dcterms:title' => 'Clave mala'],
            ['key' => 'formidable:5', 'dcterms:title' => 'Fecha', 'dcterms:created' => '02/03/2015'],
            ['key' => 'formidable:6', 'dcterms:title' => 'Medio', 'media' => [['url' => 'https://h/x', 'role' => 'cover']]],
            ['key' => 'formidable:7', 'dcterms:title' => 'Tipo', 'dcterms:creator' => 'Ana'],
        ));

        $this->assertSame([], $parsed['errors']);
        $errors = array_map(static fn (array $r): array => $r['errors'], $parsed['records']);
        $this->assertNotSame([], $errors[0], 'empty title');
        $this->assertSame([], $errors[1]);
        $this->assertNotSame([], $errors[2], 'duplicate key');
        $this->assertNotSame([], $errors[3], 'key without source');
        $this->assertNotSame([], $errors[4], 'date');
        $this->assertNotSame([], $errors[5], 'media role');
        $this->assertNotSame([], $errors[6], 'a list term given as a string');
    }

    public function testTheFileCannotSetWhatTheModuleDecides(): void
    {
        $parsed = LotFile::parse(self::lot([
            'key' => 'formidable:1', 'dcterms:title' => 'T',
            'curation:status' => 'Publicado', 'o:is_public' => true, 'o:owner' => 1, 'o:site' => [3],
        ]));
        $record = $parsed['records'][0];
        $this->assertSame([], $record['errors']);
        foreach (['curation:status', 'o:is_public', 'o:owner', 'o:site'] as $key) {
            $this->assertArrayNotHasKey($key, $record['values']);
        }
        $this->assertSame(['resources[].curation:status', 'resources[].o:is_public', 'resources[].o:owner',
            'resources[].o:site'], $parsed['unknown']);
    }

    public function testALinkThatIsNotHttpIsDroppedNotWritten(): void
    {
        $parsed = LotFile::parse(self::lot(['key' => 'formidable:1', 'dcterms:title' => 'T', 'links' => [
            ['url' => 'javascript:alert(1)', 'label' => 'x'],
            ['url' => 'data:text/html,<b>x</b>'],
            ['url' => 'https://www3.gobiernodecanarias.org/ok', 'label' => 'Bien'],
        ]]));
        $record = $parsed['records'][0];
        $this->assertSame([], $record['errors']);
        $this->assertSame([['url' => 'https://www3.gobiernodecanarias.org/ok', 'label' => 'Bien']], $record['links']);
        $this->assertSame(['javascript:alert(1)', 'data:text/html,<b>x</b>'], array_column($record['dropped'], 'value'));
    }

    public function testCutValuesAreReportedAndKeysCannotEndInANewline(): void
    {
        $parsed = LotFile::parse(self::lot(
            ['key' => 'formidable:1', 'dcterms:title' => 'T', 'dcterms:description' => str_repeat('a', 10005),
                'dcterms:creator' => array_map(static fn (int $i): string => "Autor {$i}", range(1, 52))],
            ['key' => "formidable:2\n", 'dcterms:title' => 'Salto'],
        ));
        $record = $parsed['records'][0];
        $this->assertSame(10000, mb_strlen($record['values']['dcterms:description'][0]));
        $this->assertCount(50, $record['values']['dcterms:creator']);
        $reasons = array_map(static fn (array $d): string => $d['field'] . ': ' . $d['reason'], $record['dropped']);
        $this->assertSame(['dcterms:description: cut to 10000 characters', 'dcterms:creator: more than 50 values'],
            array_values(array_unique($reasons)));
        $this->assertNotSame([], $parsed['records'][1]['errors'], 'a key ending in a newline');
    }

    public function testUnknownKeysAreListedOnceAndAxesAreCappedAtThree(): void
    {
        $parsed = LotFile::parse(self::lot(
            ['key' => 'formidable:1', 'dcterms:title' => 'A', 'extra' => 1,
                'dcterms:relation' => ['eje:1', 'eje:2', 'eje:3', 'eje:4']],
            ['key' => 'formidable:2', 'dcterms:title' => 'B', 'extra' => 2],
        ));
        $this->assertSame(['resources[].extra'], $parsed['unknown']);
        $this->assertSame(['eje:1', 'eje:2', 'eje:3'], $parsed['records'][0]['values']['dcterms:relation']);
        $this->assertSame([['field' => 'dcterms:relation', 'value' => 'eje:4', 'reason' => 'more than three axes']],
            $parsed['records'][0]['dropped']);
    }
}
