<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\ReaState;
use PHPUnit\Framework\TestCase;

final class ReaStateTest extends TestCase
{
    private static function s(?string $status, bool $public): ReaState
    {
        return new ReaState(1, 'lrmi:LearningResource', [9], $status, $public, 3);
    }

    public function testStatesFollowWorkflowStatus(): void
    {
        $this->assertSame(ReaState::DRAFT, self::s(null, false)->state());
        $this->assertSame(ReaState::PROPOSED, self::s('Propuesto', false)->state());
        $this->assertSame(ReaState::REJECTED, self::s('Rechazado', false)->state());
        $this->assertSame(ReaState::DISCARDED, self::s('Descartado', false)->state());
        $this->assertSame(ReaState::DISCARDED, self::s('Descartado', true)->state());
        $this->assertSame(ReaState::PUBLISHED, self::s('Publicado', true)->state());
        // Publicado but private is incoherent: still the curator's, like Publicado.
        $this->assertSame(ReaState::PUBLISHED, self::s('Publicado', false)->state());
        $this->assertSame(ReaState::OUT_OF_FLOW, self::s(null, true)->state());
        $this->assertSame(ReaState::OUT_OF_FLOW, self::s('Propuesto', true)->state());
    }

    public function testStatusIsNormalised(): void
    {
        $this->assertSame('Propuesto', (new ReaState(1, null, [], 'Propuesto', false, null))->status);
        $this->assertSame('Propuesto', (new ReaState(1, null, [], "  Propuesto \n", false, null))->status);
        $this->assertNull((new ReaState(1, null, [], '', false, null))->status);
    }

    public function testNoneIsNotGovernedAndHasNoId(): void
    {
        $none = ReaState::none();
        $this->assertNull($none->id);
        $this->assertFalse($none->governed(9));
        $this->assertFalse($none->governed(null));
    }

    public function testGovernedDelegatesToThePredicate(): void
    {
        $this->assertTrue(self::s(null, false)->governed(9));
        $this->assertFalse(self::s(null, false)->governed(4));
        $this->assertTrue(self::s('Propuesto', false)->governed(4));
    }
}
