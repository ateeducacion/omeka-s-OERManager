<?php

declare(strict_types=1);

namespace OERManager\Service\Workflow;

use OERManager\Service\Curation\CurationWriter;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;

/**
 * Lee y escribe el estado del flujo autor→curador (RF-016, ADR-0018; estados y
 * transiciones de ADR-0023 §2, TASK-067) sobre un item. Las guardas son las
 * de `WorkflowStatus`; quién puede pedir cada transición lo decide el ACL
 * (`Permissions\ReaAcl`), y sobre qué item, el permiso nativo de edición,
 * que `$api->update()` aplica por sí mismo.
 *
 * Cada valor de `curation:status` que se escribe lleva su value annotation
 * (ADR-0002): `dcterms:contributor`, `dcterms:modified` con la misma marca de
 * microsegundos que el re-catalogador y `dcterms:provenance`. Así «Publicado»
 * dice quién publicó y cuándo, en vez de borrarse como antes.
 *
 * Revisión de seguridad (TASK-067): estado, motivo y anotación se escriben
 * PRIVADOS — el API público no debe enseñar el nombre de quien publicó ni el
 * motivo de un rechazo —, y la escritura corre dentro del flag de
 * `StatusGuard`, el único camino (con global_admin) que puede cambiarlos.
 */
final class WorkflowService
{
    /** Prefijo legible de la procedencia anotada en cada estado. */
    public const PROVENANCE = 'OERManager flujo: %s';

    public function __construct(
        private readonly ApiManager $api,
        private readonly CurationWriter $writer,
        private readonly WorkflowScope $scope = new WorkflowScope()
    ) {
    }

    public function statusOf(ItemRepresentation $item): ?string
    {
        $value = $item->value(WorkflowStatus::STATUS_TERM);
        return null === $value ? null : WorkflowStatus::normalize((string) $value->value());
    }

