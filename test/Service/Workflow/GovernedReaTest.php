<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\GovernedRea;
use PHPUnit\Framework\TestCase;

/** Spec §4: class AND (REA site OR status); the class alone when no REA site. */
final class GovernedReaTest extends TestCase
{
    public function testLearningResourceInTheReaSiteIsGoverned(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [5, 9], false, 9));
    }

    public function testLearningResourceOfAnotherSiteIsNotGoverned(): void
    {
        $this->assertFalse(GovernedRea::is('lrmi:LearningResource', [5], false, 9));
    }

    public function testAStatusKeepsAReaGovernedOutsideTheSite(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [], true, 9));
    }

    public function testOtherClassesAreNeverGoverned(): void
    {
        $this->assertFalse(GovernedRea::is('schema:CreativeWork', [9], true, 9));
        $this->assertFalse(GovernedRea::is(null, [9], true, 9));
    }

    public function testWithoutReaSiteTheClassAloneDecides(): void
    {
        $this->assertTrue(GovernedRea::is('lrmi:LearningResource', [], false, null));
        $this->assertFalse(GovernedRea::is('dctype:Text', [], false, null));
    }
}
