<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

/**
 * Who may write a governed REA, by workflow state and role, whatever the
 * path (spec 2026-11-27 §5, ADR-0026). Pure: the ACL assertion, the write
 * gate, the write guard and the module's screens all ask it, so the UI never
 * offers what the server refuses. Callers decide whether the item is
 * governed (GovernedRea) and whether a transition's scope covers it.
 */
final class ReaWritePolicy
{
    public const CREATE = 'create';
    public const EDIT = 'edit';
    public const MEDIA = 'media';
    public const DELETE = 'delete';
    public const VISIBILITY = 'visibility';
    public const OWNER = 'owner';
    public const LEAVE = 'leave';
    public const ENTER_PUBLIC = 'enter-public';

    public const STATE = 'state';
    public const PROPOSED = 'proposed';
    public const NOT_OWNER = 'not_owner';
    public const DISCARDED = 'discarded';
    public const ROLE = 'role';
    public const VISIBILITY_CODE = 'visibility';
    public const LEAVE_CODE = 'leave';
    public const ENTER_PUBLIC_CODE = 'enter_public';
    public const OWNER_CODE = 'owner';
    public const DELETE_CODE = 'delete';

    /** @var array<string, string> */
    public const MESSAGES = [
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::STATE => 'Este recurso educativo está en revisión o publicado: solo el equipo curador puede cambiarlo.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::PROPOSED => 'Has propuesto este recurso educativo. Si necesitas cambiarlo, retira la propuesta.', // @translate
        self::NOT_OWNER => 'Solo puedes cambiar los recursos educativos de los que eres propietario.', // @translate
        self::DISCARDED => 'Recurso educativo descartado: no se puede cambiar hasta reabrirlo.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::ROLE => 'Este recurso educativo sigue el flujo de curación: solo lo cambian los perfiles de recursos educativos.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::VISIBILITY_CODE => 'La visibilidad de un recurso educativo la decide el flujo de curación: usa «Confirmar y publicar» o «Despublicar».', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::LEAVE_CODE => 'Solo el equipo curador puede quitar a un recurso educativo su clase o el sitio REA.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::ENTER_PUBLIC_CODE => 'Un ítem público no puede pasar a ser recurso educativo: hazlo privado antes, o pídeselo a un administrador.', // @translate
        self::OWNER_CODE => 'Solo un administrador puede cambiar el propietario de un recurso educativo.', // @translate
        // phpcs:ignore Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        self::DELETE_CODE => 'Solo puedes eliminar tus recursos educativos en borrador; los demás se descartan.', // @translate
    ];

    /** @var list<string> every action this policy knows; anything else is refused for everyone */
    public const ACTIONS = [
        self::CREATE, self::EDIT, self::MEDIA, self::DELETE,
        self::VISIBILITY, self::OWNER, self::LEAVE, self::ENTER_PUBLIC,
    ];

    public static function denial(string $action, ReaState $before, Actor $actor): ?string
    {
        if (!in_array($action, self::ACTIONS, true)) {
            return self::ROLE;
        }
        if (Actor::ADMIN === $actor->kind) {
            return null;
        }
        return match ($action) {
            self::CREATE => Actor::OTHER === $actor->kind ? self::ROLE : null,
            self::EDIT, self::MEDIA => self::edit($before, $actor),
            self::DELETE => self::delete($before, $actor),
            self::VISIBILITY => self::VISIBILITY_CODE,
            self::OWNER => self::OWNER_CODE,
            self::ENTER_PUBLIC => self::ENTER_PUBLIC_CODE,
            self::LEAVE => Actor::CURATOR === $actor->kind ? null : self::LEAVE_CODE,
            default => self::ROLE,
        };
    }

    public static function message(?string $code): string
    {
        return null === $code ? '' : (self::MESSAGES[$code] ?? '');
    }

    private static function edit(ReaState $before, Actor $actor): ?string
    {
        if (Actor::OTHER === $actor->kind) {
            return self::ROLE;
        }
        $state = $before->state();
        if (ReaState::DISCARDED === $state) {
            return self::DISCARDED;
        }
        if (Actor::CURATOR === $actor->kind) {
            return null;
        }
        if (!$actor->owns($before)) {
            return self::NOT_OWNER;
        }
        return match ($state) {
            ReaState::DRAFT, ReaState::REJECTED => null,
            ReaState::PROPOSED => self::PROPOSED,
            default => self::STATE,
        };
    }

    private static function delete(ReaState $before, Actor $actor): ?string
    {
        if (Actor::OTHER === $actor->kind) {
            return self::ROLE;
        }
        if (Actor::CURATOR === $actor->kind) {
            return self::DELETE_CODE;
        }
        if (!$actor->owns($before)) {
            return self::NOT_OWNER;
        }
        return ReaState::DRAFT === $before->state() ? null : self::DELETE_CODE;
    }
}
