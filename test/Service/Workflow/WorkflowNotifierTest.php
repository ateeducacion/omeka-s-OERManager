<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\GovernanceSettings;
use OERManager\Service\Workflow\WorkflowNotifier;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Settings\Settings;
use PHPUnit\Framework\TestCase;

/** TASK-110, ADR-0050: who is told of a transition, and that a failure never reaches the caller. */
final class WorkflowNotifierTest extends TestCase
{
    /** @var list<array{string,string,string}> */
    private array $sent = [];
    /** @var list<string> */
    private array $logged = [];
    private array $failing = [];
    private bool $ownerActive = true;
    private ?string $publicUrl = 'https://example.org/s/rea/item/7';

    private function notifier(array $settings, bool $readable = true): WorkflowNotifier
    {
        $stored = new Settings();
        foreach ($settings as $key => $value) {
            $stored->set($key, $value);
        }
        $owner = new class ($this->ownerActive) {
            public function __construct(private bool $active)
            {
            }
            public function id(): int
            {
                return 5;
            }
            public function email(): string
            {
                return 'author@example.org';
            }
            public function isActive(): bool
            {
                return $this->active;
            }
        };
        $note = static fn (string $text) => new class ($text) {
            public function __construct(private string $text)
            {
            }
            public function value(): string
            {
                return $this->text;
            }
        };
        $item = $this->createMock(ItemRepresentation::class);
        $item->method('displayTitle')->willReturn("Fracciones\ny decimales");
        $item->method('owner')->willReturn($owner);
        $item->method('value')->willReturn([$note('Falta la licencia'), $note('Página 3')]);
        $response = new class ($item) {
            public function __construct(private object $item)
            {
            }
            public function getContent(): object
            {
                return $this->item;
            }
        };
        $api = $this->createMock(ApiManager::class);
        $readable
            ? $api->method('read')->willReturn($response)
            : $api->method('read')->willThrowException(new \RuntimeException('gone'));

        return new WorkflowNotifier(
            $api,
            $stored,
            function (string $to, string $subject, string $body): void {
                if (in_array($to, $this->failing, true)) {
                    throw new \RuntimeException('smtp');
                }
                $this->sent[] = [$to, $subject, $body];
            },
            static fn (string $text): string => $text,
            fn (string $kind): ?string => 'public' === $kind ? $this->publicUrl : 'https://example.org/' . $kind,
            function (\Throwable $e): void {
                $this->logged[] = $e->getMessage();
            }
        );
    }

    private function on(string $team = "a@example.org\nb@example.org"): array
    {
        return [GovernanceSettings::MAIL_NOTICES => true, GovernanceSettings::MAIL_TEAM => $team];
    }

    public function testNothingIsSentUntilItIsTurnedOn(): void
    {
        $this->notifier([GovernanceSettings::MAIL_TEAM => 'a@example.org'])->notify('propose', 7, 5);
        $this->assertSame([], $this->sent);
    }

    public function testAProposalGoesToEachAddressOfTheTeam(): void
    {
        $this->notifier($this->on())->notify('propose', 7, 5);
        $this->assertSame(['a@example.org', 'b@example.org'], array_column($this->sent, 0));
        $this->assertSame('Nueva propuesta: Fracciones y decimales', $this->sent[0][1]);
        $this->assertStringContainsString('https://example.org/queue', $this->sent[0][2]);
    }

    public function testARejectionTellsTheOwnerTheReason(): void
    {
        $this->notifier($this->on())->notify('reject', 7, 9);
        $this->assertSame('author@example.org', $this->sent[0][0]);
        $this->assertStringContainsString('Motivo: Falta la licencia — Página 3', $this->sent[0][2]);
        $this->assertStringContainsString('https://example.org/mine', $this->sent[0][2]);
    }

    public function testAPublicationLinksThePublicPageWhenThereIsOne(): void
    {
        $this->notifier($this->on())->notify('publish', 7, 9);
        $this->publicUrl = null;
        $this->notifier($this->on())->notify('publish', 7, 9);
        $this->assertStringContainsString('https://example.org/s/rea/item/7', $this->sent[0][2]);
        $this->assertStringNotContainsString('http', $this->sent[1][2]);
    }

    public function testNobodyIsToldWhatTheyDidAndOtherTransitionsAreSilent(): void
    {
        $this->notifier($this->on())->notify('publish', 7, 5);
        $this->notifier($this->on())->notify('discard', 7, 9);
        $this->ownerActive = false;
        $this->notifier($this->on())->notify('publish', 7, 9);
        $this->notifier($this->on(''))->notify('propose', 7, 5);
        $this->assertSame([], $this->sent);
    }

    public function testAFailureIsLoggedAndTheOthersStillArrive(): void
    {
        $this->failing = ['a@example.org'];
        $this->notifier($this->on())->notify('propose', 7, 5);
        $this->assertSame(['b@example.org'], array_column($this->sent, 0));
        $this->notifier($this->on(), false)->notify('propose', 7, 5);
        $this->assertSame(['smtp', 'gone'], $this->logged);
    }

    public function testOnlyValidAddressesAreKept(): void
    {
        $this->assertSame(
            ['a@example.org', 'b@example.org'],
            GovernanceSettings::parseAddresses("a@example.org, nope;b@example.org\na@example.org")
        );
        $this->assertSame([], GovernanceSettings::parseAddresses(null));
        $this->assertCount(20, GovernanceSettings::parseAddresses(
            implode(' ', array_map(static fn (int $i): string => "u$i@example.org", range(1, 30)))
        ));
    }
}
