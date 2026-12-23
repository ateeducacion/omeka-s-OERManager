<?php

declare(strict_types=1);

namespace OERManager\Test\Service;

use OERManager\Service\Curation\CurationWriter;
use OERManager\Service\CurationEvent;
use OERManager\Service\Governance\GovernanceFields;
use OERManager\Service\Governance\LicenceStatus;
use OERManager\Service\Governance\VocabEntries;
use OERManager\Service\GovernanceService;
use OERManager\Service\GovernanceSettings;
use OERManager\Test\Support\RepresentationFactory;
use Omeka\Api\Manager;
use Omeka\Settings\Settings;
use OERManager\Service\Workflow\WorkflowScope;
use PHPUnit\Framework\TestCase;

final class GovernanceServiceTest extends TestCase
{
    use RepresentationFactory;

    private $api;
    private $settings;
    private array $items;
    private array $missingProperties = [];
    private array $writes = [];

    protected function setUp(): void
    {
        $this->api = $this->createMock(Manager::class);
        $this->settings = $this->createMock(Settings::class);
        $this->items = [1 => $this->item(1)];
        $this->setUpApi();
    }

    private function setUpApi(?callable $onUpdate = null): void
    {
        $this->api->method('read')->willReturnCallback(function ($resource, $id) {
            if (!isset($this->items[$id])) {
                throw new \RuntimeException('Missing item');
            }
            return $this->response($this->items[$id]);
        });
        $this->api->method('search')->willReturnCallback(function ($resource, $query) {
            return $this->response(in_array(
                $query['term'],
                $this->missingProperties,
                true
            ) ? [] : [$this->item($this->propertyId($query['term']))]);
        });
        $this->api->method('update')->willReturnCallback(function ($resource, $id, $data, $files, $options) use ($onUpdate) {
            if ($onUpdate) {
                $onUpdate();
            }
            $this->assertSame('items', $resource);
            $this->assertSame(['isPartial' => true, 'collectionAction' => 'append'], $options);
            $this->writes[] = $data;
        });
    }

    private function propertyId(string $term): int
    {
        return array_search($term, [
            GovernanceFields::LICENCE, GovernanceFields::CREATOR, GovernanceFields::PUBLISHER,
            GovernanceFields::RIGHTS_HOLDER, GovernanceFields::SOURCE,
            'dcterms:contributor', 'dcterms:modified', 'dcterms:provenance', 'dcterms:replaces',
            'dcterms:description', GovernanceFields::ACCESSIBILITY, GovernanceFields::RESOURCE_TYPE,
        ], true) + 1;
    }

    /** @param list<array<string,string>> $licenceEntries */
    private function makeService(
        ?int $licenceVocabId = null,
        array $licenceEntries = [],
        bool $licenceThrows = false,
        ?int $publisherVocabId = null,
        array $publisherEntries = [],
        bool $publisherThrows = false,
        ?WorkflowScope $scope = null,
        ?VocabEntries $typeVocab = null
    ): GovernanceService {
        $licenceVocab = new VocabEntries($licenceVocabId, function () use ($licenceEntries, $licenceThrows) {
            if ($licenceThrows) {
                throw new \RuntimeException('vocab gone');
            }
            return $licenceEntries;
        });
        $publisherVocab = new VocabEntries($publisherVocabId, function () use ($publisherEntries, $publisherThrows) {
            if ($publisherThrows) {
                throw new \RuntimeException('vocab gone');
            }
            return $publisherEntries;
        });
        return new GovernanceService(
            $this->api,
            new CurationWriter($this->api),
            $licenceVocab,
            $publisherVocab,
            $this->settings,
            $scope ?? new WorkflowScope(),
            $typeVocab
        );
    }

