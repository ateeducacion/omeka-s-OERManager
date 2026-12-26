<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Wizard;

use OERManager\Service\Wizard\DescriptiveFields;
use PHPUnit\Framework\TestCase;

/** TASK-109, ADR-0049. */
final class DescriptiveFieldsTest extends TestCase
{
    /** @return array<string,array<string,mixed>> by term */
    private static function added(array $present = [], ?callable $installed = null): array
    {
        $schema = DescriptiveFields::addTo(
            ['data' => array_map(static fn (string $t): array => ['term' => $t], $present), 'anchoring' => []],
            $installed ?? static fn (string $term): bool => true
        );
        return array_column($schema['data'], null, 'term');
    }

    public function testTheyGoAtTheEndAndAreNeverRequired(): void
    {
        $fields = self::added(['dcterms:title']);
        $this->assertSame(['dcterms:title', 'dcterms:language', 'lrmi:timeRequired', 'schema:accessibilityFeature',
            'schema:digitalSourceType'], array_keys($fields));
        unset($fields['dcterms:title']);
        $this->assertSame([false], array_values(array_unique(array_column($fields, 'required'))));
    }

    public function testTheTemplateWinsAndAPropertyOmekaLacksIsNotOffered(): void
    {
        $this->assertArrayNotHasKey('descriptive', self::added(['dcterms:language'])['dcterms:language']);
        $dublinCoreOnly = static fn (string $term): bool => str_starts_with($term, 'dcterms:');
        $this->assertSame(['dcterms:language'], array_keys(self::added([], $dublinCoreOnly)));
    }

    public function testOnlyOfferedValuesAreAccepted(): void
    {
        $fields = self::added();
        $accepts = static fn (string $term, string $value): bool => DescriptiveFields::accepts($fields[$term], $value);
        $this->assertTrue($accepts('dcterms:language', 'es'));
        $this->assertFalse($accepts('dcterms:language', 'Castellano'));
        $this->assertTrue($accepts('schema:digitalSourceType', 'https://schema.org/TrainedAlgorithmicMediaDigitalSource'));
        foreach (['50' => true, '12000' => true, '12001' => false, '0' => false, '2 sesiones' => false] as $value => $ok) {
            $this->assertSame($ok, $accepts('lrmi:timeRequired', (string) $value), (string) $value);
        }
    }
}
