<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Service\GovernanceSettings;
use Omeka\Settings\Settings;

/**
 * TASK-088, TASK-098: what a person declares when proposing a REA (ADR-0040).
 *
 * The text is a setting, written on the configuration page: the module holds
 * none. Without it nothing is asked and nothing is recorded, and that page
 * says so.
 *
 * The version is computed from the text, so it cannot be forgotten: the forms
 * send the version the person read, and the server refuses any other, so
 * nobody accepts a text they did not see. The text is shown and recorded as
 * written, never translated: the record must be what was accepted.
 */
final class ResponsibleDeclaration
{
    /** Tells the record apart from the curation events, also in `dcterms:provenance` (ADR-0015). */
    public const MARKER = 'OERManager/responsible-declaration/1';

    public const ERROR = 'declaration_required';

    private function __construct(private readonly string $text)
    {
    }

    public static function from(Settings $settings): self
    {
        return new self(GovernanceSettings::parseDeclaration($settings->get(GovernanceSettings::DECLARATION_TEXT)));
    }

    /** Whether what a form posted lets the proposal go on: the acceptance of this text, or no text to accept. */
    public function accepts(mixed $posted): bool
    {
        return '' === $this->text || $this->version() === $posted;
    }

    /** The whole accepted text, as it is recorded; null without a text. */
    public function record(): ?string
    {
        return '' === $this->text
            ? null
            : 'Declaración responsable aceptada (' . $this->version() . ")\n" . $this->text;
    }

    /** @return array{version:string,text:string}|null what the forms show; null without a text */
    public function forForm(): ?array
    {
        return '' === $this->text ? null : ['version' => $this->version(), 'text' => $this->text];
    }

    private function version(): string
    {
        return substr(hash('sha256', $this->text), 0, 12);
    }
}
