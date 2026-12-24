# ADR-0040: The text of the responsible declaration is a setting

## Estado

**Aceptado (2026-12-24)**, by the owner: «los textos deben ser configurables […] para que el módulo no posea datos».
TASK-098. Replaces §2 (how the version is set) and §3 of ADR-0035; its record, §1 and §4, stays as it is.

## Contexto

ADR-0035 left the text in the code, with a version changed by hand. It was the only text of the content team that the
module held: the reasons, the resource types and the axes are lists of the catalogue. Changing a word needed a release.

## Decisión

1. **The text is written on the configuration page** (`oermanager_declaration_text`), as plain text. It is shown with
   its line breaks and recorded as shown.
2. **The version is computed from the text**, so it changes when the text does and nobody has to remember it. The form
   sends the version the person read, and the server accepts only the current one, as before.
3. **Without a text nothing is asked and nothing is recorded**, like the other settings that are not configured. The
   configuration page warns about it.
4. **The module brings no text.** The provisional one of T-612 is in `test/container/provisional-vocabularies.json` of
   the repository, with the other provisional content.

## Consecuencias

- After installing or updating, the text has to be written, or proposals go without a declaration.
- Whoever may open the configuration page can change what is declared. Each REA keeps the whole text it accepted.
- `oer:config-export` and `oer:config-import` carry it. Importing a file made before this version leaves it empty.

## Nota (2026-12-24)

ADR-0043 replaces the format of §1: the text may carry basic formatting, and its record is plain text.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
