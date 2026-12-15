# TASK-090: redesign of the item drawer

- **Date:** 2026-12-15
- **Task:** TASK-090 (related: TASK-065, still open)
- **Requirements:** RF-002, RF-004, RF-005, NFR-006
- **Decisions it works within:**
  - ADR-0014: the admin's visual language. The master view keeps it.
  - ADR-0016: a course needs a subject that supports it.
  - ADR-0017: the panel lives in the native sidebar.
  - ADR-0022: the `cur:` curriculum model; the stage is navigation only.
  - ADR-0024: the alignment editor's own identity. This task extends it.
  - ADR-0002 and ADR-0015: the curation audit.
- **New decision:** ADR-0032 extends ADR-0024 to the whole drawer (part 1).

## Why

The owner reviewed the drawer on 2026-12-15 and asked for a redesign of every tab, to make the information
easier to read and the tools easier to use. Seen in a logged-in admin at 1440 px:

- **Curriculum, read mode.** The warning, «Sin encajar», the «Propuesta IA del …» line, «Descartar
  propuesta» and «Re-catalogar» are stacked with no hierarchy. «Re-catalogar» renders as an oversized
  grey block, out of line with its neighbours.
- **Flow bar.** «Confirmar y publicar», «Rechazar…» and «Descartar…» carry the same visual weight as the
  editing tools.
- **Editor.**
  - The navigator column is narrow, so subject names wrap over three lines.
  - Courses are added through a search («Añadir curso…» / «Explorar cursos»).
  - «Detener la propuesta» reads as if it stopped a running job. It only drops the AI proposal from the
    editor.
- **Width.** The sidebar measures 576 px and widens to 1094 px while editing (`oer-editing`, TASK-065 B1).
  Every switch makes the panel jump.
- **Governance.** A label and value list, with a single «Editar» at the bottom that opens the whole form,
  and a technical notice («Vocabulario de editores no configurado…») among the values.
- **Resource.** The media thumbnails come first and the information to read comes after them. The
  description is a long block of running text.

The owner asked for:

