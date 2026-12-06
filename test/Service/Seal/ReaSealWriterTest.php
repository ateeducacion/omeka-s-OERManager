<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Seal;

use OERManager\Service\DerivedValueWriter;
use OERManager\Service\Seal\ReaSeal;
use OERManager\Service\Seal\ReaSealWriter;
use PHPUnit\Framework\TestCase;

final class ReaSealWriterTest extends TestCase
{
    private const BY_SA = 'https://creativecommons.org/licenses/by-sa/4.0/';
    private const BY_NC = 'https://creativecommons.org/licenses/by-nc/4.0/';

    /** @var list<object> values the writer created */
    private array $created = [];
    private object $sealProperty;

    protected function setUp(): void
    {
        $this->sealProperty = $this->member(ReaSeal::TERM);
    }

    private function writer(bool $installed = true): ReaSealWriter
    {
        return new ReaSealWriter(
            fn (): ?object => $installed ? $this->sealProperty : null,
            function (): object {
                $value = new class {
                    public $resource;
                    public $property;
                    public $type;
                    public $value;
                    public $isPublic;
                    public function setResource($r)
                    {
                        $this->resource = $r;
                    }
                    public function setProperty($p)
                    {
                        $this->property = $p;
                    }
                    public function setType($t)
                    {
                        $this->type = $t;
                    }
                    public function setValue($v)
                    {
                        $this->value = $v;
                    }
                    public function setIsPublic($p)
                    {
                        $this->isPublic = $p;
                    }
                    public function getProperty()
                    {
                        return $this->property;
                    }
                    public function getType()
                    {
                        return $this->type;
                    }
                    public function getValue()
                    {
                        return $this->value;
                    }
                    public function getUri()
                    {
                        return null;
                    }
                    public function getValueResource()
                    {
                        return null;
                    }
                    public function isPublic()
                    {
                        return $this->isPublic;
                    }
                };
                $this->created[] = $value;
                return $value;
            }
        );
    }

    /** A property or resource class entity: `getVocabulary()->getPrefix()` and `getLocalName()`. */
    private function member(string $term): object
    {
        [$prefix, $local] = explode(':', $term);
        $vocabulary = new class ($prefix) {
            public function __construct(private string $p)
            {
            }
            public function getPrefix()
            {
                return $this->p;
            }
        };
        return new class ($vocabulary, $local) {
            public function __construct(private object $v, private string $l)
            {
            }
            public function getVocabulary()
            {
                return $this->v;
            }
            public function getLocalName()
            {
                return $this->l;
            }
        };
    }

    private function collection(array $values): object
    {
        return new class ($values) implements \IteratorAggregate {
            public function __construct(public array $items)
            {
            }
            public function getIterator(): \Iterator
            {
                return new \ArrayIterator($this->items);
            }
            public function add($v)
            {
                $this->items[] = $v;
            }
            public function removeElement($v)
            {
                $this->items = array_values(array_filter($this->items, static fn ($x) => $x !== $v));
            }
        };
    }

    private function resource(?string $class, array $values = [], bool $public = true): object
    {
        $classEntity = null === $class ? null : $this->member($class);
        return new class ($classEntity, $this->collection($values), $public) {
            public function __construct(private $class, private object $values, private bool $public)
            {
            }
            public function isPublic()
            {
                return $this->public;
            }
            public function getResourceClass()
            {
                return $this->class;
            }
            public function getValues()
            {
                return $this->values;
            }
        };
    }

    /**
     * @param array{type?:string, value?:?string, uri?:?string, resource?:?object, public?:bool} $data
     */
    private function value(string $term, array $data): object
    {
        return new class ($this->member($term), $data) {
            public function __construct(private object $p, private array $d)
            {
            }
            public function getProperty()
            {
                return $this->p;
            }
            public function getType()
            {
                return $this->d['type'] ?? 'literal';
            }
            public function getValue()
            {
                return $this->d['value'] ?? null;
            }
            public function getUri()
            {
                return $this->d['uri'] ?? null;
            }
            public function getValueResource()
            {
                return $this->d['resource'] ?? null;
            }
            public function isPublic()
            {
                return $this->d['public'] ?? true;
            }
        };
    }

