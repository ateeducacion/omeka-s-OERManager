<?php

namespace OERManager\ColumnType;

use Laminas\View\Renderer\PhpRenderer;
use Omeka\Api\Representation\AbstractEntityRepresentation;
use Omeka\Api\Representation\ItemRepresentation;
use OERManager\Service\Governance\GovernanceColumns;
use OERManager\Service\Seal\ReaSealState;

/**
 * Columna «Licencia» (dcterms:license, ADR-0019) con «Sin licencia» cuando falta.
 * Property fija: se puede añadir desde el selector de columnas sin configurar
 * nada (TASK-042).
 *
 * TASK-085: the REA seal is derived mainly from the licence, so its icon sits
 * here (owner, 2026-12-06), when the row stores it: read from the values the
 * row already holds, no query per row.
 */
class Licence extends GovernanceValue
{
    protected const COLUMN = GovernanceColumns::LICENCE;

    public function renderContent(PhpRenderer $view, AbstractEntityRepresentation $resource, array $data): ?string
    {
        $html = parent::renderContent($view, $resource, $data);
        if (null === $html || !$resource instanceof ItemRepresentation || !ReaSealState::stored($resource)) {
            return $html;
        }
        return $html . ' ' . $view->partial('oer-manager/common/rea-seal-icon');
    }
}
