<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * What the state of a REA means for the person who proposed it (TASK-099,
 * ADR-0042): a few words for the list and a sentence for the drawer, which
 * says who acts next. Pure; the keys are those of WorkflowStatus::pageBadge().
 */
final class OwnerView
{
    /** @var array<string, string> badge => the line under the state in the list */
    private const BRIEF = [
        'draft' => 'Sin proponer todavía', // @translate
        'proposed' => 'El equipo curador lo está revisando', // @translate
        'published' => 'Visible en el sitio público', // @translate
        'published_private' => 'No se ve en el sitio público', // @translate
        'out_of_flow' => 'Pendiente de que el equipo curador lo confirme', // @translate
    ];

    /** @var array<string, string> badge => the sentence of the drawer */
    private const EXPLANATION = [
        'draft' => 'Aún no lo has propuesto. Complétalo y proponlo para revisión.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'proposed' => 'Está en revisión y no se puede cambiar. Si necesitas corregir algo, retira la propuesta.', // @translate
        'rejected' => 'El equipo curador lo ha devuelto. Corrígelo y vuelve a proponerlo.', // @translate
        'discarded' => 'No se publicará. Solo el equipo curador puede reabrirlo.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'published' => 'Publicado y visible para todo el mundo. Los cambios los hace el equipo curador.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'published_private' => 'Consta como publicado, pero no se ve en el sitio público. Lo tiene que revisar el equipo curador.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        'out_of_flow' => 'Es público sin haber pasado por la revisión. El equipo curador decidirá si lo confirma.', // @translate
    ];

    public static function brief(?string $badge): string
    {
        return self::BRIEF[(string) $badge] ?? '';
    }

    /**
     * The label of the wizard's link. A withdrawn proposal is a Borrador with
     * a note (WorkflowService::withdraw(); «Proponer» clears it): its owner
     * comes back to change it, not to finish it.
     */
    public static function step(?string $badge, bool $hasNote): string
    {
        return match (true) {
            'rejected' === $badge => 'Corregir', // @translate
            $hasNote => 'Modificar', // @translate
            default => 'Continuar', // @translate
        };
    }

    public static function explanation(?string $badge, bool $hasNote = false): string
    {
        if ('draft' === $badge && $hasNote) {
            return 'Has retirado la propuesta. Modifica lo que necesites y vuelve a proponerlo.'; // @translate
        }
        return self::EXPLANATION[(string) $badge] ?? '';
    }
}
