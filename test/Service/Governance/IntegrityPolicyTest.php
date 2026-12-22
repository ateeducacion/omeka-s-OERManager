<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Governance;

use OERManager\Service\Governance\IntegrityPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Reglas de integridad (RF-006) sobre datos planos, para que sean probables en
 * el host: IntegrityChecker tipa ItemRepresentation y no se puede instanciar
 * fuera del contenedor (limitación del arnés, TASK-008).
 */
final class IntegrityPolicyTest extends TestCase
{
    /** Valor de enlace sano: apunta a un item-término existente. */
    private function link(): array
    {
        return ['type' => 'resource:item', 'hasResource' => true];
    }

    /** Un REA completo: las cuatro properties de anclaje enlazadas + licencia URI. */
    private function healthy(): array
    {
        $values = [IntegrityPolicy::LICENSE_TERM => [$this->licence()]];
        foreach (IntegrityPolicy::ALIGNMENT_TERMS as $term) {
            $values[$term] = [$this->link()];
        }
        return $values;
    }

    /** Licencia sana (ADR-0019): un valor con URI, del CustomVocab o nativo. */
    private function licence(string $type = 'uri'): array
    {
        return ['type' => $type, 'hasResource' => false, 'hasUri' => true];
    }

    private function codes(array $issues): array
    {
        return array_column($issues, 'code');
    }

    public function testHealthyItemHasNoIssues(): void
    {
        $this->assertSame([], IntegrityPolicy::issuesFor($this->healthy(), [], false));
    }

    public function testLinkToARetiredTermIsAWarningNamingItsReplacement(): void
    {
        $values = $this->healthy();
        $values['lrmi:teaches'][] = $this->link() + ['retired' => [
            'label' => 'SMAT01.1 · Antiguo',
            'replacedBy' => ['SMAT01.2 · Nuevo', 'SMAT01.3 · Otro'],
        ]];

        $issues = IntegrityPolicy::issuesFor($values, [], true);

        $this->assertSame(['retired_term'], $this->codes($issues));
        $this->assertSame('warning', $issues[0]['severity']);
        $this->assertSame('lrmi:teaches', $issues[0]['field']);
        $this->assertStringContainsString('«SMAT01.1 · Antiguo»', $issues[0]['message']);
        $this->assertStringContainsString('«SMAT01.2 · Nuevo», «SMAT01.3 · Otro»', $issues[0]['message']);
    }

    public function testRetiredTermWithoutReplacementSaysSo(): void
    {
        $values = $this->healthy();
        $values['schema:about'] = [$this->link() + ['retired' => ['label' => 'Vieja', 'replacedBy' => []]]];

        $issues = IntegrityPolicy::issuesFor($values, [], true);

        $this->assertSame(['retired_term'], $this->codes($issues));
        $this->assertStringContainsString('sin sustituto', $issues[0]['message']);
    }

    public function testRetiredRuleAlsoRunsWithoutLinkChecks(): void
    {
        // Unlike dead_link (D-7): measured on the 4.2 container, the targets
        // are already loaded by values(), so the master view pays only the
        // per-request retired-id query (TASK-064 slice 5).
        $values = $this->healthy();
        $values['lrmi:assesses'] = [$this->link() + ['retired' => ['label' => 'Vieja', 'replacedBy' => []]]];

        $this->assertSame(['retired_term'], $this->codes(IntegrityPolicy::issuesFor($values, [], false)));
    }

    public function testMissingLicenceIsAWarning(): void
    {
        $values = $this->healthy();
        unset($values[IntegrityPolicy::LICENSE_TERM]);

        $issues = IntegrityPolicy::issuesFor($values, [], false);

        $this->assertSame(['missing_license'], $this->codes($issues));
        $this->assertSame('warning', $issues[0]['severity']);
        $this->assertSame(IntegrityPolicy::LICENSE_TERM, $issues[0]['field']);
    }

