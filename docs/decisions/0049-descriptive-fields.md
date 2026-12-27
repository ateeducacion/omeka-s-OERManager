# ADR-0049: Language, duration, accessibility and use of AI in the wizard

## Estado

**Aceptado (2026-12-27)**, by the owner. Proposed on 2026-12-26. TASK-109. The owner asked for the pending proposals of the evaluation of the system on
2026-12-26 (O20); the properties and the lists below were accepted as written.

## Contexto

A teacher who looks for a resource asks in which language it is, how long it takes and whether their pupils can use it.
The wizard did not ask. It shows any property of the REA template, but a plain property is a free text box: the
catalogue already has «es», «Castellano» and «Espanol» for the same language, and «2 sesiones» as a duration, which no
search can compare.

## Alternativas consideradas

- **Add the four properties to the REA template.** The administrator can still do it, and then the template wins. By
  itself it gives free text, or needs three vocabularies created by hand in each installation.
- **A list of our own for each one, in Spanish.** Readable in the database, and useless for other catalogues.
- **Closed lists with standard codes, always offered by the wizard (chosen).**

## Decisión

| Field | Property | Stored value |
|---|---|---|
| Idioma | `dcterms:language` | ISO 639 code: `es`, `en`…, `mul` (several), `zxx` (no text or voice) |
| Duración en minutos | `lrmi:timeRequired` | whole number, which the theme already searches by |
| Accesibilidad | `schema:accessibilityFeature` | one or more terms of the W3C discoverability vocabulary |
| Uso de inteligencia artificial | `schema:digitalSourceType` | URI of schema.org's `IPTCDigitalSourceEnumeration`, with its label in Spanish |

1. They are **optional**: they never block a proposal, and appear together under «Más datos, si los conoces».
2. The server drops a value that the list does not offer, except one that the REA already had.
3. A property of the REA template is left as the administrator set it there. A property that Omeka lacks is not offered.
4. Not answering about AI means «not stated», never «no AI was used».
5. The features are what the author declares. The curator's warning (ADR-0037) is another property and stays private.

## Consecuencias

- The values already stored are not converted.
- The public page shows them only when the theme does.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
