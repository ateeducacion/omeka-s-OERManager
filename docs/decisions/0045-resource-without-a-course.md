# ADR-0045: A resource may be proposed saying that it belongs to no course

## Estado

**Aceptado (2026-12-26)**, by the owner. TASK-104. Asked for by the owner after the evaluation of the system (proposal O3). Changes the
minimum to propose that the wizard applies (`MinimumRule`, TASK-080).

## Contexto

The wizard required a course and a subject to propose. A teaching guide or a resource of general use has neither, so
its author had to choose a false course or leave the REA as a draft for ever. A false course does more harm than none:
it puts the resource in searches where it does not belong.

## Alternativas consideradas

- **Leave the course optional.** Most missing courses are oversights, and the curator could not tell them apart.
- **Store a mark in the REA.** It needs a property and a value of the model, which is a decision of its own.
- **An explicit answer in the wizard (chosen).**

## Decisión

1. The first question of «Curso y materia» also offers **«No corresponde a un curso»**. It empties the anchoring and
   leads to the themes.
2. With that answer neither the course nor the subject is missing, in the browser and on the server.
3. **The template wins**: when it requires the course or the subject, the option is not offered and does not count.
4. The answer is not stored. The curator sees a proposal without anchoring and may reject it. The wizard asks a
   rejected REA without a course for it again, and never assumes the answer: the REA may have been proposed from its
   page, from the panel or by import, where nobody is asked, and rejected precisely because the course was missing.

## Consecuencias

- The integrity check still reports the missing anchoring: it is a warning for the curator, not a block.
- Such a resource is found by theme, type and text, not by course.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