    /** TASK-095: the curator sets the type the template requires, with the vocabulary's data type. */
    public function testTheResourceTypeIsWrittenWithItsVocabularyAndRecorded(): void
    {
        $vocab = new VocabEntries(1, static fn (): array => [['value' => 'Documento'], ['value' => 'Vídeo']]);
        $service = $this->makeService(typeVocab: $vocab);
        $this->assertSame(
            [['value' => 'Documento'], ['value' => 'Vídeo']],
            $service->read($this->items[1])['options']['resourceType']
        );

        $result = $service->apply(1, [GovernanceFields::RESOURCE_TYPE => ['Documento', 'Vídeo']], 'Curator');

        $this->assertTrue($result['updated'], 'a REA may have two types');
        $written = $this->writes[0][GovernanceFields::RESOURCE_TYPE];
        $this->assertSame(['Documento', 'Vídeo'], array_column($written, '@value'));
        $this->assertSame(['customvocab:1', 'customvocab:1'], array_column($written, 'type'));
        $this->assertArrayHasKey('dcterms:provenance', $this->writes[0], 'the change can be undone');
    }

    public function testWithoutATypeVocabularyTheTypeIsFreeTextAndSaysSo(): void
    {
        $service = $this->makeService();
        $this->assertArrayHasKey(GovernanceFields::RESOURCE_TYPE, $service->read($this->items[1])['notices']);

        $service->apply(1, [GovernanceFields::RESOURCE_TYPE => ['Ficha']], 'Curator');
        $this->assertSame('literal', $this->writes[0][GovernanceFields::RESOURCE_TYPE][0]['type']);
    }

    // --- read() ---

    public function testReadReportsCurrentValuesInVocabLicenceAndDefaultRightsHolder(): void
    {
        $this->items[1] = $this->item(1, '', [
            GovernanceFields::LICENCE => [
                $this->value('CC BY 4.0', null, 'customvocab:2', 'https://creativecommons.org/licenses/by/4.0/'),
            ],
            GovernanceFields::CREATOR => [$this->value('Ana'), $this->value('Luis')],
            GovernanceFields::SOURCE => [$this->value('', null, 'uri', 'https://example.org/rea/7')],
        ]);
        $this->settings->method('get')->willReturnCallback(
            fn ($key, $default = null) => GovernanceSettings::DEFAULT_RIGHTS_HOLDER === $key ? 'Consejería' : $default
        );
        $service = $this->makeService(
            licenceVocabId: 2,
            licenceEntries: [['uri' => 'https://creativecommons.org/licenses/by/4.0/', 'label' => 'CC BY 4.0']]
        );

        $result = $service->read($this->items[1]);

        $this->assertSame(
            ['type' => 'customvocab:2', 'uri' => 'https://creativecommons.org/licenses/by/4.0/', 'label' => 'CC BY 4.0'],
            $result['values'][GovernanceFields::LICENCE][0]
        );
        $this->assertSame(['Ana', 'Luis'], array_column($result['values'][GovernanceFields::CREATOR], 'value'));
        $this->assertSame([], $result['values'][GovernanceFields::PUBLISHER]);
        $this->assertSame(
            ['type' => 'uri', 'uri' => 'https://example.org/rea/7'],
            $result['values'][GovernanceFields::SOURCE][0]
        );
        $this->assertSame(LicenceStatus::IN_VOCAB, $result['licenceStatus']);
        $this->assertSame(
            [['uri' => 'https://creativecommons.org/licenses/by/4.0/', 'label' => 'CC BY 4.0']],
            $result['options']['licence']
        );
        $this->assertSame([], $result['options']['publisher']);
        $this->assertSame('Consejería', $result['defaultRightsHolder']);
        $this->assertArrayNotHasKey(GovernanceFields::LICENCE, $result['notices']);
        $this->assertArrayHasKey(GovernanceFields::PUBLISHER, $result['notices']);
    }

