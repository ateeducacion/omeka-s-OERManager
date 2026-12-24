# ADR-0043: The responsible declaration may carry basic formatting

## Estado

**Aceptado (2026-12-24)**, by the owner. TASK-100. Replaces the format of ADR-0040 §1 («as plain text […] recorded as
shown»); the rest of ADR-0040 and of ADR-0035 stays.

## Contexto

The declaration is a legal text with points and references. As plain text it could not carry bold, real lists or
links to the licence or the regulations.

## Decisión

1. **The text is HTML with a closed list of formats**: paragraphs, line breaks, bold, italics, lists and absolute
   links (`https://`, `http://`, `mailto:`). It is written with Omeka's CKEditor on the configuration page.
2. **The module cleans it itself** (`DeclarationHtml`), on saving, on `oer:config-import` and again on reading. It
   writes the result anew from the list and never copies the input. Omeka's purifier is not used because an
   administrator can switch it off.
3. **The record is plain text with the same words**: numbered items keep their number and links their address. Bold and
   italics are not recorded. The version still comes from the stored text, so a change of format is a new version.
4. **A text without tags is still plain text**, shown with its line breaks, with the same version. Nothing is migrated.

## Consecuencias

- Opening the configuration page and saving turns a plain text into HTML, once. Its version changes, so a form opened
  before has to be reloaded.
- Pasted headings, tables, images and colours lose their format; their text stays.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
