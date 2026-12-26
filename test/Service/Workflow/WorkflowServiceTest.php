<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\Workflow\ResponsibleDeclaration;
use OERManager\Service\Workflow\WorkflowEvent;
use OERManager\Service\Workflow\WorkflowReason;
use OERManager\Service\Workflow\WorkflowService;
use OERManager\Service\Workflow\WorkflowStatus;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use PHPUnit\Framework\TestCase;

final class WorkflowServiceTest extends TestCase
{
    use RepresentationFactory;

    private const PROPERTY_IDS = [
        WorkflowStatus::STATUS_TERM => 5,
        WorkflowStatus::NOTE_TERM => 6,
        'dcterms:contributor' => 7,
        'dcterms:modified' => 8,
        'dcterms:provenance' => 9,
        'dcterms:replaces' => 10,
    ];

    /** @var list<array<string,mixed>> */
    private array $writes = [];

    private function service(array $propertyIds = self::PROPERTY_IDS): WorkflowService
    {
        $api = $this->createMock(Manager::class);
        $api->method('search')->willReturnCallback(function ($resource, $query) use ($propertyIds) {
            $this->assertSame('properties', $resource);
            $id = $propertyIds[$query['term']] ?? null;
            return $this->response(null === $id ? [] : [$this->item($id)]);
        });
        $api->method('update')->willReturnCallback(function ($resource, $id, $data, $files, $options) use (&$scope) {
            // The write runs inside the guard's flag, so the status guard lets it through.
            $this->assertFalse((new \OERManager\Service\Workflow\StatusGuard())->rejects([], ['curation:status' => ['x']], true, 'rea_curador', $scope->covers(1)));
            $this->assertSame('items', $resource);
            $this->assertSame(1, $id);
            // WorkflowService's isPartial trap: targeted clear + append, never a bare isPartial.
            $this->assertSame(['isPartial' => true, 'collectionAction' => 'append'], $options);
            $this->writes[] = $data;
        });
        $scope = new \OERManager\Service\Workflow\WorkflowScope();
        return new WorkflowService($api, new CurationWriter($api), $scope);
    }

    private function rea(?string $status, bool $isPublic = false)
    {
        $values = null === $status ? [] : [WorkflowStatus::STATUS_TERM => [$this->value($status)]];
        $item = $this->item(1, '', $values);
        $item->method('isPublic')->willReturn($isPublic);
        return $item;
    }

    /** @return array{status:?string, note:?string, public:?bool, annotation:array} */
    private function written(int $index): array
    {
        $data = $this->writes[$index];
        $this->assertSame([5, 6], $data['clear_property_values'], 'only status and note are cleared');
        $status = $data[WorkflowStatus::STATUS_TERM][0];
        $this->assertSame(5, $status['property_id']);
        return [
            'status' => $status['@value'],
            'note' => $data[WorkflowStatus::NOTE_TERM][0]['@value'] ?? null,
            'public' => $data['o:is_public'] ?? null,
            'annotation' => $status['@annotation'],
            'statusPublic' => $status['is_public'] ?? true,
            'notePublic' => $data[WorkflowStatus::NOTE_TERM][0]['is_public'] ?? null,
        ];
    }

    public function testEveryTransitionWritesItsStateNoteVisibilityAndAnnotation(): void
    {
        $service = $this->service();
        $this->assertSame(['updated' => true, 'status' => 'Propuesto'], $service->propose($this->rea(null), 'Ana'));
        $this->assertTrue($service->reject($this->rea('Propuesto'), WorkflowReason::literal(' Fix metadata '), 'Cu')['updated']);
        $this->assertTrue($service->publish($this->rea('Propuesto'), 'Cu')['updated']);
        $this->assertTrue($service->unpublish($this->rea('Publicado', true), 'Wrong licence', 'Cu')['updated']);
        $this->assertTrue($service->discard($this->rea('Rechazado'), WorkflowReason::literal('Duplicate'), 'Cu')['updated']);
        $this->assertTrue($service->reopen($this->rea('Descartado'), 'Cu')['updated']);

        $expected = [
            ['Propuesto', null, null],
            ['Rechazado', 'Fix metadata', null],
            ['Publicado', null, true],
            ['Propuesto', 'Wrong licence', false],
            ['Descartado', 'Duplicate', false],
            ['Propuesto', null, null],
        ];
        foreach ($expected as $index => [$status, $note, $public]) {
            $written = $this->written($index);
            $this->assertSame($status, $written['status'], "write $index");
            $this->assertSame($note, $written['note'], "write $index");
            $this->assertSame($public, $written['public'], "write $index");
        }
        // Propose and reopen clear an old reason: the note is cleared and nothing appended.
        $this->assertSame([], $this->writes[0][WorkflowStatus::NOTE_TERM]);
        $this->assertSame([], $this->writes[5][WorkflowStatus::NOTE_TERM]);

        // ADR-0002: who and when on the status value, same format and precision as the re-cataloguer.
        $annotation = $this->written(2)['annotation'];
        $this->assertSame('Cu', $annotation['dcterms:contributor'][0]['@value']);
        $this->assertSame(7, $annotation['dcterms:contributor'][0]['property_id']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}[+-]\d\d:\d\d$/',
            $annotation['dcterms:modified'][0]['@value']
        );
        $this->assertSame('OERManager flujo: Publicado', $annotation['dcterms:provenance'][0]['@value']);
        $this->assertSame('Ana', $this->written(0)['annotation']['dcterms:contributor'][0]['@value']);