    public function testMissingLicenceIsReportedAndUnconfiguredVocabulariesRaiseNotices(): void
    {
        $this->settings->method('get')->willReturn('');
        $service = $this->makeService();

        $result = $service->read($this->items[1]);

        $this->assertSame(LicenceStatus::MISSING, $result['licenceStatus']);
        $this->assertArrayHasKey(GovernanceFields::LICENCE, $result['notices']);
        $this->assertArrayHasKey(GovernanceFields::PUBLISHER, $result['notices']);
        $this->assertSame('', $result['defaultRightsHolder']);
    }

    public function testUnresolvedVocabularyIsUncheckedAndOutsideVocabIsDetected(): void
    {
        $this->items[1] = $this->item(1, '', [
            GovernanceFields::LICENCE => [$this->value('', null, 'uri', 'https://example.org/own-licence')],
        ]);
        $this->settings->method('get')->willReturn('');

        // Vocab id configured but the CustomVocab it points to no longer resolves.
        $broken = $this->makeService(licenceVocabId: 2, licenceThrows: true);
        $brokenResult = $broken->read($this->items[1]);
        $this->assertSame(LicenceStatus::UNCHECKED, $brokenResult['licenceStatus']);
        $this->assertArrayHasKey(GovernanceFields::LICENCE, $brokenResult['notices']);

        // Vocab resolves but the licence is not one of its entries.
        $configured = $this->makeService(
            licenceVocabId: 2,
            licenceEntries: [['uri' => 'https://creativecommons.org/licenses/by/4.0/']]
        );
        $configuredResult = $configured->read($this->items[1]);
        $this->assertSame(LicenceStatus::OUTSIDE_VOCAB, $configuredResult['licenceStatus']);
        $this->assertArrayNotHasKey(GovernanceFields::LICENCE, $configuredResult['notices']);
    }

    // --- apply(): validation and no-op paths ---

