# ADR-0038: The file's extension suggests the resource type, by configuration

## Estado

**Propuesto (2026-12-23)**, pending the owner's review with its PR. TASK-082. The owner asked for the suggestion
on that date with the six provisional types of T-612, before the content team validates them.

## Contexto

The wizard already suggested a type (second review of PR #100) by looking for words in the vocabulary's labels:
«pdf», «fotograf», «comprimid». With the six proposed types that finds nothing for images, presentations, `.elpx`
or ZIP files, and any change of the list can break it without notice.

TASK-082 asked to point to the terms by id, never by label. The vocabulary is a CustomVocab of terms, and its
terms have no id: the text is the value, and it is what each REA stores.

## Decisión

1. **A setting maps extensions to types** (`oermanager_resource_type_extensions`), as text on the configuration
   page, one line per type: `pdf, odt, docx = Documento`.
2. **The type is compared by its exact stored value,** never by words. A type that is not in the vocabulary
   suggests nothing, and the configuration page names it, as it does with a line it cannot read.
3. **It is a suggestion.** The user accepts it or chooses another; nothing is written by itself.
4. **Only the name of the main file counts.** The system does not see what a PDF contains: an infographic in PDF is
   suggested as «Documento». A link suggests nothing.
5. **Empty means no suggestion.** The search by words is removed.
6. **A vocabulary without categories** («Categoría: tipo») shows its types at once, without the category menu.

## Alternativas descartadas

- Keep the words and add new ones: the fault that this corrects.
- A map in the code: each change of the content team's list would need a release.
- Turn the vocabulary into items, to have ids: it changes the value every REA stores, for a suggestion.

## Consecuencias

- After installing, the setting has to be filled in, or the wizard suggests nothing.
- Renaming a type means changing its line too, besides the values the REA already store.
- `oer:config-export` and `oer:config-import` carry the setting, and it holds no ids.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
