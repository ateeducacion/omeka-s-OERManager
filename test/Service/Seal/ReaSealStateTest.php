<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Seal;

use OERManager\Service\Seal\ReaSeal;
use OERManager\Service\Seal\ReaSealState;
use PHPUnit\Framework\TestCase;

final class ReaSealStateTest extends TestCase
{
    private const BY = 'https://creativecommons.org/licenses/by/4.0/';

    /** A ValueRepresentation double. */
    private static function value(
        string $type,
        ?string $text,
        ?string $uri = null,
        bool $public = true,
        ?object $target = null
    ): object {
        return new class ($type, $text, $uri, $public, $target) {
            public function __construct(
                private string $type,
                private ?string $text,
                private ?string $uri,
                private bool $public,
                private ?object $target
            ) {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function value(): ?string
            {
                return $this->text;
            }

            public function uri(): ?string
            {
                return $this->uri;
            }

            public function isPublic(): bool
            {
                return $this->public;
            }

            public function valueResource(): ?object
            {
                return $this->target;
            }
        };
    }

    /** @param array<string, list<object>> $byTerm */
    private static function item(array $byTerm): object
    {
        $values = [];
        foreach ($byTerm as $term => $list) {
            $values[$term] = ['values' => $list];
        }
        return new class ($values) {
            public function __construct(private array $values)
            {
            }

            public function values(): array
            {
                return $this->values;
            }
        };
    }

    /** @return array<string, list<object>> an open licence, a creator and a rights holder, all public */
    private static function complete(): array
    {
        return [
            'dcterms:license' => [self::value('uri', 'CC BY 4.0', self::BY)],
            'dcterms:creator' => [self::value('literal', 'Ana Pérez')],
            'dcterms:rightsHolder' => [self::value('literal', 'Consejería de Educación')],
        ];
    }

    public function testGrantedWhenItQualifiesAndStoresTheSeal(): void
    {
        $values = self::complete() + [ReaSeal::TERM => [self::value('literal', ReaSeal::LABEL)]];
        $this->assertSame(
            ['state' => ReaSeal::GRANTED, 'reasons' => [], 'stored' => true],
            ReaSealState::of(self::item($values))
        );
    }

    public function testNotGrantedSaysWhatIsMissing(): void
    {
        $values = self::complete();
        unset($values['dcterms:rightsHolder']);
        $this->assertSame(
            ['state' => ReaSeal::NOT_GRANTED, 'reasons' => [ReaSeal::MISSING_RIGHTS_HOLDER], 'stored' => false],
            ReaSealState::of(self::item($values))
        );
    }

    public function testPrivateValuesDoNotCount(): void
    {
        $values = self::complete();
        $values['dcterms:rightsHolder'] = [self::value('literal', 'Consejería de Educación', null, false)];
        $values['dcterms:creator'] = [self::value('resource', null, null, true, new class {
            public function isPublic(): bool
            {
                return false;
            }
        })];
        $this->assertSame(
            [ReaSeal::MISSING_CREATOR, ReaSeal::MISSING_RIGHTS_HOLDER],
            ReaSealState::of(self::item($values))['reasons']
        );
    }

    public function testStaleWhenTheStoredSealDisagrees(): void
    {
        $this->assertSame(ReaSeal::STALE, ReaSealState::of(self::item(self::complete()))['state'], 'not stored yet');
        $values = [ReaSeal::TERM => [self::value('literal', ReaSeal::LABEL)]];
        $this->assertSame(ReaSeal::STALE, ReaSealState::of(self::item($values))['state'], 'stored, does not qualify');
        $values = self::complete() + [ReaSeal::TERM => [self::value('literal', ReaSeal::LABEL, null, false)]];
        $this->assertSame(ReaSeal::STALE, ReaSealState::of(self::item($values))['state'], 'stored private');
    }

    public function testStoredIsTheExactPublicSeal(): void
    {
        $this->assertTrue(ReaSealState::stored(self::item([ReaSeal::TERM => [self::value('literal', ReaSeal::LABEL)]])));
        $this->assertFalse(ReaSealState::stored(self::item([])), 'none');
        $this->assertFalse(
            ReaSealState::stored(self::item([ReaSeal::TERM => [self::value('literal', ReaSeal::LABEL, null, false)]])),
            'private'
        );
        $this->assertFalse(
            ReaSealState::stored(self::item([ReaSeal::TERM => [self::value('literal', 'Hecho a mano')]])),
            'another text'
        );
        $this->assertFalse(ReaSealState::stored(self::item([ReaSeal::TERM => [
            self::value('literal', ReaSeal::LABEL),
            self::value('literal', ReaSeal::LABEL),
        ]])), 'twice');
    }
}
