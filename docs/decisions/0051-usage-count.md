# ADR-0051: Count openings and downloads without knowing who

## Estado

**Aceptado (2026-12-27)**, by the owner. Proposed on 2026-12-26. TASK-112. The owner asked for the pending proposals of the evaluation of the system on
2026-12-26 (O18). The count is off until an administrator turns it on.

## Contexto

Nobody knows which REA are used. That answers where to invest (RF-019) and lets an author see that the work was worth
it. The visitors are teachers, families and minors.

## Alternativas consideradas

- **An analytics service (Matomo, Google Analytics).** It gives far more than what is asked, with cookies or
  identifiers, consent and, in one case, a third party.
- **The web server's logs.** They hold IP addresses, belong to whoever runs the server and are not kept.
- **A table of our own.** NFR-002 forbids it.
- **An RDF value or a setting with the total.** A value would touch the REA on each visit; Omeka loads every setting on
  every request, and two visits at once would lose one.
- **One line in a monthly file for each use (chosen).**

## Decisión

1. A use is an opening of the public page of a published REA, or a click on a link to one of its files there.
2. A line holds the kind and the item id. No person, IP address, session, browser, hour or day is stored: only the
   month, from the name of the file. The module sets no cookie for it.
3. The browser sends the notice (`sendBeacon`), so robots that run no scripts do not count and a cached page does.
4. Nothing counts for the REA's owner, the curators and the administrators.
5. The address is public and always answers 204. It accepts only notices from the site's own pages, and a month stops
   growing at 20 MB.
6. The files live in `oermanager-usage`, beside Omeka's own. A month that has ended is added up into one JSON file.

## Consecuencias

- The figures are openings, not people, and whoever wants to inflate them can. They guide; they do not pay or rank.
- The folder is served like the rest of `files/`: whoever guesses the address reads item ids and counts.
- Downloads from the page of a file, or from a copied link, are not counted.
- The data protection officer may ask to mention the count in the site's privacy page. **[input]**

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