    /**
     * Borrador o Rechazado → Propuesto. Limpia `curation:note` para que el
     * motivo de un rechazo previo no sobreviva a una nueva propuesta (spec §4
     * de TASK-037). No toca la visibilidad.
     *
     * TASK-088: `$declaration` is the text of the responsible declaration the
     * person accepted (ResponsibleDeclaration::record()), recorded with the
     * transition. The caller requires it from people; the lot import proposes
     * without one, and none is recorded.
     *
     * `$reply` is what the proposer answers to the curator after a rejection
     * (ADR-0044): it stays in the transition's own event.
     *
     * @return array{updated:bool, status?:string, error?:string}
     */
    public function propose(
        ItemRepresentation $item,
        string $contributor,
        ?string $declaration = null,
        string $reply = ''
    ): array {
        if (!WorkflowStatus::canPropose($this->statusOf($item), (bool) $item->isPublic())) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::PROPOSE,
            $item,
            WorkflowStatus::PROPOSED,
            null,
            null,
            $contributor,
            $declaration,
            WorkflowReason::cut($reply)
        );
    }

    public const WITHDRAWN_NOTE = 'Propuesta retirada por quien la propuso.'; // @translate

    /**
     * «Retirar propuesta» (ADR-0026 §8): Propuesto → Borrador, still private.
     * Borrador carries no status, so who withdrew and when are annotated on
     * a `curation:note`, which «Proponer» clears again.
     *
     * @return array{updated:bool, status?:?string, error?:string}
     */
    public function withdraw(ItemRepresentation $item, string $contributor): array
    {
        if (!WorkflowStatus::canWithdraw($this->statusOf($item))) {
            return self::invalid();
        }
        $statusPropertyId = $this->writer->propertyId(WorkflowStatus::STATUS_TERM);
        $notePropertyId = $this->writer->propertyId(WorkflowStatus::NOTE_TERM);
        if (null === $statusPropertyId || null === $notePropertyId) {
            return ['updated' => false, 'error' => 'missing_property'];
        }
        $note = $this->literal($notePropertyId, self::WITHDRAWN_NOTE);
        $now = $this->writer->stamp();
        $note['@annotation'] = $this->writer->annotation(
            $contributor,
            $now,
            sprintf(self::PROVENANCE, 'retirada')
        );
        $data = [WorkflowStatus::STATUS_TERM => [], WorkflowStatus::NOTE_TERM => [$note]];
        $event = $this->eventValue(
            WorkflowEvent::build(WorkflowEvent::WITHDRAW, $this->statusOf($item), null),
            $contributor,
            $now
        );
        if (null !== $event) {
            $data['dcterms:provenance'] = [$event];
        }
        $this->scope->run(
            (int) $item->id(),
            fn () => $this->writer->commit((int) $item->id(), [$statusPropertyId, $notePropertyId], $data)
        );
        return ['updated' => true, 'status' => null];
    }

    /** @return array{updated:bool, status?:string, error?:string} */
    public function reject(ItemRepresentation $item, WorkflowReason $reason, string $contributor): array
    {
        if (!WorkflowStatus::canReject($this->statusOf($item))) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::REJECT,
            $item,
            WorkflowStatus::REJECTED,
            $reason,
            null,
            $contributor
        );
    }

    /**
     * Descartado: no publicable como REA. Pasa a privado, para no quedarse
     * como «Público sin publicar» para siempre.
     *
     * @return array{updated:bool, status?:string, error?:string}
     */
    public function discard(ItemRepresentation $item, WorkflowReason $reason, string $contributor): array
    {
        if (!WorkflowStatus::canDiscard($this->statusOf($item))) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::DISCARD,
            $item,
            WorkflowStatus::DISCARDED,
            $reason,
            false,
            $contributor
        );
    }

    /** Descartado → Propuesto (sigue privado). @return array{updated:bool, status?:string, error?:string} */
    public function reopen(ItemRepresentation $item, string $contributor): array
    {
        if (!WorkflowStatus::canReopen($this->statusOf($item))) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::REOPEN,
            $item,
            WorkflowStatus::PROPOSED,
            null,
            null,
            $contributor
        );
    }

    /**
     * Propuesto (o público fuera del flujo) → Publicado y público. El gate de
     * integridad lo aplica el controlador antes de llamar aquí.
     *
     * @return array{updated:bool, status?:string, error?:string}
     */
    public function publish(ItemRepresentation $item, string $contributor): array
    {
        if (!WorkflowStatus::canPublish($this->statusOf($item), (bool) $item->isPublic())) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::PUBLISH,
            $item,
            WorkflowStatus::PUBLISHED,
            null,
            true,
            $contributor
        );
    }

    /**
     * «Despublicar»: Publicado (o cualquier REA público) → Propuesto y
     * privado, con motivo. Vuelve a la cola.
     *
     * @return array{updated:bool, status?:string, error?:string}
     */
    public function unpublish(ItemRepresentation $item, string $reason, string $contributor): array
    {
        if (!WorkflowStatus::canUnpublish($this->statusOf($item), (bool) $item->isPublic())) {
            return self::invalid();
        }
        return $this->transition(
            WorkflowEvent::UNPUBLISH,
            $item,
            WorkflowStatus::PROPOSED,
            WorkflowReason::literal($reason),
            false,
            $contributor
        );
    }

    /**
     * ⚠️ TRAMPA CRÍTICA (incidente 2026-06-25, skill rdf-curation):
     * `$api->update(..., ['isPartial' => true])` con **valores** de propiedades
     * NO es por-propiedad — `ValueHydrator` recorre la colección PLANA de
     * TODOS los valores del item y borra los no reutilizados. Pasar solo
     * `curation:status`/`curation:note` en `$data` sin más borraría título,
     * descripción, alineamiento curricular y todo lo demás. Patrón correcto
     * (el de `CurationWriter::commit()`): limpiar SOLO las properties que se
     * tocan vía `clear_property_values` y anexar con
     * `'collectionAction' => 'append'`. La visibilidad (`o:is_public`) no es
     * un valor RDF y viaja en el mismo payload.
     *
     * @param WorkflowReason|null $note null = clear `curation:note`
     * @param bool|null $isPublic null = no tocar la visibilidad
     * @param string|null $declaration the accepted responsible declaration, recorded (TASK-088)
     * @param string $reply the proposer's answer, kept in the event only (ADR-0044)
     * @return array{updated:bool, status?:string, error?:string}
     */
    private function transition(
        string $action,
        ItemRepresentation $item,
        string $status,
        ?WorkflowReason $note,
        ?bool $isPublic,
        string $contributor,
        ?string $declaration = null,
        string $reply = ''
    ): array {
        $statusPropertyId = $this->writer->propertyId(WorkflowStatus::STATUS_TERM);
        if (null === $statusPropertyId) {
            // Sin la property no hay dónde escribir el estado: no dejar el
            // item a medias (mismo criterio que CurationWriter::eventValue()).
            return ['updated' => false, 'error' => 'missing_property'];
        }
        $provenancePropertyId = null !== $declaration ? $this->writer->propertyId('dcterms:provenance') : null;
        if (null !== $declaration && null === $provenancePropertyId) {
            return ['updated' => false, 'error' => 'missing_property'];
        }
        $now = $this->writer->stamp();
        $clear = [$statusPropertyId];
        $statusValue = $this->literal($statusPropertyId, $status);
        $statusValue['@annotation'] = $this->writer->annotation(
            $contributor,
            $now,
            sprintf(self::PROVENANCE, $status)
        );
        $data = [WorkflowStatus::STATUS_TERM => [$statusValue]];
        $notePropertyId = $this->writer->propertyId(WorkflowStatus::NOTE_TERM);
        if (null !== $notePropertyId) {
            $clear[] = $notePropertyId;
            $data[WorkflowStatus::NOTE_TERM] = null === $note ? [] : $note->noteValues($notePropertyId);
        }
        if (null !== $provenancePropertyId) {
            // Appended, never cleared: the status annotation goes with the next
            // transition, and each new proposal keeps its own acceptance.
            $record = $this->literal($provenancePropertyId, $declaration);
            $record['@annotation'] = $this->writer->annotation($contributor, $now, ResponsibleDeclaration::MARKER);
            $data['dcterms:provenance'] = [$record];
        }
        $detail = null === $note ? $reply : implode(' — ', array_filter([$note->text, $note->detail]));
        $event = $this->eventValue(
            WorkflowEvent::build($action, $this->statusOf($item), $status, $detail),
            $contributor,
            $now
        );
        if (null !== $event) {
            $data['dcterms:provenance'][] = $event;
        }
        if (null !== $isPublic) {
            $data['o:is_public'] = $isPublic;
        }
        $this->scope->run((int) $item->id(), fn () => $this->writer->commit((int) $item->id(), $clear, $data));
        return ['updated' => true, 'status' => $status];
    }

    /**
     * The transition's own record (ADR-0044): appended, never cleared. Null when
     * the installation lacks the properties: no trace is better than half of
     * one, as in CurationWriter::eventValue().
     *
     * @param array{v:int,action:string,from:string,to:string,detail:string} $payload
     * @return array<string,mixed>|null
     */
    private function eventValue(array $payload, string $contributor, string $when): ?array
    {
        $propertyId = $this->writer->propertyId('dcterms:provenance');
        $annotation = $this->writer->annotationValues([
            'dcterms:contributor' => $contributor,
            'dcterms:modified' => $when,
            'dcterms:provenance' => WorkflowEvent::MARKER,
            'dcterms:replaces' => WorkflowEvent::encode($payload),
        ]);
        if (null === $propertyId || !isset($annotation['dcterms:replaces'])) {
            return null;
        }
        return $this->literal($propertyId, WorkflowEvent::summary($payload)) + ['@annotation' => $annotation];
    }

    /** @return array{type:string, property_id:int, '@value':string, is_public:false} */
    private function literal(int $propertyId, string $value): array
    {
        return [
            'type' => 'literal',
            'property_id' => $propertyId,
            '@value' => $value,
            'is_public' => false,
        ];
    }

    /** @return array{updated:false, error:string} */
    private static function invalid(): array
    {
        return ['updated' => false, 'error' => 'invalid_transition'];
    }
}