    private function licence(string $uri, bool $public = true): object
    {
        return $this->value('dcterms:license', ['type' => 'customvocab:2', 'uri' => $uri, 'value' => 'L', 'public' => $public]);
    }

    private function text(string $term, string $text, bool $public = true): object
    {
        return $this->value($term, ['value' => $text, 'public' => $public]);
    }

    private function seal(string $text = ReaSeal::LABEL, bool $public = true): object
    {
        return $this->text(ReaSeal::TERM, $text, $public);
    }

    private function rea(array $values, string $class = 'lrmi:LearningResource'): object
    {
        return $this->resource($class, $values);
    }

    /** @return list<array{0:?string, 1:?string, 2:mixed}> type, text and public flag of the REA's seal values */
    private function sealValues(object $rea): array
    {
        $found = [];
        foreach ($rea->getValues() as $value) {
            if ('additionalType' === $value->getProperty()->getLocalName()) {
                $found[] = [$value->getType(), $value->getValue(), $value->isPublic()];
            }
        }
        return $found;
    }

    /** @return list<object> an open licence, a creator and a rights holder */
    private function qualifying(): array
    {
        return [
            $this->licence(self::BY_SA),
            $this->text('dcterms:creator', 'Ana Pérez'),
            $this->text('dcterms:rightsHolder', 'Ana Pérez'),
        ];
    }

    public function testItIsADerivedValueWriter(): void
    {
        $this->assertInstanceOf(DerivedValueWriter::class, $this->writer());
    }

    public function testAQualifyingReaGainsOnePublicLiteralSeal(): void
    {
        $rea = $this->rea($this->qualifying());
        $this->assertFalse($this->writer()->inSync($rea));
        $this->assertTrue($this->writer()->apply($rea));
        $this->assertSame([['literal', ReaSeal::LABEL, true]], $this->sealValues($rea));
        $this->assertCount(1, $this->created);
        $this->assertSame($rea, $this->created[0]->resource);
        $this->assertSame($this->sealProperty, $this->created[0]->property);
        $this->assertTrue($this->writer()->inSync($rea));
    }

    public function testASealedReaKeepsItsValueUntouched(): void
    {
        $stored = $this->seal();
        $rea = $this->rea([...$this->qualifying(), $stored]);
        $this->assertTrue($this->writer()->inSync($rea));
        $this->assertFalse($this->writer()->apply($rea));
        $this->assertSame([], $this->created);
        $this->assertContains($stored, iterator_to_array($rea->getValues()));
    }

    public function testANonOpenLicenceRemovesTheSeal(): void
    {
        $rea = $this->rea([
            $this->licence(self::BY_NC),
            $this->text('dcterms:creator', 'Ana'),
            $this->text('dcterms:rightsHolder', 'Ana'),
            $this->seal(),
        ]);
        $this->assertFalse($this->writer()->inSync($rea));
        $this->assertTrue($this->writer()->apply($rea));
        $this->assertSame([], $this->sealValues($rea));
        $this->assertSame([], $this->created);
    }

    public function testEachConditionIsNeeded(): void
    {
        [$licence, $creator, $holder] = $this->qualifying();
        foreach ([[$creator, $holder], [$licence, $holder], [$licence, $creator]] as $values) {
            $rea = $this->rea($values);
            $this->assertTrue($this->writer()->inSync($rea), 'no seal is owed');
            $this->assertFalse($this->writer()->apply($rea));
            $this->assertSame([], $this->sealValues($rea));
        }
    }

    public function testHandWrittenValuesAreReplaced(): void
    {
        $rea = $this->rea([
            ...$this->qualifying(),
            $this->seal('REA'),
            $this->value(ReaSeal::TERM, ['type' => 'uri', 'uri' => 'https://example.org/oer']),
        ]);
        $this->assertTrue($this->writer()->apply($rea));
        $this->assertSame([['literal', ReaSeal::LABEL, true]], $this->sealValues($rea));

        $other = $this->rea([$this->seal('REA')]);
        $this->assertTrue($this->writer()->apply($other));
        $this->assertSame([], $this->sealValues($other));
    }

