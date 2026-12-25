# The disposable Omeka S

`scripts/disposable-omeka.sh up` starts the image of `docker-compose.yml` with MariaDB and mounts this checkout **read
only**: an edit is seen at once, and nothing inside can change the repository. Everything it creates carries the label
`oermanager.verify=disposable`, and `down` removes only that. It listens on 127.0.0.1:8099 (`VERIFY_PORT`) and does not
touch the containers of `make up`. `VERIFY_DB=sqlite` tests the engine of the development instance instead.

`blueprint.json` installs Omeka S and the module. Its vocabularies come from the network; if they cannot be downloaded,
the log says «blueprint not applied» and the seed creates a **test subset** with the terms the module names. That is
enough for the module, but the blueprint itself is then unverified: report it as SKIP.

## What a clean instance has and lacks

It has two sites, a REA template that only requires the title, and one draft REA. It lacks IsolatedSites, CustomVocab,
the curriculum (`cur:`), thematic axes and a complete REA.

`check` passes its arguments to the harness. Read the header of a harness before running it: it says what it writes.
`E` is the administrator, `admin@example.com`.

| Harness | On a clean instance |
| --- | --- |
| `search-filters-check`, `private-annotations-check`, `rea-seal-check`, `history-titles-check E`, `queue-check E`, `curriculum-site-check 1` | Pass |
| `governance-batch-check --write E 5`, `governance-batch-undo-check --write E 5`, `batch-ai-check --write --disposable-curator` | Pass |
| `licence-check --write E`, `drawer-details-check` | Pass, with some checks skipped by the harness: count them as SKIP |
| `acl-check` | Two failures, both «hereda de site_editor»: they need IsolatedSites. Any other failure is real |
| `wizard-check --write` | Two failures on «declared anchoring»: they need the `elpx` extension allowed. Any other is real |
| `config-page-check --write` | «el formulario valida» fails: the harness sends `oermanager_llm_decision_enabled` empty and a browser omits it. Save the page by hand instead |
| `rea-roles-check 1 2`, `recatalog-rules-check 1` | Need IsolatedSites and a complete, aligned REA |
| `rea-write-check` | Stops at row 3 with a foreign key error. It is a real fault of the module without IsolatedSites (diagnosed on 2026-12-25): the proposer then inherits from `author`, cannot see the private annotation a curator left on the status, and Omeka cannot delete the value. Until it is fixed, the rest of the harness needs IsolatedSites |
| `cur-*`, `curriculum-*` except the site one, `columns-check`, `stats-check`, `import-lot-check`, `materia-multi-curso-check`, `retired-term-check`, `subject-derivation-check`, `classifier-cur-check`, `detail-panel-check`, `collection-filter-check`, `advanced-search-check` | Need the curriculum: SKIP |

To cover the rest, put IsolatedSites (with Common and Log), CustomVocab and EducationalCurriculum in the instance and load
the curriculum as `docs/deployment.md` §2 to §5 says. If the owner offers a copy of the development catalogue, ask before
writing to it, even with a harness that cleans up.

This table describes a moment. When a harness changes its result, find out why before updating it.

## The two checks of this skill

- **`probe`** takes the actions from the controllers and the expected permissions from `ReaAcl::GRANTS`, so it covers a
  new action without changes. It proves that the server applies the declared matrix and that nothing is written without
  a token. It does not prove that the matrix is the right one: compare that with ADR-0023 and ADR-0026.
- **`browser-smoke.cjs`** goes in as administrator, who sees everything. A page that opens without errors can still be
  wrong: look at the screenshots, and repeat the flow of interest as proposer and as curator.

Run them one after another, not at the same time as a harness: `probe` compares the whole database before and after.

If Docker is missing, phase 4 is SKIP. In a cloud session the daemon may be stopped: `dockerd` starts it.