    public function testEachMissingAlignmentTermIsItsOwnWarning(): void
    {
        $values = $this->healthy();
        unset($values['lrmi:teaches'], $values['lrmi:assesses']);

        $issues = IntegrityPolicy::issuesFor($values, [], false);

        $this->assertSame(['missing_alignment', 'missing_alignment'], $this->codes($issues));
        $this->assertSame(['lrmi:teaches', 'lrmi:assesses'], array_column($issues, 'field'));
    }

    /**
     * D2 del estudio (TASK-027): hoy un literal en una property de enlace cuenta
     * como valor presente y la integridad dice «ok». Son 4 valores del catálogo
     * real (schema:about ×3, lrmi:educationalLevel ×1).
     */
    public function testLiteralInALinkPropertyIsAWarning(): void
    {
        $values = $this->healthy();
        $values['schema:about'] = [['type' => 'literal', 'hasResource' => false]];

        $issues = IntegrityPolicy::issuesFor($values, [], false);

        $this->assertSame(['literal_in_link_property'], $this->codes($issues));
        $this->assertSame('warning', $issues[0]['severity']);
        $this->assertSame('schema:about', $issues[0]['field']);
    }

    public function testALiteralIsNotAlsoReportedAsMissing(): void
    {
        $values = $this->healthy();
        $values['schema:about'] = [['type' => 'literal', 'hasResource' => false]];

        $this->assertNotContains('missing_alignment', $this->codes(
            IntegrityPolicy::issuesFor($values, [], false)
        ));
    }

    /**
     * D-6: la plantilla SUMA sus campos obligatorios, ya no sustituye al mínimo.
     * Antes de este cambio, asignar una plantilla silenciaba anclaje y licencia
     * (la trampa que TASK-027 §8.1 anticipó y que PEND-012 iba a abrir).
     */
    public function testTemplateRequirementsAddToTheMinimumInsteadOfReplacingIt(): void
    {
        $values = $this->healthy();
        unset($values[IntegrityPolicy::LICENSE_TERM]);

        $issues = IntegrityPolicy::issuesFor($values, ['dcterms:description'], false);

        $this->assertSame(['missing_license', 'missing_required'], $this->codes($issues));
        $this->assertSame('dcterms:description', $issues[1]['field']);
    }

    public function testSatisfiedTemplateRequirementRaisesNothing(): void
    {
        $values = $this->healthy();
        $values['dcterms:description'] = [['type' => 'literal', 'hasResource' => false]];

        $this->assertSame([], IntegrityPolicy::issuesFor($values, ['dcterms:description'], false));
    }

    /**
     * A-3 (revisión final, TASK-028 rebanada 2): cuando un término de la
     * plantilla SOLAPA con las reglas mínimas (aquí la licencia), el campo no
     * debe contar dos veces. A diferencia de
     * testTemplateRequirementsAddToTheMinimumInsteadOfReplacingIt (que usa
     * dcterms:description, que NO solapa con nada), este usa LICENSE_TERM como
     * obligatorio de plantilla, así que antes del arreglo producía
     * ['missing_license', 'missing_required'] para el mismo campo real.
     */
    public function testATemplateRequiredTermThatOverlapsTheMinimumIsNotDoubleCounted(): void
    {
        $values = $this->healthy();
        unset($values[IntegrityPolicy::LICENSE_TERM]);

        $issues = IntegrityPolicy::issuesFor($values, [IntegrityPolicy::LICENSE_TERM], false);

        $this->assertSame(['missing_license'], $this->codes($issues));
    }

    /** Mismo defecto, pero con un término de anclaje en vez de la licencia. */
    public function testATemplateRequiredAlignmentTermIsNotDoubleCounted(): void
    {
        $values = $this->healthy();
        unset($values['schema:about']);

        $issues = IntegrityPolicy::issuesFor($values, ['schema:about'], false);

        $this->assertSame(['missing_alignment'], $this->codes($issues));
    }

