# ADR-0025: Own visual identity for the wizard to add a REA, from the public theme

## Estado

**Aceptado (2026-11-26)**, points 1–3 amended by addendum 1 (inside the admin); addendum 2 (files only, TASK-081) accepted 2026-12-04, by the owner, with the review of the wizard's prototype
(<https://claude.ai/artifact/3jbXMMP3wbu66gG8TYqTLz>) for TASK-077. The first prototype used the alignment
editor's palette (ADR-0024); the owner asked for «la apariencia del tema que está haciendo Fran para el canal
de mediateca de ATE, con los azules y amarillos, más atractivo y menos IA», reviewed the second version and
approved it («hazlo»). It is a second exception to rule 1 of ADR-0014, limited to one page, and replaces no ADR.
The contrast measurement of point 3 is pinned by a test.

## Contexto

The spec of TASK-077 (`docs/superpowers/specs/2026-11-26-task-077-rea-add-wizard-design.md`) gives the wizard
its own identity outside Omeka's admin chrome and proposed «the same visual language as the alignment editor»
(ADR-0024). The wizard is designed for a teacher with B1 digital competence, because it will later open to
school teachers. For them the wizard is the door to the Mediateca, not a curation workspace: it should look
like the Mediateca they know, the public REA site.

That site is themed by `omeka-s-theme-rea-ate` («Canarias Educativa» design system, `DESIGN.md`): the
Government of the Canary Islands' palette (institutional blue `#0C2C84`, Atlantic blue `#0768AC`, sun yellow
`#FFB300`), Inter, notice cards with a 4px left border, a white top bar with a 3px yellow rule and a blue
footer with a yellow rule.

## Alternativas consideradas

- **A) The alignment editor's identity (ADR-0024).** What the spec proposed. Against: the owner reviewed it
  and found it generic («menos IA»); it is a curator's workspace look, not the Mediateca's.
- **B) Omeka's admin chrome (ADR-0014 rule 1).** Against: the spec and the owner want the wizard out of the
  admin's long flat form; teachers would meet the admin's look at their first step.
- **C) The public theme's identity, scoped to the wizard.** Recognisable as the Mediateca, institutional,
  and already designed for teachers, students and families.

## Decisión

**Option C.** The wizard to add a REA (route `admin/oer-manager-wizard`, root `.oer-wizard`) uses the public
theme's identity, under these limits:

1. **Scope.** Only the wizard's own page, which renders without the admin layout. Its tokens and rules live in
   `asset/css/oer-wizard.css`, every selector under `.oer-wizard`. «Mis propuestas» keeps the admin's look
   (ADR-0014): only its «Añadir REA» button and the highlighted row are added.
2. **Own typeface, bundled.** Inter (variable, Latin subset, SIL OFL 1.1) ships in `asset/fonts/` with its
   licence and is never loaded from a CDN, for the reason of ADR-0024 point 2 (the theme loads it from Google
   Fonts; the admin must not). Icons are inline SVG: the theme's Material Symbols font would be a CDN or a
   3 MB bundle.
3. **Own palette, with contrast measured.** The theme's colours are tokens declared once on `.oer-wizard`; every
   text and state pair the stylesheet paints is measured against WCAG 2.2 AA by
   `test/js/wizardContrast.test.js` (4.5:1 for text, 3:1 for UI boundaries). Measured while building it: the
   theme's muted grey `#6B7280` gives 4.4:1 on its pale blue card and 4.24:1 on the disabled ground, so it is
   used only on white and the light grey, and disabled buttons use `#4A4A4A`.
4. **ADR-0014 rules 2–4 and ADR-0024 point 5 still hold.** States have a shape as well as a colour (the step
   check, the notice icons); the admin's red is not used for links; native controls stay native (real radio
   buttons and checkboxes inside their card labels, real buttons and links), with visible focus.

## Consecuencias

**Más fácil.**
- A teacher recognises the Mediateca from the first step; the wizard can later open to schools as it is.
- Later changes to the wizard's look need no further ADR while they stay within these limits.

**Más difícil.**
- The module now carries two small design systems of its own (ADR-0024 and this one), and the wizard must
  follow the public theme if the theme's palette changes.
- Inter adds about 48 KB to the release, loaded only on the wizard's page.

