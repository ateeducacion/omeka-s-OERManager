# Architecture and code quality

PHPStan and Psalm are excluded by the owner (AGENTS.md): do not add them. Read, search and measure instead.

## 1. Project constraints

Each one is a yes or a no. A violation without an ADR that allows it is a High finding.

| Constraint | How to check |
| --- | --- |
| Core extended, never patched (NFR-001) | Integration only through `attachListeners`, `config/module.config.php` and native mechanisms |
| No Doctrine tables (NFR-002) | `git grep -nE '@Entity|ORM..Entity|CREATE TABLE' -- src Module.php data` gives nothing |
| RDF writes keep the other values | Every `->update('items'` in `src/` sends `clear_property_values` with `collectionAction => append`, or no RDF values at all. See `rdf-curation` |
| The audit ledger only grows (ADR-0002, ADR-0015) | `dcterms:provenance` never reaches `clear_property_values` |
| Curriculum is read only (ADR-0039) | No `create`, `update` or `delete` of an item with a `cur:` class |
| Curriculum searched step by step (NFR-004) | No query without a page or parent limit, except where an ADR measures it |
| Status changes only through `WorkflowService` (ADR-0026) | Nobody else writes `curation:status` |
| Properties resolved by term | No fixed property, class or site id in `src/` |
| PHP 8.2 and Omeka S `^4.0.0` (ADR-0030, NFR-007) | `composer.json`, `config/module.ini`, and the `php_minimum` job of CI |
| Translatable strings (NFR-005) | A new visible string goes through `translate` or `// @translate` and is in `language/*.po` |

## 2. Design

Start from the size and the direction of the dependencies, then read what stands out:

```sh
git ls-files 'src/*.php' 'asset/js/*.js' | xargs wc -l | sort -rn | head -15
git log --since='6 months ago' --format= --name-only -- src asset/js | sort | uniq -c | sort -rn | head -15
git grep -nE '^use OERManager.(Controller|Form|Job)' -- src/Service      # services must not depend on what calls them
git grep -nE "from '\.\./ui/|document\.|window\." -- asset/js/core        # core/ is pure by contract
```

A large file that also changes often is where to read first; size alone is not a finding. Look for:

- **Responsibilities.** Controllers read the request, check the permission and answer; the rule lives in a service.
  A rule written twice (PHP and JS, or two services) must have one owner or a test that compares both.
- **Boundaries.** Services receive their dependencies; the service locator stays in `Module.php`, factories, jobs
  and commands. The AI providers are reached only through `LlmClientInterface` and `HttpTransportInterface`.
- **Every write path.** The panel, the native form, the REST API, batch edits, jobs and `oer:*` commands reach the
  same rule. The repeated failure in this module is a rule applied in the panel and missing in another path.
- **Lifecycle.** `install`, `upgrade` and `uninstall` can run twice, and leave no user with an unknown role.
- **Cost.** Queries inside a loop over REA: measure them on the disposable instance before calling it a fault.
- **Failure.** An error is logged or shown, never swallowed; a job stopped half-way leaves valid data.
- **Dead code.** Routes, services, settings, CSS and JS that nothing uses. Search for the name as a string too.

## 3. Quality of the tests

Coverage says that a line ran, not that something would notice if it were wrong.

- Choose the few rules that matter most (`ReaWritePolicy`, `ReaAcl`, `RecatalogRule`, `IntegrityPolicy`,
  `RecatalogService`, `WorkflowStatus`) and read their tests: is the refused case asserted, or only the allowed one?
- When in doubt, prove it: in a temporary copy of the repository, never in the working tree, reverse one condition
  and run its test. If it still passes, that is a finding. For a whole class use `omeka-s-mutation-testing`.
- A fake that accepts everything hides the contract with Omeka. What depends on the core needs a harness of
  `test/container/`; CI does not run them, so an old one can be broken without anyone knowing.

## 4. Documentation

`docs/requirements.md`, `docs/traceability.md` and `docs/backlog.md` agree with the code for what is verified. A
requirement marked done without a test or harness that shows it is a finding.
