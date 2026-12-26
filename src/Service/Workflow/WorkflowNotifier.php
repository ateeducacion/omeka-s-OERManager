<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Service\GovernanceSettings;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;
use Omeka\Settings\Settings;

/**
 * E-mail notices of the workflow (TASK-110, ADR-0050): a proposal to the team's
 * addresses, a rejection or a publication to the REA's owner. Off until the
 * administrator turns it on. Called by the two controllers that serve a person,
 * never by an import or a job, after the transition is stored: whatever fails
 * here is logged by its class and changes nothing. Not final so tests can stub it.
 */
class WorkflowNotifier
{
    /**
     * @param \Closure(string, string, string):void $send address, subject, plain text
     * @param \Closure(string):string $translate
     * @param \Closure(string, ItemRepresentation):?string $link absolute URL of `queue`, `mine` or `public`
     * @param \Closure(\Throwable):void $log
     */
    public function __construct(
        private readonly ApiManager $api,
        private readonly Settings $settings,
        private readonly \Closure $send,
        private readonly \Closure $translate,
        private readonly \Closure $link,
        private readonly \Closure $log
    ) {
    }

    /** @param int|null $actorId who made the transition: nobody is told what they have just done */
    public function notify(string $action, int $itemId, ?int $actorId): void
    {
        if (!in_array($action, [WorkflowEvent::PROPOSE, WorkflowEvent::REJECT, WorkflowEvent::PUBLISH], true)) {
            return;
        }
        if (!$this->settings->get(GovernanceSettings::MAIL_NOTICES)) {
            return;
        }
        try {
            $item = $this->api->read('items', $itemId)->getContent();
            $to = WorkflowEvent::PROPOSE === $action
                ? GovernanceSettings::parseAddresses($this->settings->get(GovernanceSettings::MAIL_TEAM))
                : $this->owner($item, $actorId);
            if ([] === $to) {
                return;
            }
            $subject = $this->subject($action, $item);
            $body = $this->body($action, $item);
        } catch (\Throwable $e) {
            ($this->log)($e);
            return;
        }
        // One message each: no address is shown to the others, and a failure does not stop the rest.
        foreach ($to as $address) {
            try {
                ($this->send)($address, $subject, $body);
            } catch (\Throwable $e) {
                ($this->log)($e);
            }
        }
    }

    /** @return list<string> */
    private function owner(ItemRepresentation $item, ?int $actorId): array
    {
        $owner = $item->owner();
        return null === $owner || (int) $owner->id() === $actorId || !$owner->isActive() ? [] : [$owner->email()];
    }

    private function subject(string $action, ItemRepresentation $item): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', (string) $item->displayTitle()));
        return sprintf(($this->translate)(match ($action) {
            WorkflowEvent::PROPOSE => 'Nueva propuesta: %s', // @translate
            WorkflowEvent::REJECT => 'Tu recurso necesita cambios: %s', // @translate
            default => 'Tu recurso ya está publicado: %s', // @translate
        }), mb_strimwidth($title, 0, 120, '…'));
    }

    private function body(string $action, ItemRepresentation $item): string
    {
        // phpcs:disable Generic.Files.LineLength.TooLong -- one msgid for the catalogue
        $lines = [sprintf(($this->translate)(match ($action) {
            WorkflowEvent::PROPOSE => 'Hay una propuesta nueva para revisar: «%s».', // @translate
            WorkflowEvent::REJECT => 'El equipo curador ha revisado «%s» y pide cambios antes de publicar.', // @translate
            default => 'El equipo curador ha publicado «%s». Ya se puede ver en el catálogo.', // @translate
        }), (string) $item->displayTitle())];
        // phpcs:enable Generic.Files.LineLength.TooLong
        if (WorkflowEvent::REJECT === $action) {
            $reason = implode(' — ', array_map(
                static fn ($value): string => trim((string) $value->value()),
                (array) $item->value(WorkflowStatus::NOTE_TERM, ['all' => true, 'default' => []])
            ));
            if ('' !== $reason) {
                $lines[] = sprintf(($this->translate)('Motivo: %s'), $reason); // @translate
            }
        }
        $link = ($this->link)(match ($action) {
            WorkflowEvent::PROPOSE => 'queue',
            WorkflowEvent::REJECT => 'mine',
            default => 'public',
        }, $item);
        if (null !== $link) {
            $lines[] = $link;
        }
        $lines[] = ($this->translate)('Este mensaje es automático.'); // @translate
        return implode("\n\n", $lines) . "\n";
    }
}
