<?php

declare(strict_types=1);

namespace OERManager\Test\Service\Workflow;

use OERManager\Service\Workflow\OwnerView;
use OERManager\Service\Workflow\WorkflowStatus;
use PHPUnit\Framework\TestCase;

final class OwnerViewTest extends TestCase
{
    public function testEveryStateIsExplainedToItsOwner(): void
    {
        $states = [null, WorkflowStatus::PROPOSED, WorkflowStatus::REJECTED, WorkflowStatus::DISCARDED, WorkflowStatus::PUBLISHED];
        foreach ($states as $status) {
            foreach ([true, false] as $isPublic) {
                $badge = WorkflowStatus::pageBadge($status, $isPublic);
                $this->assertNotSame('', OwnerView::explanation($badge), (string) $badge);
            }
        }
        // In the list, a rejected or discarded REA shows its reason instead.
        $this->assertSame('', OwnerView::brief('rejected'));
        $this->assertSame('Sin proponer todavía', OwnerView::brief('draft'));
        $this->assertSame('', OwnerView::explanation(null));
    }

    /** A withdrawn proposal is a Borrador with a note: it is changed, not continued. */
    public function testAWithdrawnProposalIsModified(): void
    {
        $this->assertSame('Continuar', OwnerView::step('draft', false));
        $this->assertSame('Modificar', OwnerView::step('draft', true));
        $this->assertSame('Corregir', OwnerView::step('rejected', true));
        $this->assertStringStartsWith('Has retirado', OwnerView::explanation('draft', true));
        $this->assertStringStartsWith('Aún no', OwnerView::explanation('draft'));
    }
}