1. a curricular anchoring window styled after the element selector of eXeLearning's LOMLOE iDevice
   (`public/files/perm/idevices/base/lomloe/` in [exelearning](https://github.com/exelearning/exelearning));
2. a better layout of buttons and information in the other tabs;
3. a pencil icon on the editable Governance fields;
4. one drawer size, the one the cataloguing needs.

## Owner's choices (2026-12-15)

| Question | Choice |
| --- | --- |
| Which parts of the iDevice selector to adopt | All four: the Etapa → Nivel bars, the subject column with a filter, criteria grouped by competence, and a «Seleccionados» panel |
| Style of the other tabs | The editor's own identity across the whole drawer (new ADR) |
| How the pencil edits | Field by field: one field opens, with its own Save and Cancel |
| How course and subject are set | Derived from the checked leaves; «Añadir solo la materia» for an REA without leaves |
| Approach | Rebuild the UI on the current model, delivered in parts; prototype first |

## What the iDevice selector does (studied 2026-12-15)

Source: `edition/lomloe.js` and `edition/lomloe.css` of the iDevice.

- **Layout.** A two-column grid `1fr 320px`. Below 900 px it becomes one column.
- **Left column: the curriculum browser.**
  - A bar of Etapa buttons, then a bar of Nivel buttons.
  - A subject column (`lomloe-materia-col`) with a «Filtrar…» search above the list.
  - A content column with two tabs: «Criterios de evaluación» and «Saberes básicos».
  - Criteria are grouped in **collapsible competence cards**: a header with the competence code and
    description, then the criteria as checkboxes with code and text.
  - Knowledge is grouped by block, with checkboxes.
- **Right column: «Seleccionados».** A header with a count, the selection grouped by type, a remove
  button per item, and actions below.
- **What we take.**
  - The Etapa and Nivel bars.
  - The subject column with its filter.
  - The criteria and knowledge tabs.
  - The competence cards.
  - The «Seleccionados» panel with its count and remove buttons.
- **What we leave out.**
  - The dataset and framework selectors: the module has one configured curriculum.
  - The coverage levels («Introducido / Practicado / Evaluado»).
  - The summary modal: our review step replaces it.
  - The emoji icons: we use the module's icon set and text.

## Constraints

- **The panel stays in the sidebar** (ADR-0017). It does not move to a modal or a separate page.
- **The RDF does not change shape.** An REA keeps its five flat lists: `lrmi:educationalLevel`,
  `schema:about`, `lrmi:teaches`, `lrmi:assesses` and `dcterms:relation`. The `recatalog-apply` and
  governance apply contracts, the audit events, undo and the AI justifications stay as they are.
- **Curriculum items are read-only inputs.** The selector only reads the curriculum.
- **Accessibility** (NFR-006):
  - native controls, labelled checkboxes and `aria-expanded`;
  - counts announced in a polite live region;
  - tabs that move with the arrow keys;
  - focus returned to the control that opened an edit.
- **UI strings in Spanish.** This document and the code comments are in English.
- **No new PHP dependencies and no CDN.** Fonts stay bundled, as ADR-0024 point 2 requires.

## Part 1: the drawer shell, one width, own identity

- **One width.**
  - `#oer-detail-sidebar` always measures `clamp(36rem, 76vw, 82rem)`, today's editing width: 1094 px at
    a 1440 px viewport.
  - The `oer-editing` class and its CSS rule are removed, together with the code in
    `ui/drawerDetails.js` that adds it.
  - `#oer-batch-sidebar` keeps its current width; it is not part of this task.
- **Header.**
  - Thumbnail, title, visibility and the warnings count on one compact row.
  - «Abrir en el editor de Omeka» becomes a secondary link at the end of that row.
- **Flow bar.**
  - The state appears as a tag («Propuesto»).
  - «Confirmar y publicar» is the only primary button.
  - «Rechazar…» and «Descartar…» become quiet secondary buttons, grouped apart from the editing tools.
  - Their behaviour (TASK-070, ADR-0026/0028) does not change.
- **Tabs.**
  - Same four tabs: «Currículo», «Gobernanza», «Recurso», «Historial».
  - They take the editor's tab style: an underline and counts.
  - «Currículo» keeps its warning count.
  - `core/panelTabs.js` and the keyboard behaviour do not change.
- **Identity.**
  - The tokens and type of ADR-0024 move from the editor's root to the drawer's root.
  - A new stylesheet, `asset/css/oer-drawer.css`, holds the drawer's rules, every selector under
    `#oer-detail-sidebar`.
  - `oer-alignment-editor.css` keeps only what is specific to the selector.
  - The admin's styles that leak into the drawer (bare `header` and `footer` elements, the shadow on every
    `button`) are reset under that root, as `editorMarkup.test.js` already does for the editor.
- **ADR-0032.** It extends ADR-0024 from the editor to the whole detail drawer, under the same limits:
  - bundled fonts;
  - every text and state pair measured against WCAG 2.2 AA by a test;
  - native controls;
  - ADR-0014 rules 2–4 inside the drawer.

  The master view, the batch sidebar and the rest of the admin keep ADR-0014.

## Part 2: the Curriculum tab

### Read mode

- **An AI proposal strip,** when a stored proposal exists:
  - «Propuesta IA del <date> · n términos»;
  - [Revisar en el editor] opens the editor with the proposal merged, as today;
  - [Descartar propuesta] keeps today's action.
- **«Sin encajar» first,** in the unfitted amber, when there is any. Each value carries its own action:
  - «Quitar»;
  - «Añadir materia», which opens the selector on that course.
- **The anchoring as a summary grouped Curso → Materia.**
  - Each subject shows «S n · C n» and its codes.
  - A disclosure per subject shows the codes with their text.
- **«Eje temático»** as chips.
- **«Re-catalogar»** is the tab's primary action, at normal size, aligned at the top of the summary.

### Edit mode: the selector

```
┌ Anclaje curricular   [11 IA sin revisar]          [Proponer con IA] [Quitar propuesta IA] ┐
│ Etapa: (Infantil) (Primaria●) (ESO) (Bachillerato)                                        │
│ Curso: (1º) (2º) (3º) (4º) (5º●) (6º●)                     ● = el REA tiene algo ahí      │
├ MATERIAS ─────────┬ CONTENIDO ──────────────────────────────┬ SELECCIONADOS · 5 ─────────┤
│ [Filtrar…]        │ Conocimiento del Medio · 5º Primaria    │ ⚠ Sin encajar · 1          │
│ Conocimiento… ●3  │ [Criterios 1/24] [Saberes 2/61] [Filtrar]│ 5º Primaria                │
│ Matemáticas       │ ▾ C3 · Desarrollar un producto final…   │  Conocimiento del Medio    │
│ Lengua…           │   ☑ PC9N05CE3.3 Desarrollar… (IA)       │   C PC9N05CE3.3       ✕    │
│ …                 │   ☐ PC9N05CE3.4 …                       │   S PC9N05SBII.2.2    ✕    │
│                   │ ▸ C1 · Identificar…           0 elegidos│ 6º Primaria …              │
│ [Añadir solo la   │                                         │ Eje temático [chips]       │
│  materia]         │                                         │                            │
├───────────────────┴─────────────────────────────────────────┴────────────────────────────┤
│ 3 cambios sin confirmar  +2 −1                              [Cancelar] [Revisar cambios] │
└──────────────────────────────────────────────────────────────────────────────────────────┘
```

- **Header.**
  - The AI count («n IA sin revisar») and «Proponer con IA».
  - «Detener la propuesta» is renamed «Quitar propuesta IA»; its action does not change.
- **Etapa bar.**
  - One button per `cur:Etapa`.
  - The stage is navigation only and is never written (ADR-0022).
- **Curso bar.**
  - The `cur:Curso` items of the chosen stage.
  - A dot marks a course where the REA has any selection.
  - A course is never added by choosing it here: choosing only navigates.
- **Starting point when the editor opens:**
  1. the first course of the REA;
  2. otherwise, the first course of the AI proposal;
  3. otherwise, nothing chosen and an invitation to pick a stage.
- **Subject column.**
  - The `cur:MateriaCurso` items of the chosen course, with a text filter.
  - Each subject shows the count of its checked leaves and an «IA» mark when the proposal touches it.
  - «Añadir solo la materia» adds the focused subject with no leaves.
- **Content column.**
  - The focused subject's name and course.
  - Tabs «Criterios de evaluación n/total» and «Saberes básicos n/total», plus a filter by code or text.
  - **Criteria** go in collapsible cards, one per `cur:BloqueCompetencial`. The header shows:
    - the block's code;
    - the description of its competence: the `skos:definition` of the `cur:CompetenciaEspecifica` it
      groups (`cur:agrupa`), or else the block's own `skos:scopeNote`;
    - «n elegidos».
  - **Knowledge** is grouped by `cur:BloqueSaberes`, as today.
  - Every leaf is a labelled checkbox with its code in IBM Plex Mono.
  - A leaf the AI proposed carries the «IA» mark and «Ver porqué».
- **«Seleccionados» panel.**
  - A count in a polite live region.
  - «Sin encajar» first.
  - Then the selection grouped Curso → Materia, each leaf with S or C, its code and a ✕ to remove it.
  - Selecting an item there navigates the selector to it.
  - «Eje temático» chips at the end, with today's flat selector.
- **Footer and review step.** Unchanged from TASK-065 B8: «n cambios sin confirmar +a −r», «Cancelar»,
  «Revisar cambios», the diff grouped by course and subject, and «Confirmar re-catalogación».
- **Narrow viewport** (below 900 px):
  - the three columns stack;
  - «Seleccionados» becomes a collapsible section after the content;
  - the bars wrap.

### Derivation rule (in `core/alignmentTree.js`)

- Checking a leaf adds its `cur:Curso` and its `cur:MateriaCurso` if they are absent.
- Unchecking the last leaf of a subject removes that subject, unless it was added with «Añadir solo la
  materia».
- Removing the last subject of a course removes the course.
- A subject added with «Añadir solo la materia» brings its course.
- **Values the REA already has that do not fit** (a course without a subject, a subject without its
  course, a leaf outside the configured curriculum) go to «Sin encajar». They are never dropped silently.
  The curator removes or completes them with an explicit action.
- **AI proposals** merge through the same rule, so a proposal cannot create an unsupported course.
  `proposalMerge.js` keeps its contract.

### Data

- The selector's curriculum browse response gains, per criteria block, the competence description
  described above. It is read-only.
- Stages, courses and subjects for the bars come from the curriculum endpoints the editor already uses.
- Any new field is computed server-side from `CurModel`, with the curriculum read-only.

## Part 3: the Governance tab

- **Rows.** Each field is a row with its label, its value and a pencil button at the end. The fields are
  licence, authorship, edition, rights holder and source.
- **The pencil's accessible name** is «Editar <campo>».
- **Editing one field.**
  - Only that row becomes editable, with today's control for that field: the licence select, the
    authors list or a text input.
  - [Guardar] and [Cancelar] sit next to the field.
  - Esc cancels, and focus returns to the pencil.
  - While one row is open, the other pencils are disabled.
- **Saving.**
  - Only that field is posted to the existing governance apply endpoint, which already accepts a partial
    `governance[...]` payload.
  - The save is audited as its own change.
  - No server change is expected. If one turns out to be needed, it is recorded in the plan as a ruling.
- **Errors** appear under the field.
- **Empty values** («Sin titular de derechos», «Sin fuente») are shown in italics, with the pencil to
  add them.
- **The REA seal** is a derived value (TASK-085), so it has no pencil.
  - It sits in its own card with its state, for example «Sin sello: falta el titular de derechos
    público».
  - When a field is missing, a link opens that field's row.
- **Technical notices** («Vocabulario de editores no configurado…») move to a quiet note at the bottom
  of the tab.
- **Non-editable fields.** A field the curator cannot edit, because of permissions or the governance
  workflow (ADR-0026), shows a lock instead of a pencil. The reason is in its accessible name.
- **The tab-wide «Editar» button is removed.**

## Part 4: the Resource and History tabs

### Resource

- «Información» comes first and «Medios» second.
- The description is clamped to about six lines, with «Ver más» and «Ver menos».
- The other metadata is a compact label and value list in two columns at the single width.
- Media is a grid of thumbnail cards. Each card shows:
  - the name, type and size;
  - «Abrir»;
  - an eXeLearning package mark;
  - a «Anclaje LOMLOE declarado» mark when the package declares one (ADR-0029).

### History

- It keeps the compact timeline of TASK-065 A4, in the new style.
- Each entry shows the date, who, what changed (+/−) and «Deshacer» where undo applies.
- The empty state stays a single explanatory line.

## Prototype gate

- **Before any implementation,** a navigable prototype is published as a claude.ai artifact for the
  owner to approve, as with B8: <https://claude.ai/artifact/Qhq4aK1dFmQ5VAT88bUfwD> (version 2,
  2026-12-15). It shows:
  - the shell at the single width;
  - Curriculum in read and edit mode, including «Seleccionados» and the competence cards;
  - Governance with one field open;
  - Resource and History.
