# Security of OERManager

Go from each entry point to what it writes or prints. Confirm on the disposable instance, never on another one.

## 1. Entry points and their controls

| Entry point | Control to confirm | Where it is tested |
| --- | --- | --- |
| Five admin controllers (`src/Controller/Admin/`) | Action granted in `Permissions\ReaAcl::GRANTS` or listed in `ADMIN_ONLY`; POST and CSRF token before any write; permission over the item, not only the action | `ReaAclTest`, `probe`, `rea-roles-check` |
| REST API, native forms, batch edits | `ReaWriteAssertion`, `ReaWriteGate`, `ReaWriteGuard`, `Module::guardWorkflowValues` (ADR-0026) | `ReaWriteGateTest`, `ReaWriteGuardTest`, `rea-write-check` |
| Uploads of the wizard | `UploadPolicy` reads the type from the content; the token of `WizardUploadStore` belongs to its user | `wizard-check` |
| Files of a REA (PDF, ZIP, `.elpx`) | Limits of size and entries in `ContentExtractor`; XML without entities or network; `proc_open` with an argument array | `test/Service/Content/` |
| `oer:import-lot` | `LotUrlPolicy`: https and allowed hosts, also after a redirect; acts as a named user | `import-lot-check`, `test/Service/Import/` |
| Text from the AI provider | Data, not orders: ids checked against the curriculum, nothing written until a person confirms (ADR-0007) | `ResponseParserTest`, `ProposeRunnerTest` |
| Jobs and `oer:*` commands | Run as whoever launched them; simulate unless told to write | `test/Job/`, `test/Cli/` |

## 2. What to search for

A match is a place to read, not a finding.

```sh
# Commands, code and files
git grep -nE '\b(eval|unserialize|shell_exec|passthru|exec|proc_open|popen)\s*\(' -- src Module.php data view
# SQL written by hand: every value must be a parameter
git grep -nE 'executeQuery|executeStatement|fetch(All|One|First|Associative)|->andWhere\(' -- src Module.php
# Output without an escaper (the helpers that already escape are left out)
git grep -nE '<\?(php echo|=)' -- view | grep -vE 'escape|translate|->url|partial|\(int\)'
# HTML built in JavaScript
git grep -nE 'innerHTML|insertAdjacentHTML|outerHTML|document\.write|\.html\(' -- asset/js
# Secrets: neither printed, logged, exported nor in the repository
git grep -nE 'API_KEY|apiKey' -- src view
git grep -nIE '(\bsk-[A-Za-z0-9_-]{20,}|BEGIN [A-Z ]*PRIVATE KEY)' -- ':!vendor'
```

## 3. Questions that searches do not answer

- **Another person's REA.** A proposer who sends the id of someone else's REA to every action that takes `id`: panel,
  history, wizard, re-cataloguer, undo, AI proposal, batches. The answer must not reveal its data either.
- **The state.** The same request on a REA in each state: draft, proposed, rejected, published, discarded.
- **Privacy.** What an anonymous visitor reads from `/api/items`: no status, note, curator's name or private
  annotation (`private-annotations-check`; ADR-0023).
- **Stored text.** Titles, reasons, names of terms and AI text printed in HTML, in attributes, in JSON inside
  `<script>` and in CSV (a cell that begins with `=`, `+`, `-` or `@`). The seed REA of the disposable instance
  has markup in its title for this. Unescaped HTML is legitimate only for `DeclarationHtml` (ADR-0043).
- **Races.** Two curators on the same REA: is the second write refused as `stale`, or does it erase the first?
- **Cost.** Who can launch paid AI calls, and what limits a batch.

## 4. Dependencies and pipeline

`composer audit` runs in phase 1. Check that only `smalot/pdfparser` and its own requirements travel in the ZIP. For
changes in `.github/`, use `github-actions-hardening`; this repository uses version tags, not SHAs, by decision.