    /** D-7: la comprobación de enlace vivo está apagada en columna y filtro. */
    public function testDeadLinkIsOnlyReportedWhenLinkCheckingIsOn(): void
    {
        $values = $this->healthy();
        $values['lrmi:teaches'] = [['type' => 'resource:item', 'hasResource' => false]];

        $this->assertSame([], IntegrityPolicy::issuesFor($values, [], false));

        $issues = IntegrityPolicy::issuesFor($values, [], true);
        $this->assertSame(['dead_link'], $this->codes($issues));
        $this->assertSame('error', $issues[0]['severity']);
    }

    public function testEmptyValueListCountsAsMissing(): void
    {
        $values = $this->healthy();
        $values['schema:about'] = [];

        $this->assertSame(['missing_alignment'], $this->codes(
            IntegrityPolicy::issuesFor($values, [], false)
        ));
    }

    public function testLicenceTermIsDctermsLicense(): void
    {
        $this->assertSame('dcterms:license', IntegrityPolicy::LICENSE_TERM);
    }

    public function testCustomVocabUriLicenceIsHealthy(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [$this->licence('customvocab:4')];

        $this->assertSame([], IntegrityPolicy::issuesFor($values, [], false));
    }

    public function testLiteralLicenceIsNotAUri(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [['type' => 'literal', 'hasResource' => false, 'hasUri' => false]];

        $issues = IntegrityPolicy::issuesFor($values, [], false);

        $this->assertSame(['license_not_uri'], $this->codes($issues));
        $this->assertSame('warning', $issues[0]['severity']);
        $this->assertSame(IntegrityPolicy::LICENSE_TERM, $issues[0]['field']);
    }

    /** Sin la clave `hasUri` no se presume URI: mejor un aviso de más que uno de menos. */
    public function testLicenceWithoutHasUriFlagCountsAsNotUri(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [['type' => 'literal', 'hasResource' => false]];

        $this->assertSame(['license_not_uri'], $this->codes(IntegrityPolicy::issuesFor($values, [], false)));
    }

    public function testEachNonUriLicenceValueIsItsOwnWarning(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [
            ['type' => 'literal', 'hasResource' => false, 'hasUri' => false],
            $this->licence(),
            ['type' => 'customvocab:2', 'hasResource' => false, 'hasUri' => false],
        ];

        $this->assertSame(
            ['license_not_uri', 'license_not_uri'],
            $this->codes(IntegrityPolicy::issuesFor($values, [], false))
        );
    }

    /**
     * The brief's fixture supplies only `dcterms:license`; started from the raw
     * array it also trips the four pre-existing (out-of-scope) missing_alignment
     * warnings. Built on `healthy()`, like every other test below, to isolate
     * the licence-vocabulary rule this test is actually about.
     */
    public function testLicenceOutsideTheVocabularyWarnsOnce(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [
            ['type' => 'uri', 'hasResource' => true, 'hasUri' => true, 'uri' => 'https://example.org/mia'],
        ];

        $issues = IntegrityPolicy::issuesFor($values, [], false, ['https://creativecommons.org/licenses/by/4.0/']);

        $this->assertSame(['license_not_in_vocab'], $this->codes($issues));
    }

    public function testLicenceInTheVocabularyIsSilent(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [
            ['type' => 'uri', 'hasResource' => true, 'hasUri' => true, 'uri' => 'https://creativecommons.org/licenses/by/4.0/'],
        ];

        $issues = IntegrityPolicy::issuesFor($values, [], false, ['https://creativecommons.org/licenses/by/4.0/']);

        $this->assertSame([], $this->codes($issues));
    }

    public function testWithoutAVocabularyMembershipIsNotWarnedAbout(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [
            ['type' => 'uri', 'hasResource' => true, 'hasUri' => true, 'uri' => 'https://example.org/mia'],
        ];

        $issues = IntegrityPolicy::issuesFor($values, [], false, null);

        $this->assertSame([], $this->codes($issues));
    }

    public function testANonUriLicenceWarnsOnlyAboutNotBeingAUri(): void
    {
        $values = $this->healthy();
        $values[IntegrityPolicy::LICENSE_TERM] = [
            ['type' => 'literal', 'hasResource' => true, 'hasUri' => false, 'uri' => ''],
        ];

        $issues = IntegrityPolicy::issuesFor($values, [], false, ['https://creativecommons.org/licenses/by/4.0/']);

        $this->assertSame(['license_not_uri'], $this->codes($issues));
    }