        // Security review: workflow data is never public — not the status, not
        // the reason, not who moved it (the public API must not show names).
        foreach (array_keys($expected) as $index) {
            $this->assertFalse($this->written($index)['statusPublic'], "status $index");
        }
        $this->assertFalse($this->written(1)['notePublic']);
        foreach ($annotation as $term => $values) {
            $this->assertFalse($values[0]['is_public'], $term);
        }
    }

    public function testAVocabularyReasonIsWrittenAsItsTermWithTheOptionalDetail(): void
    {
        $service = $this->service();
        $service->reject(
            $this->rea('Propuesto'),
            WorkflowReason::term('Licencia ausente o incompatible', 'customvocab:41', ' falta la licencia del vídeo 2 '),
            'Cu'
        );
        $service->discard($this->rea('Rechazado'), WorkflowReason::term('Duplica un REA existente', 'customvocab:42'), 'Cu');
        $service->propose($this->rea('Rechazado'), 'Ana');

        $this->assertSame([
            ['type' => 'customvocab:41', 'property_id' => 6, '@value' => 'Licencia ausente o incompatible', 'is_public' => false],
            ['type' => 'literal', 'property_id' => 6, '@value' => 'falta la licencia del vídeo 2', 'is_public' => false],
        ], $this->writes[0][WorkflowStatus::NOTE_TERM]);
        $this->assertSame(
            [['type' => 'customvocab:42', 'property_id' => 6, '@value' => 'Duplica un REA existente', 'is_public' => false]],
            $this->writes[1][WorkflowStatus::NOTE_TERM]
        );
        // The whole note is cleared each time, so the reason and its detail go together.
        $this->assertSame([5, 6], $this->writes[0]['clear_property_values']);
        $this->assertSame([], $this->writes[2][WorkflowStatus::NOTE_TERM]);
    }

    /**
     * TASK-088: the acceptance is its own private, appended value with the whole text, because the
     * status annotation goes with the next transition and the text will change.
     */
    public function testProposingRecordsTheAcceptedDeclaration(): void
    {
        $service = $this->service();
        $service->propose($this->rea(null), 'Ana', 'Lo que se aceptó');

        $this->written(0); // only status and note are cleared: earlier acceptances stay
        [$record, $event] = $this->writes[0]['dcterms:provenance'];
        $this->assertSame(WorkflowEvent::MARKER, $event['@annotation']['dcterms:provenance'][0]['@value']);
        $this->assertFalse($record['is_public']);
        $this->assertSame('Lo que se aceptó', $record['@value']);
        $annotation = $record['@annotation'];
        $this->assertSame('Ana', $annotation['dcterms:contributor'][0]['@value']);
        $this->assertSame(ResponsibleDeclaration::MARKER, $annotation['dcterms:provenance'][0]['@value']);
        $this->assertSame(
            $this->writes[0][WorkflowStatus::STATUS_TERM][0]['@annotation']['dcterms:modified'][0]['@value'],
            $annotation['dcterms:modified'][0]['@value']
        );
    }

    /** The lot import proposes without a person signing: no acceptance is made up. */
    public function testProposingWithoutADeclarationRecordsNone(): void
    {
        $this->service()->propose($this->rea(null), 'Importer');
        $this->assertSame([WorkflowEvent::MARKER], array_map(
            static fn (array $value) => $value['@annotation']['dcterms:provenance'][0]['@value'],
            $this->writes[0]['dcterms:provenance']
        ));
    }

    /** ADR-0044: every transition leaves its own private, appended record with its reason or reply. */
    public function testEveryTransitionAppendsItsPrivateEvent(): void
    {
        $service = $this->service();
        $service->propose($this->rea('Rechazado'), 'Ana', null, str_repeat('á', 250));
        $service->reject($this->rea('Propuesto'), WorkflowReason::term('Enlaces rotos', 'customvocab:41', 'el de la página 2'), 'Cu');
        $service->publish($this->rea('Propuesto'), 'Cu');
        $service->unpublish($this->rea('Publicado', true), 'Licencia', 'Cu');
        $service->discard($this->rea('Rechazado'), WorkflowReason::literal('Duplicado'), 'Cu');
        $service->reopen($this->rea('Descartado'), 'Cu');
        $service->withdraw($this->rea('Propuesto'), 'Ana');
        $expected = [
            ['propose', 'Rechazado', 'Propuesto', str_repeat('á', 200)],
            ['reject', 'Propuesto', 'Rechazado', 'Enlaces rotos — el de la página 2'],
            ['publish', 'Propuesto', 'Publicado', ''],
            ['unpublish', 'Publicado', 'Propuesto', 'Licencia'],
            ['discard', 'Rechazado', 'Descartado', 'Duplicado'],
            ['reopen', 'Descartado', 'Propuesto', ''],
            ['withdraw', 'Propuesto', '', ''],
        ];
        foreach ($expected as $i => [$action, $from, $to, $detail]) {
            [$event] = $this->writes[$i]['dcterms:provenance'];
            $this->assertFalse($event['is_public']);
            $this->assertNotContains(9, $this->writes[$i]['clear_property_values'], 'never cleared');
            $this->assertSame(
                ['v' => 1, 'action' => $action, 'from' => $from, 'to' => $to, 'detail' => $detail],
                WorkflowEvent::decode($event['@annotation']['dcterms:replaces'][0]['@value'])
            );
        }
        $this->assertSame('Rechazado: Enlaces rotos — el de la página 2', $this->writes[1]['dcterms:provenance'][0]['@value']);
    }

    /** Without the properties the transition still works; it just leaves no event. */
    public function testATransitionWithoutTheEventPropertiesStillWrites(): void
    {
        $ids = self::PROPERTY_IDS;
        unset($ids['dcterms:replaces']);
        $this->assertTrue($this->service($ids)->publish($this->rea('Propuesto'), 'Cu')['updated']);
        $this->assertArrayNotHasKey('dcterms:provenance', $this->writes[0]);
    }

    public function testPublicOutOfFlowReaCanBeRegularisedEitherWay(): void
    {
        $service = $this->service();
        $this->assertTrue($service->publish($this->rea(null, true), 'Cu')['updated']);
        $this->assertTrue($service->unpublish($this->rea(null, true), 'Back to queue', 'Cu')['updated']);
        $this->assertSame('Publicado', $this->written(0)['status']);
        $this->assertSame('Propuesto', $this->written(1)['status']);
        $this->assertFalse($this->written(1)['public']);
    }

    public function testInvalidTransitionsAndMissingPropertiesDoNotWrite(): void
    {
        $service = $this->service();
        $this->assertSame('invalid_transition', $service->reject($this->rea(' '), WorkflowReason::literal('x'), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->publish($this->rea(null), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->publish($this->rea('Descartado', true), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->propose($this->rea('Propuesto'), 'Cu')['error']);
        // A public REA is never proposed: it would sit in the queue and on the site at once.
        $this->assertSame('invalid_transition', $service->propose($this->rea(null, true), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->discard($this->rea('Publicado', true), WorkflowReason::literal('x'), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->reopen($this->rea('Propuesto'), 'Cu')['error']);
        $this->assertSame('invalid_transition', $service->unpublish($this->rea('Propuesto'), 'x', 'Cu')['error']);
        $this->assertSame([], $this->writes);

        $bare = $this->service([]);
        $this->assertSame('missing_property', $bare->propose($this->rea(null), 'Cu')['error']);
        $this->assertSame('missing_property', $bare->publish($this->rea('Propuesto'), 'Cu')['error']);
        $this->assertSame([], $this->writes);
    }

    public function testWithdrawClearsTheStatusAndRecordsWhoWithdrew(): void
    {
        $result = $this->service()->withdraw($this->rea('Propuesto'), 'Ana');
        $this->assertSame(['updated' => true, 'status' => null], $result);
        $data = $this->writes[0];
        $this->assertSame([], $data['curation:status']);
        $this->assertSame(WorkflowService::WITHDRAWN_NOTE, $data['curation:note'][0]['@value']);
        $this->assertArrayHasKey('@annotation', $data['curation:note'][0]);
        $this->assertSame('Ana', $data['curation:note'][0]['@annotation']['dcterms:contributor'][0]['@value']);
        $this->assertSame(
            'OERManager flujo: retirada',
            $data['curation:note'][0]['@annotation']['dcterms:provenance'][0]['@value']
        );
        $this->assertArrayNotHasKey('o:is_public', $data);
    }

    public function testWithdrawRefusesAnyOtherState(): void
    {
        $service = $this->service();
        foreach ([null, 'Rechazado', 'Descartado', 'Publicado'] as $status) {
            $this->assertSame('invalid_transition', $service->withdraw($this->rea($status), 'Ana')['error']);
        }
        $this->assertSame([], $this->writes);
        $this->assertSame('missing_property', $this->service([])->withdraw($this->rea('Propuesto'), 'Ana')['error']);
    }

    public function testStatusIsReadNormalised(): void
    {
        $service = $this->service();
        $this->assertNull($service->statusOf($this->rea(null)));
        $this->assertSame('Publicado', $service->statusOf($this->rea(' Publicado ')));
    }
}