    /** A private copy of the label is not the public seal, and a duplicate is collapsed. */
    public function testAPrivateOrDuplicatedSealIsReplaced(): void
    {
        $rea = $this->rea([...$this->qualifying(), $this->seal(ReaSeal::LABEL, false)]);
        $this->assertTrue($this->writer()->apply($rea));
        $this->assertSame([['literal', ReaSeal::LABEL, true]], $this->sealValues($rea));

        $twice = $this->rea([...$this->qualifying(), $this->seal(), $this->seal()]);
        $this->assertTrue($this->writer()->apply($twice));
        $this->assertCount(1, $this->sealValues($twice));
    }

    /** The seal is public, so only public values may grant it (spec §4). */
    public function testPrivateValuesDoNotCount(): void
    {
        foreach ([
            [$this->licence(self::BY_SA, false), $this->text('dcterms:creator', 'A'), $this->text('dcterms:rightsHolder', 'A')],
            [$this->licence(self::BY_SA), $this->text('dcterms:creator', 'A', false), $this->text('dcterms:rightsHolder', 'A')],
            [$this->licence(self::BY_SA), $this->text('dcterms:creator', 'A'), $this->text('dcterms:rightsHolder', 'A', false)],
            [
                $this->licence(self::BY_SA),
                $this->value('dcterms:creator', ['type' => 'resource:item', 'resource' => $this->resource('foaf:Person', [], false)]),
                $this->text('dcterms:rightsHolder', 'A'),
            ],
        ] as $values) {
            $this->assertFalse($this->writer()->apply($this->rea($values)));
        }
    }

    /** Private values are ignored both ways: a private non-open licence does not block the public open one. */
    public function testOnlyPublicLicencesAreJudged(): void
    {
        $rea = $this->rea([...$this->qualifying(), $this->licence(self::BY_NC, false)]);
        $this->assertTrue($this->writer()->apply($rea));
        $this->assertCount(1, $this->sealValues($rea));
    }

    public function testBlankTextDoesNotCountButUrisAndPublicItemsDo(): void
    {
        $blank = $this->rea([
            $this->licence(self::BY_SA),
            $this->text('dcterms:creator', 'Ana'),
            $this->text('dcterms:rightsHolder', '   '),
        ]);
        $this->assertFalse($this->writer()->apply($blank));

        $linked = $this->rea([
            $this->licence(self::BY_SA),
            $this->value('dcterms:creator', ['type' => 'resource:item', 'resource' => $this->resource('foaf:Person')]),
            $this->value('dcterms:rightsHolder', ['type' => 'uri', 'uri' => 'https://www.gobiernodecanarias.org/educacion/']),
        ]);
        $this->assertTrue($this->writer()->apply($linked));
        $this->assertCount(1, $this->sealValues($linked));
    }

    /** ADR-0019: a licence without URI (a typed label) is not an open licence. */
    public function testALicenceWithoutUriIsNotOpen(): void
    {
        $rea = $this->rea([
            $this->text('dcterms:license', 'CC BY-SA'),
            $this->text('dcterms:creator', 'Ana'),
            $this->text('dcterms:rightsHolder', 'Ana'),
        ]);
        $this->assertFalse($this->writer()->apply($rea));
    }

    public function testOnlyReaAreTouched(): void
    {
        $other = $this->rea([...$this->qualifying(), $this->seal('x')], 'dctype:Text');
        $this->assertTrue($this->writer()->inSync($other));
        $this->assertFalse($this->writer()->apply($other));
        $this->assertSame([['literal', 'x', true]], $this->sealValues($other));
        $this->assertFalse($this->writer()->apply($this->resource(null)));
    }

    public function testWithoutTheSchemaPropertyNothingIsWritten(): void
    {
        $rea = $this->rea($this->qualifying());
        $this->assertFalse($this->writer(false)->apply($rea));
        $this->assertSame([], $this->sealValues($rea));
    }
}
