# Study: authorship and licensor for the REA seal (ADR-0027 Q2)

**Date:** 2026-12-05. **Asked by:** the owner, answering Q2: «estudiar un poco mejor la normativa en cuanto a
autoría y licenciante». **Feeds:** an addendum to [ADR-0027](../../decisions/0027-channel-launch-rulings.md)
and TASK-085. **Method:** the `rea-validacion-legal` skill. Every rule below is anchored to a norm that was
checked against an official text:

- the consolidated Spanish copyright act (TRLPI, Real Decreto Legislativo 1/1996, BOE-A-1996-8930,
  «Última modificación: 30 de marzo de 2022»), read from the BOE consolidated PDF;
- the Creative Commons Attribution 4.0 legal code.

Quotations are in Spanish, as in the BOE. Doctrine (UNESCO, 5R) is marked as such.

> This is a technical-legal analysis to support a catalogue decision. It does not replace the advice of a
> lawyer or a report from the Consejería's legal services.

## 1. The question

ADR-0027 Q2 derives the REA seal from two conditions: an open licence (CC0 or public domain, CC BY,
CC BY-SA) **and** an author. Four points were left open:

1. Who is the author, and who is the licensor, of a resource made by teachers or staff of the Consejería de
   Educación?
2. Which field must the seal check: `dcterms:creator`, `dcterms:rightsHolder`, or both?
3. What changes for collective works and for works commissioned from a company?
4. What do the CC licences require about attribution?

## 2. Author and licensor are different roles

**The author is always a natural person.** Art. 5.1 TRLPI: «Se considera autor a la persona natural que crea
alguna obra literaria, artística o científica». A legal person (the Consejería, a company) benefits from the
protection only «en los casos expresamente previstos» (art. 5.2).

**Who appears as author is presumed to be the author.** Art. 6.1: «Se presumirá autor, salvo prueba en
contrario, a quien aparezca como tal en la obra, mediante su nombre, firma o signo que lo identifique».
**Anonymous works are lawful.** Art. 6.2: when the work is disclosed anonymously or under a pseudonym, the
rights are exercised by «la persona natural o jurídica que la saque a la luz con el consentimiento del autor».

**The licensor is whoever holds the exploitation rights.** CC BY 4.0, §1: «Licensor means the individual(s) or
entity(ies) granting rights under this Public License». Only the holder of the exploitation rights can grant a
licence. Art. 17 TRLPI gives that holder exclusive control, so a licence granted by someone else is not valid.

**Consequence for the catalogue:**

| Role | What the law says | Field |
| --- | --- | --- |
| Author | A natural person (art. 5); paternity is a moral right (art. 14.3) | `dcterms:creator` |
| Licensor | Whoever holds the exploitation rights: the author, or whoever received them (arts. 8, 51, 43 and ff.) | `dcterms:rightsHolder` |

They often coincide, for instance a teacher who makes and licenses their own resource. They do not when the
rights were transferred, which is the case whenever the Consejería licenses.

## 3. Who holds the rights to the Consejería's resources

### 3.1 Collective work (art. 8)

A collective work is one created «por la iniciativa y bajo la coordinación de una persona natural o jurídica
que la edita y divulga bajo su nombre», from contributions that merge into a single work. «Salvo pacto en
contrario, los derechos sobre la obra colectiva corresponderán a la persona que la edite y divulgue bajo su
nombre».

**Use:** materials coordinated and published by the Consejería under its own name, made from several
contributions. Here the Consejería is the original holder and can be the licensor. Each contributor keeps
their moral rights (art. 14).

### 3.2 Works by employees (art. 51), verbatim from the BOE

> 1. La transmisión al empresario de los derechos de explotación de la obra creada en virtud de una relación
>    laboral se regirá por lo pactado en el contrato, debiendo éste realizarse por escrito.
> 2. A falta de pacto escrito, se presumirá que los derechos de explotación han sido cedidos en exclusiva y
>    con el alcance necesario para el ejercicio de la actividad habitual del empresario en el momento de la
>    entrega de la obra realizada en virtud de dicha relación laboral.
> 3. En ningún caso podrá el empresario utilizar la obra o disponer de ella para un sentido o fines
>    diferentes de los que se derivan de lo establecido en los dos apartados anteriores.

**Uncertainty for teachers.** Most teachers are civil servants (funcionarios), whose relationship with the
Administration is statutory, not an employment contract («relación laboral»). Whether art. 51 applies to them
by analogy is disputed, and this study does not settle it. Even where art. 51 applies, two questions remain:

- Is producing open teaching resources part of the Administration's «actividad habitual»?
- Does a presumed transfer that is limited to that activity (art. 51.3) allow licensing the work so that
  anyone may adapt it and redistribute it?

**Prudent reading:** the Consejería should not record itself as licensor of a teacher's resource unless a
written title supports it. That title can be the collective work of art. 8, an explicit transfer, or the
rules of the programme the resource was made in.

**Software is different.** For software made by an employee, art. 51.5 refers to art. 97.4: «corresponderán,
exclusivamente, al empresario, salvo pacto en contrario». This matters for interactive resources that are
programs.

### 3.3 Works commissioned from a company

The contract governs:

- the transfer must be in writing (art. 45);
- it is limited to the exploitation modes, time and territory agreed, with five years and the country of the
  transfer when unstated (art. 43.1 and 43.2);
- when the modes are not stated «específicamente y de modo concreto», the transfer covers only what «sea
  indispensable para cumplir la finalidad» of the contract (art. 43.2);
- exclusivity must be agreed expressly (art. 48).

Paying for a resource does not by itself allow the Consejería to license it under CC BY, which lets anyone
adapt and redistribute it. The contract has to transfer enough.

## 4. What the licences require about attribution

**CC BY 4.0.** §3(a)(1) requires anyone who shares the work to keep, «if it is supplied by the Licensor with
the Licensed Material», the «identification of the creator(s) of the Licensed Material and any others
designated to receive attribution, in any reasonable manner requested by the Licensor (including by pseudonym
if designated)», together with a URI to the material.

- §3(a)(2) lets this be done «in any reasonable manner based on the medium, means, and context».
- §3(a)(3) lets the licensor ask for that information to be removed.

**So:** CC BY does not require an author to be named. It requires keeping the attribution **if the licensor
supplied it**, and it allows pseudonyms and anonymity. CC BY-SA adds the same share-alike condition on top.

**CC0 and public domain.** CC0 asks for no attribution, but in Spain moral rights are «irrenunciables e
inalienables» (art. 14). The right to be recognised as author (art. 14.3) survives a CC0 waiver and survives
the entry into the public domain: art. 41 TRLPI lets anyone use a public-domain work while respecting its
authorship and integrity. Naming the author is therefore owed by law even when the licence does not ask for it.

## 5. Findings

1. **«It has an author» is the catalogue's own policy, not a legal requirement for the licence.** The law
   allows anonymous works (art. 6.2) and CC BY allows them («if supplied», pseudonyms). Requiring an author is
   still sound policy: paternity is a moral right (art. 14.3), and attribution is the condition the open
   licences rest on. The ADR should say it is the catalogue's own rule.
2. **The licence is only valid if granted by the rights holder.** The open licence is only as good as the
   right of whoever granted it (art. 17). A seal that checks only the licence and the author can be shown on a
   resource whose licensor had no right to license it.
3. **A teacher's resource is not automatically the Consejería's.** For civil servants, art. 51 is uncertain.
   The safest licensor of a teacher's own resource is the teacher, unless an art. 8 collective work, an
   explicit transfer or the programme's rules say otherwise.
4. **Commissioned works depend on their contract** (arts. 43, 45 and 48).

## 6. Recommendations for the addendum to ADR-0027 (owner to decide)

**R1. The seal checks three things.** A resource carries the seal when all three hold:

- its licence is CC0 or public domain, CC BY or CC BY-SA;
- it has at least one `dcterms:creator`;
- it has a `dcterms:rightsHolder` (the licensor).

All three are computed from values already in the catalogue, so the seal stays derived, never set by hand.
Adding the licensor turns finding 2 into a visible condition instead of an assumption.

**R2. `dcterms:creator` names people.** It holds the natural persons who made the resource (art. 5). For an
art. 8 collective work it may name the publishing body, as the work is presented. A pseudonym is accepted
(CC BY §3(a)(1)(A)(i)).

**R3. `dcterms:rightsHolder` names who licenses.**

- It is the Consejería only when a title supports it: an art. 8 collective work, a written transfer, a
  commission contract that transfers enough, or the programme's rules.
- Otherwise it is the author.
- The module's default rights holder (`oermanager_default_rights_holder`) stays a suggestion that someone
  confirms, which is what it is today. It must never be written silently.

**R4. The responsible declaration (TASK-088) carries the legal weight.** The text the content team writes
should have the proposer declare:

- that they are the author, or that they hold the rights or an authorisation to license;
- who is the licensor;
- the chosen licence;
- how the authors are to be credited;
- that they are responsible for the resource's content: that it is correct and educationally suitable.
  Added by the owner on 2026-12-06. It matches the meeting's rule that content is the proposer's
  responsibility and that ATE validates only the technical side.

The declaration is the documented title the jurisprudence on CC licences shows to be decisive: being able to
prove the licence.

**R5. Ask the legal services one question.** For teachers who are civil servants: are the open teaching
resources they make in the course of their duties the Consejería's to license, and under what title? The
answer decides whether R3's default for a teacher's own resource can be the Consejería.

**R6. Out of scope here, but related.** The author's name is personal data, so publishing it rests on the
declaration of R4 and on the data protection rules the workflow already applies (ADR-0023). This study does
not analyse data protection.

## 7. Norms cited

- **TRLPI**, Real Decreto Legislativo 1/1996, BOE-A-1996-8930, consolidated text, «Última modificación: 30 de
  marzo de 2022». Articles cited: 5, 6, 8, 14, 17, 41, 43, 45, 48, 51 (verbatim, §3.2) and 97.4.
- **Creative Commons Attribution 4.0 International**, legal code: §1 (Licensor) and §3(a)(1) to §3(a)(3).
- **Doctrine, not Spanish law:** the UNESCO 2019 OER Recommendation and Wiley's 5R are background for what
  «open» means. The seal's licence list is the owner's choice (ADR-0027), not a legal requirement.