    /** TASK-067 (ADR-0023 §1.4, §2): two warnings, each evaluated only when it can be. */
    public function testWorkflowAndReaSiteWarnings(): void
    {
        $codes = static fn (array $flow): array => array_column(
            \OERManager\Service\Governance\IntegrityPolicy::issuesFor([], [], false, null, $flow),
            'code'
        );
        $this->assertContains('published_out_of_flow', $codes(['isPublic' => true, 'status' => null]));
        $this->assertContains('published_out_of_flow', $codes(['isPublic' => true, 'status' => 'Propuesto']));
        $this->assertNotContains('published_out_of_flow', $codes(['isPublic' => true, 'status' => 'Publicado']));
        $this->assertNotContains('published_out_of_flow', $codes(['isPublic' => false, 'status' => null]));
        $this->assertNotContains('published_out_of_flow', $codes([]));
        $this->assertContains('missing_rea_site', $codes(['inReaSite' => false]));
        $this->assertNotContains('missing_rea_site', $codes(['inReaSite' => true]));
        // No REA site configured: the rule is not evaluated.
        $this->assertNotContains('missing_rea_site', $codes(['inReaSite' => null]));
        $issue = \OERManager\Service\Governance\IntegrityPolicy::issuesFor([], [], false, null, ['inReaSite' => false]);
        $last = end($issue);
        $this->assertSame('warning', $last['severity']);
    }

    /** ADR-0028 §4: a REA with no media holding a file has nothing downloadable. */
    public function testMissingDownloadableOnlyWhenKnownToHaveNoFile(): void
    {
        $codes = static fn (array $flow): array => array_column(
            IntegrityPolicy::issuesFor([], [], false, null, $flow),
            'code'
        );
        $this->assertContains('missing_downloadable', $codes(['hasFile' => false]));
        $this->assertNotContains('missing_downloadable', $codes(['hasFile' => true]));
        // Not evaluated when the caller does not say.
        $this->assertNotContains('missing_downloadable', $codes([]));
        $issues = IntegrityPolicy::issuesFor([], [], false, null, ['hasFile' => false]);
        $issue = $issues[array_search('missing_downloadable', array_column($issues, 'code'), true)];
        $this->assertSame('o:media', $issue['field']);
        $this->assertSame('warning', $issue['severity']);
        $this->assertSame('El recurso educativo no tiene ningún fichero descargable.', $issue['message']);
    }

    /** ADR-0028 §1-3: the gate lists what blocks; everything else only warns. */
    public function testThePublishGateBlocksOnlyTheTechnicalRules(): void
    {
        foreach (['missing_license', 'license_not_in_vocab', 'missing_required', 'missing_rea_site', 'missing_downloadable'] as $code) {
            $this->assertTrue(IntegrityPolicy::blocksPublish($code), $code);
        }
        foreach (
            ['missing_alignment', 'literal_in_link_property', 'dead_link', 'retired_term', 'license_not_uri',
                'published_out_of_flow', 'a_future_rule'] as $code
        ) {
            $this->assertFalse(IntegrityPolicy::blocksPublish($code), $code);
        }
    }

    /** ADR-0037 §4: a warning that never blocks publication. */
    public function testAnAccessibilityWarningIsAWarningThatNeverBlocks(): void
    {
        $issues = IntegrityPolicy::issuesFor($this->healthy(), [], false, null, ['accessibilityWarning' => true]);
        $issue = $issues[array_search('accessibility_warning', $this->codes($issues), true)];
        $this->assertSame('warning', $issue['severity']);
        $this->assertSame('schema:accessibilitySummary', $issue['field']);
        $this->assertFalse(IntegrityPolicy::blocksPublish('accessibility_warning'));
        $none = IntegrityPolicy::issuesFor($this->healthy(), [], false, null, ['accessibilityWarning' => false]);
        $this->assertNotContains('accessibility_warning', $this->codes($none));
    }
}