**Riesgo aceptado.** A curator moves from the admin's look («Mis propuestas») to the Mediateca's look (the
wizard) and back. Accepted because entering the wizard is an explicit action («Añadir REA», «Continuar») and
leaving it returns to «Mis propuestas».

## Fuentes

- Owner's review of the prototype on 2026-11-26 and the decisions recorded in the TASK-077 spec.
- `omeka-s-theme-rea-ate` (`DESIGN.md`, `view/layout/layout.phtml` tokens `--ate-*`).
- ADR-0014, ADR-0024, NFR-006.

## Addendum 1 (2026-11-26, second review of PR #100): the wizard moves into the admin's work area

The owner tested the wizard and asked to «integrar toda la interfaz de añadir REA al admin de omeka-s,
añadir todo dentro de la zona de trabajo del admin como al crear un item». They accepted the
recommendation to take the admin's look as well. This addendum replaces points 1 to 3 of the decision;
point 4 still holds.

1. **Scope.** The wizard renders inside the admin layout (no `setTerminal`), like «Nuevo ítem»:
   - the page title, with «Mis propuestas» as subhead;
   - «Atrás» and «Siguiente» in the admin's fixed `#page-actions` bar;
   - the four steps as section tabs.

   The page's own top bar, blue band and footer are gone. Its rules still hang from `.oer-wizard` in
   `asset/css/oer-wizard.css`.
2. **No typeface of its own.** It inherits the admin's Lato. Inter and its licence leave `asset/fonts/`.
3. **The module's palette, with contrast measured.** The stylesheet uses the module's tokens (ADR-0014
   rule 1): ink `#2B3240`, the admin's hairline `#DFDFDF` and the admin's red `#A91919`. The red is
   kept for focus, hover and what needs action (rule 2). Buttons are the admin's:
   - «Atrás», «Guardar borrador» and the other secondary actions use its grey button;
   - the one action that moves forward («Siguiente», «Revisar», «Guardar y proponer») is filled in ink.

   `test/js/wizardContrast.test.js` keeps measuring every pair against WCAG 2.2 AA.

This also removes the risk the decision accepted: there is no longer a jump from the admin's look to the
Mediateca's look. The wizard keeps the rest of its design for teachers with B1 digital competence: one
decision per screen, plain-language copy and large targets.

## Addendum 2 (2026-12-04, accepted by the owner): step ① takes files only

Requested at the channel launch meeting of 2026-11-30, item 5
([requests](../superpowers/specs/2026-11-30-channel-launch-meeting-requests.md)): the resource must live in
the mediateca, so the wizard stops accepting a link as the resource (TASK-081). Point 4 and addendum 1 still
hold; this addendum changes only what step ① accepts. The owner approved it on 2026-12-04: «esto es solo
para la ui para crear REAs, no se aceptarán enlaces». It applies to the wizard only, and no link is
accepted, YouTube included.

1. **Files only.** Step ① offers the drop zone and the file chooser. «O pega un enlace» goes, with its field,
   its help and its messages.
2. **The server refuses a new link.** The save no longer accepts a resource of kind `url`. A request that
   still sends one, from a page cached before the change, is refused with a clear message and saves
   nothing. The wizard's link code (`LinkMedia`, `ReaWizardSave::isWebLink()`, the oEmbed patterns and the
   DNS check) is removed.
3. **What a REA already has is kept.** On resume the wizard keeps every media the REA already has,
   whichever ingester created it. Today the development catalogue holds 47 REA media created from a link,
   none of them from the wizard. A `schema:url` value written by the first version of the wizard still
   counts as the resource, so an old draft can be completed. The development catalogue has none.
4. **The import does not depend on it.** The initial import (TASK-072) has its own mapping and never goes
   through the wizard.

**Consequences.**

- **TASK-077's residual SSRF risk is closed.** The wizard no longer makes the server download a link
  typed by a user, so the risk of a redirect or DNS rebinding through Omeka's `url` ingester leaves the
  wizard. Omeka's own item form keeps its ingesters, as in any Omeka.
- **A resource published elsewhere must be uploaded.** That includes an eXeLearning site or a video. The
  upload size limit (`upload_max_filesize`, `post_max_size`) therefore becomes part of the deployment
  runbook (TASK-071).

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
