<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Governance;

use OERManager\Service\Governance\CustomVocabEntries;
use Omeka\Api\Manager;
use Omeka\Api\Response;
use PHPUnit\Framework\TestCase;

/** TASK-095: the reader the licences, publishers and resource types share. */
final class CustomVocabEntriesTest extends TestCase
{
    /** @return list<array<string,string>> */
    private function entries(string $type, ?array $uris, ?array $terms): array
    {
        $vocab = new class ($type, $uris, $terms) {
            public function __construct(private string $type, private ?array $uris, private ?array $terms)
            {
            }
            public function type(): string
            {
                return $this->type;
            }
            public function listUriLabels(): ?array
            {
                return $this->uris;
            }
            public function listTerms(): ?array
            {
                return $this->terms;
            }
        };
        $api = $this->createMock(Manager::class);
        $api->expects($this->once())->method('read')->with('custom_vocabs', 7)->willReturn(new Response($vocab));
        return (new CustomVocabEntries($api))(7);
    }

    public function testUrisKeepTheirLabelOnlyWhenTheyHaveOne(): void
    {
        $this->assertSame(
            [['uri' => 'https://e.org/by', 'label' => 'CC BY'], ['uri' => 'https://e.org/x'], ['uri' => 'https://e.org/y']],
            $this->entries('uri', ['https://e.org/by' => 'CC BY', 'https://e.org/x' => null, 'https://e.org/y' => ''], null)
        );
    }

    public function testTermsAreValues(): void
    {
        $this->assertSame(
            [['value' => 'Documento'], ['value' => '2030']],
            $this->entries('literal', null, ['Documento', 2030])
        );
    }

    public function testAVocabularyOfItemsHasNoEntries(): void
    {
        $this->assertSame([], $this->entries('resource', null, null));
    }
}