    public function testApplyReturnsValidationErrorsWithoutWriting(): void
    {
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::SOURCE => ['not-a-url']], 'Curator');

        $this->assertFalse($result['updated']);
        $this->assertSame(['dcterms:source' => 'not-http-uri'], $result['errors']);
        $this->assertSame([], $this->writes);
    }

    public function testApplySkipsTermsWithoutAResolvedPropertyAndWritesNothing(): void
    {
        $this->missingProperties = [GovernanceFields::CREATOR];
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator');

        $this->assertFalse($result['updated']);
        $this->assertSame([], $result['properties'] ?? []);
        $this->assertSame([], $this->writes);
    }

    public function testApplyIsANoopWhenSubmittedValuesMatchCurrentState(): void
    {
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Ana')]]);
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator');

        $this->assertFalse($result['updated']);
        $this->assertTrue($result['unchanged']);
        $this->assertSame([], $this->writes);
    }

    // --- apply(): writes, vocabulary upgrade and event ---

    public function testApplyUpgradesMatchingValuesToVocabularyTypeAndWritesTypedEvent(): void
    {
        $service = $this->makeService(
            licenceVocabId: 2,
            licenceEntries: [['uri' => 'https://creativecommons.org/licenses/by/4.0/', 'label' => 'CC BY 4.0']],
            publisherVocabId: 3,
            publisherEntries: [['value' => 'ACME']]
        );

        $result = $service->apply(1, [
            GovernanceFields::LICENCE => ['https://creativecommons.org/licenses/by/4.0/'],
            GovernanceFields::PUBLISHER => ['ACME'],
            GovernanceFields::CREATOR => ['Ana'],
            GovernanceFields::SOURCE => ['https://example.org/rea/7'],
        ], 'Curator');

        $this->assertTrue($result['updated']);
        $data = $this->writes[0];

        $licence = $data[GovernanceFields::LICENCE][0];
        $this->assertSame('customvocab:2', $licence['type']);
        $this->assertSame('https://creativecommons.org/licenses/by/4.0/', $licence['@id']);
        $this->assertSame('CC BY 4.0', $licence['o:label']);

        $publisher = $data[GovernanceFields::PUBLISHER][0];
        $this->assertSame('customvocab:3', $publisher['type']);
        $this->assertSame('ACME', $publisher['@value']);
        $this->assertArrayNotHasKey('@id', $publisher);

        $creator = $data[GovernanceFields::CREATOR][0];
        $this->assertSame('literal', $creator['type']);
        $this->assertSame('Ana', $creator['@value']);

        $source = $data[GovernanceFields::SOURCE][0];
        $this->assertSame('uri', $source['type']);
        $this->assertSame('https://example.org/rea/7', $source['@id']);
        $this->assertArrayNotHasKey('o:label', $source);

        $event = $data['dcterms:provenance'][0];
        $this->assertFalse($event['is_public']);
        $payload = CurationEvent::decode($event['@annotation']['dcterms:replaces'][0]['@value']);
        $this->assertTrue(CurationEvent::isTyped($payload));
        $this->assertSame('governance', CurationEvent::scopeOf($payload));
        $this->assertSame([], $payload['terms'][GovernanceFields::LICENCE]['before']);
        $this->assertSame($licence['type'], $payload['terms'][GovernanceFields::LICENCE]['after'][0]['type']);
    }

    /** ADR-0037 §1 and §3: private value, with the event that lets it be undone. */
    public function testTheAccessibilityWarningIsWrittenPrivateWithItsEvent(): void
    {
        $this->items[1] = $this->item(1, '', []);
        $result = $this->makeService()->apply(
            1,
            [GovernanceFields::ACCESSIBILITY => ['Sin subtítulos'], GovernanceFields::CREATOR => ['Ana']],
            'Curator'
        );

        $this->assertTrue($result['updated']);
        $value = $this->writes[0][GovernanceFields::ACCESSIBILITY][0];
        $this->assertFalse($value['is_public']);
        $this->assertSame('Sin subtítulos', $value['@value']);
        $this->assertArrayNotHasKey('is_public', $this->writes[0][GovernanceFields::CREATOR][0]);
        $payload = CurationEvent::decode(
            $this->writes[0]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $this->assertSame(
            ['before' => [], 'after' => [['type' => 'literal', 'value' => 'Sin subtítulos']]],
            array_intersect_key($payload['terms'][GovernanceFields::ACCESSIBILITY], ['before' => 1, 'after' => 1])
        );
    }

    /** The write guard only accepts the warning inside the item's scope; other fields open none. */
    public function testOnlyTheAccessibilityWarningOpensTheWriteScope(): void
    {
        $scope = new WorkflowScope();
        $covered = [];
        $this->api = $this->createMock(\Omeka\Api\Manager::class);
        $this->setUpApi(function () use ($scope, &$covered): void {
            $covered[] = $scope->covers(1);
        });
        $this->items[1] = $this->item(1, '', []);
        $service = $this->makeService(scope: $scope);
        $service->apply(1, [GovernanceFields::ACCESSIBILITY => ['Sin subtítulos']], 'Curator');
        $service->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator');

        $this->assertSame([true, false], $covered);
        $this->assertFalse($scope->covers(1));
    }

    /** ADR-0037 §3: undoing the first warning removes it, inside the write scope, with its own event. */
    public function testUndoingTheAccessibilityWarningClearsIt(): void
    {
        $after = [['type' => 'literal', 'value' => 'Sin subtítulos']];
        $this->items[1] = $this->item(1, '', [
            'curation:status' => [$this->value('Propuesto')],
            GovernanceFields::ACCESSIBILITY => [$this->value('Sin subtítulos')],
        ]);
        $when = '2026-01-01T00:00:00.000000+00:00';
        $event = ['when' => $when, 'payload' => CurationEvent::buildTyped([
            GovernanceFields::ACCESSIBILITY => ['before' => [], 'after' => $after],
        ])];

        $undo = $this->makeService()->undoEvent(1, $event, 'Curator');

        $this->assertTrue($undo['updated']);
        $this->assertCount(1, $this->writes);
        $this->assertNotEmpty($this->writes[0]['clear_property_values']);
        $this->assertArrayNotHasKey(GovernanceFields::ACCESSIBILITY, $this->writes[0]);
        $payload = CurationEvent::decode(
            $this->writes[0]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $this->assertSame($when, $payload['undoOf']);
        $this->assertSame($after, $payload['terms'][GovernanceFields::ACCESSIBILITY]['before']);
        $this->assertSame([], $payload['terms'][GovernanceFields::ACCESSIBILITY]['after']);
    }

    /** ADR-0037 §2: any state but Descartado, and undo follows the same rule. */
    public function testADiscardedReaKeepsItsAccessibilityWarning(): void
    {
        $this->items[1] = $this->item(1, '', [
            'curation:status' => [$this->value('Descartado')],
            GovernanceFields::ACCESSIBILITY => [$this->value('Sin subtítulos')],
        ]);
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::ACCESSIBILITY => []], 'Curator');
        $this->assertFalse($result['updated']);
        $this->assertSame([GovernanceFields::ACCESSIBILITY => 'discarded'], $result['errors']);

        $event = ['when' => '2026-01-01T00:00:00.000000+00:00', 'payload' => CurationEvent::buildTyped([
            GovernanceFields::ACCESSIBILITY => [
                'before' => [],
                'after' => [['type' => 'literal', 'value' => 'Sin subtítulos']],
            ],
        ])];
        $undo = $service->undoEvent(1, $event, 'Curator');
        $this->assertFalse($undo['updated']);
        $this->assertNotEmpty($undo['error']);
        $this->assertSame([], $this->writes);
    }

    public function testEveryAnnotationAGovernanceEditWritesIsPrivate(): void
    {
        $this->items[1] = $this->item(1, '', []);
        $this->makeService()->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator');

        $this->assertGreaterThan(3, self::assertEveryAnnotationValueIsPrivate($this->writes[0]));
    }

    /**
     * TASK-074: every value annotation written must be private, so a published
     * REA does not tell an anonymous visitor who catalogued each value.
     *
     * @param array<string,mixed> $data an API write payload
     * @return int how many annotation values were checked
     */
    private static function assertEveryAnnotationValueIsPrivate(array $data): int
    {
        $checked = 0;
        foreach ($data as $values) {
            foreach (is_array($values) ? $values : [] as $value) {
                foreach ((array) ($value['@annotation'] ?? []) as $term => $annotationValues) {
                    foreach ($annotationValues as $annotationValue) {
                        self::assertFalse($annotationValue['is_public'] ?? true, "$term annotation value is public");
                        $checked++;
                    }
                }
            }
        }
        return $checked;
    }

    public function testMatchedVocabularyEntryWithoutALabelWritesNoLabel(): void
    {
        $service = $this->makeService(
            licenceVocabId: 2,
            licenceEntries: [['uri' => 'https://creativecommons.org/licenses/by/4.0/']]
        );

        $result = $service->apply(1, [
            GovernanceFields::LICENCE => ['https://creativecommons.org/licenses/by/4.0/'],
        ], 'Curator');

        $this->assertTrue($result['updated']);
        $licence = $this->writes[0][GovernanceFields::LICENCE][0];
        $this->assertSame('customvocab:2', $licence['type']);
        $this->assertArrayNotHasKey('o:label', $licence);
    }

    public function testUnmatchedValuesPassThroughUnchangedAndMissingAuditPropertyStaysPartial(): void
    {
        $this->missingProperties = ['dcterms:replaces'];
        $service = $this->makeService(licenceVocabId: 2, licenceEntries: [['uri' => 'https://example.org/other']]);

        $result = $service->apply(1, [
            GovernanceFields::LICENCE => ['https://example.org/unmatched-licence'],
        ], 'Curator');

        $this->assertTrue($result['updated']);
        $licence = $this->writes[0][GovernanceFields::LICENCE][0];
        $this->assertSame('uri', $licence['type']);
        $this->assertSame('https://example.org/unmatched-licence', $licence['@id']);
        $this->assertArrayNotHasKey('dcterms:provenance', $this->writes[0]);
    }

    public function testClearingAFieldWritesAnEmptyClearWithNoAppendedValues(): void
    {
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Ana')]]);
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::CREATOR => []], 'Curator');

        $this->assertTrue($result['updated']);
        $this->assertArrayNotHasKey(GovernanceFields::CREATOR, $this->writes[0]);
        $this->assertSame([$this->propertyId(GovernanceFields::CREATOR)], $this->writes[0]['clear_property_values']);
    }

    // --- undoEvent() ---

    public function testUndoEventRejectsStaleStateUnlessForced(): void
    {
        $payload = CurationEvent::buildTyped([
            GovernanceFields::CREATOR => [
                'before' => [['type' => 'literal', 'value' => 'Ana']],
                'after' => [['type' => 'literal', 'value' => 'Ana Actualizada']],
            ],
        ]);
        $event = ['when' => '2026-01-01T00:00:00.000000+00:00', 'payload' => $payload];
        // The item drifted from what the event left: current author differs from `after`.
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Otro autor')]]);
        $service = $this->makeService();

        $result = $service->undoEvent(1, $event, 'Curator');

        $this->assertFalse($result['updated']);
        $this->assertSame('stale', $result['error']);
        $this->assertSame([GovernanceFields::CREATOR], $result['terms']);
        $this->assertSame([], $this->writes);
    }

    public function testUndoEventRestoresBeforeValuesAndRecordsUndoneAt(): void
    {
        $payload = CurationEvent::buildTyped([
            GovernanceFields::LICENCE => [
                'before' => [['type' => 'uri', 'uri' => 'https://creativecommons.org/licenses/by-sa/4.0/']],
                'after' => [['type' => 'uri', 'uri' => 'https://creativecommons.org/licenses/by/4.0/']],
            ],
            GovernanceFields::CREATOR => [
                'before' => [['type' => 'literal', 'value' => 'Ana']],
                'after' => [['type' => 'literal', 'value' => 'Ana Actualizada']],
            ],
        ]);
        $event = ['when' => '2026-01-01T00:00:00.000000+00:00', 'payload' => $payload];
        $this->items[1] = $this->item(1, '', [
            GovernanceFields::LICENCE => [$this->value('', null, 'uri', 'https://creativecommons.org/licenses/by/4.0/')],
            GovernanceFields::CREATOR => [$this->value('Ana Actualizada')],
        ]);
        $service = $this->makeService();

        $result = $service->undoEvent(1, $event, 'Curator');

        $this->assertTrue($result['updated']);
        $this->assertSame('2026-01-01T00:00:00.000000+00:00', $result['undoneAt']);
        $this->assertSame(
            'https://creativecommons.org/licenses/by-sa/4.0/',
            $this->writes[0][GovernanceFields::LICENCE][0]['@id']
        );
        $this->assertSame('Ana', $this->writes[0][GovernanceFields::CREATOR][0]['@value']);
        $undoPayload = CurationEvent::decode(
            $this->writes[0]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $this->assertSame($event['when'], $undoPayload['undoOf']);
    }

    public function testUndoEventForcedSkipsStaleCheck(): void
    {
        $payload = CurationEvent::buildTyped([
            GovernanceFields::CREATOR => [
                'before' => [['type' => 'literal', 'value' => 'Ana']],
                'after' => [['type' => 'literal', 'value' => 'Ana Actualizada']],
            ],
        ]);
        $event = ['when' => '2026-01-01T00:00:00.000000+00:00', 'payload' => $payload];
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Otro autor')]]);
        $service = $this->makeService();

        $result = $service->undoEvent(1, $event, 'Curator', true);

        $this->assertTrue($result['updated']);
        $this->assertSame('Ana', $this->writes[0][GovernanceFields::CREATOR][0]['@value']);
    }

    // --- apply(): fill mode, batch id and reread options ---

    public function testFillModeSkipsFieldsThatAlreadyHaveAValueAndWritesTheRest(): void
    {
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Existing')]]);
        $service = $this->makeService();

        $result = $service->apply(1, [
            GovernanceFields::CREATOR => ['Ana'],
            GovernanceFields::RIGHTS_HOLDER => ['Consejería'],
        ], 'Curator', null, onlyEmpty: true);

        $this->assertTrue($result['updated']);
        $this->assertSame([GovernanceFields::CREATOR], $result['skipped']);
        $this->assertArrayNotHasKey(GovernanceFields::CREATOR, $this->writes[0]);
        $this->assertNotContains($this->propertyId(GovernanceFields::CREATOR), $this->writes[0]['clear_property_values']);
        $this->assertSame('Consejería', $this->writes[0][GovernanceFields::RIGHTS_HOLDER][0]['@value']);
    }

    public function testFillModeWithEveryFieldTakenWritesNothing(): void
    {
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Existing')]]);
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator', null, onlyEmpty: true);

        $this->assertFalse($result['updated']);
        $this->assertTrue($result['unchanged']);
        $this->assertSame([GovernanceFields::CREATOR], $result['skipped']);
        $this->assertSame([], $this->writes);
    }

    public function testBatchIdReachesTheEventAndRereadCanBeSkipped(): void
    {
        $service = $this->makeService();

        $result = $service->apply(1, [GovernanceFields::CREATOR => ['Ana']], 'Curator', batch: 'batch-7', reread: false);

        $this->assertTrue($result['updated']);
        $this->assertArrayNotHasKey('values', $result);
        $this->assertSame([], $result['skipped']);
        $payload = CurationEvent::decode(
            $this->writes[0]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $this->assertSame('batch-7', $payload['batch']);
    }

    public function testFormOptionsCarryVocabulariesNoticesAndDefaultRightsHolder(): void
    {
        $this->settings->method('get')->willReturnCallback(
            fn ($key, $default = null) => GovernanceSettings::DEFAULT_RIGHTS_HOLDER === $key ? 'Consejería' : $default
        );
        $service = $this->makeService(licenceVocabId: 2, licenceEntries: [['uri' => 'https://x/by/4.0/', 'label' => 'BY']]);

        $options = $service->formOptions();

        $this->assertSame([['uri' => 'https://x/by/4.0/', 'label' => 'BY']], $options['options']['licence']);
        $this->assertArrayHasKey(GovernanceFields::PUBLISHER, $options['notices']);
        $this->assertSame('Consejería', $options['defaultRightsHolder']);
    }

    public function testUndoEventTagsTheUndoEventOnlyWhenABatchIsGiven(): void
    {
        $payload = CurationEvent::buildTyped([
            GovernanceFields::CREATOR => [
                'before' => [['type' => 'literal', 'value' => 'Ana']],
                'after' => [['type' => 'literal', 'value' => 'Batch Author']],
            ],
        ], null, 'batch-7');
        $event = ['when' => '2026-01-01T00:00:00.000000+00:00', 'payload' => $payload];
        $this->items[1] = $this->item(1, '', [GovernanceFields::CREATOR => [$this->value('Batch Author')]]);
        $service = $this->makeService();

        $service->undoEvent(1, $event, 'Curator', false, 'batch-9');
        $service->undoEvent(1, $event, 'Curator');

        $tagged = CurationEvent::decode(
            $this->writes[0]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $plain = CurationEvent::decode(
            $this->writes[1]['dcterms:provenance'][0]['@annotation']['dcterms:replaces'][0]['@value']
        );
        $this->assertSame('batch-9', $tagged['batch']);
        $this->assertSame(CurationEvent::OP_UNDO, $tagged['op']);
        $this->assertArrayNotHasKey('batch', $plain);
    }
}
