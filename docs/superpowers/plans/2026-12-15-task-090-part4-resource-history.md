# TASK-090 part 4: Resource and History — implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans.

**Goal:** The Resource tab shows «Información» first, with the description clamped to about six lines and a «Ver más» toggle, and the other metadata in two columns. «Medios» follows as a grid of cards, and an eXeLearning package (`.elpx`) carries a mark. The History tab keeps its timeline, restyled.

**Spec:** `docs/superpowers/specs/2026-12-15-task-090-drawer-redesign-design.md`, «Part 4».

## Rulings

- **R1: no «Anclaje LOMLOE declarado» mark on the media card.** The panel's media data carries no declaration. Reading each package to know would add an `.elpx` read per drawer open (NFR-004). The mark stays for a later task. Cost if wrong: a missing hint.
- **R2: the clamp applies to `dcterms:description`.** It applies, too, to any value longer than 280 characters.

## Tasks

1. **Markup** (`drawer-details.phtml`):
   - the record section moves before media;
   - each record pair is wrapped in `.oer-rec-row`; long ones get `.oer-rec-long` with a clamped `<p class="oer-rec-text">` and a `.oer-rec-toggle` button that carries `data-more` and `data-less`;
   - media items get `.oer-media-card` and, for `.elpx`, a `.oer-media-badge` «Paquete eXeLearning».
2. **JS** (`drawerDetails.js` init): a delegated click on `.oer-rec-toggle` toggles `.is-open` on its row and swaps the label, with `aria-expanded`.
3. **CSS** (`oer-drawer.css`):
   - record rows in a two-column grid, with long rows spanning both;
   - the clamp with `-webkit-line-clamp: 6`;
   - media as a card grid;
   - history entries as a timeline with a dot, a muted header and quiet «Deshacer».
4. **Tests:** markup and CSS assertions in `drawerShell.test.js`, and the full suites.
5. **Browser check:** it reads only.
