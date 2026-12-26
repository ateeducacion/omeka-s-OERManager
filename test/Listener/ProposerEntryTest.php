<?php

declare(strict_types=1);

namespace OERManager\Test\Listener;

use OERManager\Listener\ProposerEntry;
use PHPUnit\Framework\TestCase;

final class ProposerEntryTest extends TestCase
{
    public function testOnlyTheDashboardIsReplacedAndOnlyForAProposer(): void
    {
        foreach ([null, '', 'https://example.org/omeka/admin', 'https://example.org/omeka/admin/'] as $target) {
            $this->assertTrue(ProposerEntry::replacesTarget('rea_proponente', $target, '/omeka/admin'));
            $this->assertFalse(ProposerEntry::replacesTarget('rea_curador', $target, '/omeka/admin'));
        }
        foreach (['/item/7', '?from=mail', '/?from=mail'] as $rest) {
            $target = 'https://example.org/omeka/admin' . $rest;
            $this->assertFalse(ProposerEntry::replacesTarget('rea_proponente', $target, '/omeka/admin'), $target);
        }
        $this->assertFalse(ProposerEntry::replacesTarget(null, null, '/omeka/admin'));
    }

    public function testTheMasterViewIsAMistakeOnlyWithoutItsPrivilege(): void
    {
        $proposer = static fn (string $privilege): bool => 'my-proposals' === $privilege;
        $everything = static fn (): bool => true;
        $nothing = static fn (): bool => false;

        $this->assertTrue(ProposerEntry::isMistakenMasterView('admin/oer-manager', 'index', $proposer));
        $this->assertFalse(ProposerEntry::isMistakenMasterView('admin/oer-manager', 'index', $everything));
        $this->assertFalse(ProposerEntry::isMistakenMasterView('admin/oer-manager', 'index', $nothing));
        $this->assertFalse(ProposerEntry::isMistakenMasterView('admin/oer-manager', 'config', $proposer));
        $this->assertFalse(ProposerEntry::isMistakenMasterView('admin/item', 'index', $proposer));
    }
}