- **Data.** The prototype uses illustrative data shaped like the container's curriculum. It writes
  nothing and calls nothing.
- **Changes.** The owner's changes on the prototype are recorded here before the plan is written.
- **Approved (2026-12-15).** The owner reviewed version 2 of the prototype and this spec and approved
  both without changes («me gusta así»).

## Delivery

Each part is its own PR, verified in a logged-in browser at 1440 px and below 900 px.

1. **Part 1:** shell, single width, `oer-drawer.css` and ADR-0032.
2. **Part 2**, in three PRs (ruling 2026-12-15, so each stays reviewable):
   - **2a:** the competence descriptions and the derivation rule (data and model);
   - **2b:** the selector;
   - **2c:** the read mode.
3. **Part 3:** Governance field by field.
4. **Part 4:** Resource and History.

**Closing TASK-090** updates the backlog, the traceability matrix and the project memory together.
TASK-065 can close after part 2 if the owner agrees, since its remaining condition was curator use of
the panel.

## Testing

- **Model.**
  - `core/alignmentTree.js` derivation: checking adds the course and subject; unchecking the last leaf
    removes them; a subject added on its own stays; values that do not fit go to «Sin encajar»; an AI
    merge never creates an unsupported course.
  - The existing alignment, proposal-merge and review tests keep passing.
- **Governance.** A pure model for the row state (closed, open, saving, error), and the payload of one
  field.
- **Contrast.** `editorContrast.test.js` is extended to every token pair of the drawer.
- **Markup.** Header and footer as `div`, button resets, no leaking `oer-editing`, and the single width
  rule.
- **Browser, each part.**
  - Tabs, the selector at 1440 px and below 900 px.
  - Keyboard: arrows on tabs, focus after save or cancel, pencils reachable by name.
  - No width jump between tabs and modes.
- `make lint`, `make test` and `make test-js` before each PR.

## Out of scope

- The batch sidebar (`#oer-batch-sidebar`) and the master view table.
- Changes to the RDF shape, the audit or undo, or the AI pipeline.
- The coverage levels and the summary export of the iDevice.
- Using the REA's existing alignment as input to the AI. That is a separate open question.
