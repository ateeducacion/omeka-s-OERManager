# ADR-0032: The detail drawer takes the alignment editor's own identity

## Estado

**Aceptado (2026-12-15)** by the owner, with the TASK-090 spec and its prototype
(<https://claude.ai/artifact/Qhq4aK1dFmQ5VAT88bUfwD>). It extends ADR-0024 from the alignment
editor to the whole detail drawer (`#oer-detail-sidebar`). It is a further, scoped exception to
ADR-0014 rule 1, and it replaces no ADR.

## Contexto

ADR-0024 gave the curricular alignment editor its own type, palette and components, and kept the rest
of the drawer in the admin's style (ADR-0014). On 2026-12-15 the owner reviewed the drawer:

- every switch between reading and editing made the panel jump in width;
- the drawer then read as two products, grey admin chrome around a styled editor.

The owner asked for a redesign of every tab, and chose the editor's identity for the whole drawer.

## Alternativas consideradas

- **A) Keep ADR-0014 outside the editor.** It needs no decision, but the visual jump between tabs and
  editor stays, and the owner rejected it.
- **B) Own identity for the whole module.** The master view and the batch sidebar would stop reading
  as part of the admin. ADR-0014 avoided exactly that risk, for screens that work as they are.
- **C) Own identity for the detail drawer only.** It is scoped to one surface that is already a
  deliberate workspace.

## Decisión

**Option C**, with the limits of ADR-0024, now applied to `#oer-detail-sidebar`:

1. **Scope.** The rules live in `asset/css/oer-drawer.css`, every selector under `#oer-detail-sidebar`
   or `.oer-align-editor`. A test pins that. The master view, the batch sidebar and the rest of the
   admin keep ADR-0014.
2. **Fonts.** Public Sans and IBM Plex Mono, bundled and declared once. Never from a CDN.
3. **Palette.** The ADR-0024 tokens, declared once for both roots. Every text pair is measured at
   4.5:1 and every control boundary at 3:1 by `test/js/editorContrast.test.js`.
4. **ADR-0014 rules 2–4 still hold:** shape as well as colour for states the curator acts on, no admin
   red for links, and severity named in text.
5. **Native controls stay native.**
6. **One width.** The drawer measures `clamp(36rem, 76vw, 82rem)`, at most `100vw`, in every tab and
   mode. It no longer widens while editing.

## Consecuencias

- The drawer reads as one tool. A curator no longer sees it change size or style when re-cataloguing.
- The drawer covers most of the master table while open, as the editor already did.
- Parts 2–4 of TASK-090 (Curriculum, Governance, Resource and History) build on these tokens and on
  the button roles `oer-dr-primary` and `oer-dr-quiet`.
- A later change to the palette is measured once and applies to the whole drawer.
