# ADR-0050: E-mail notices of the workflow

## Estado

**Aceptado (2026-12-27)**, by the owner. Proposed on 2026-12-26. TASK-110. The owner asked for the pending proposals of the evaluation of the system on
2026-12-26 (O17). The notices are off until an administrator turns them on.

## Contexto

Whoever proposes a REA learns that it was rejected or published only if they come back to «Mis recursos educativos».
The curators learn of a proposal only if they open the queue.

## Alternativas consideradas

- **Tell every user with the curator role.** No address to configure, but it writes to people who did not ask, and
  Omeka has no preference of each user to stop it.
- **A daily summary.** Fewer messages, but it needs a scheduled task on the server.
- **One message for each transition, the proposals to addresses that the administrator writes (chosen).**

## Decisión

1. Three transitions send a message: a proposal, to the addresses of the configuration; a rejection, with its reason,
   and a publication, to the owner of the REA. The others send nothing.
2. Two settings: «Avisar por correo», off by default, and «Correos que reciben las propuestas», up to 20 addresses.
3. The message carries the title, the reason of the rejection and a link. It names neither the curator nor the proposer.
4. Each address gets its own message, so no address is shown to the others.
5. Nobody is told what they have just done, and an inactive account is not written to.
6. Only what a person does on a screen notifies. An import or a job does not: a lot of 500 would send 500 messages.
7. The transition is stored first. A message that fails is logged by the class of its error, without addresses, and
   changes nothing for the person.

## Consecuencias

- It uses Omeka's own mailer (`mail` in `config/local.config.php`), which must work before turning the notices on.
- The message is sent within the request: a slow mail server delays the answer of the button.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
