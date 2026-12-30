# TASK-072: the `lote.json` format for importing a migration lot

**Status:** proposal of 2026-12-18, to be agreed with `memoria-rea-ate` (T-607) before implementing the import
command. Owner decision of 2026-12-18: OERManager imports `lote.json` through its own workflow
([backlog](../../backlog.md), TASK-072).

## 1. Why a contract

`scripts/migracion/lote.py` (memoria, branch `t-607-migracion-wordpress`) writes one record per resource. Today
the file mixes three things:

- the values that would be loaded;
- hints for people (`*_pista`, `pistas_tematica`, `licencia_pista`);
- the results of the pre-check (`estado`, `bytes`, `contenido`, `destino`).

`cargar.py` adds Formidable knowledge (`TIPOS`, licence labels) and writes `curation:status` itself.

The import command must read only what it is meant to write, and must treat the file as untrusted data. So the
format separates the two sides:

- **The memoria repository maps the source.** Formidable columns, LOMCE → LOMLOE, formats → resource types and
  licence codes → URIs are decided there, in its correspondence tables.
- **OERManager maps to Omeka.** Property ids, data types, CustomVocab ids, visibility, workflow state, item set and
  site are decided here, from the module's settings. The module knows nothing about Formidable.

## 2. Rules the import applies to every value

1. **Nothing is invented.** A value the module cannot resolve is dropped and reported. Examples: a licence URI
   outside the approved vocabulary, a resource type that is not a term of the configured vocabulary, a
   curriculum identifier with no current `cur:` term. The record is still imported without that value.
2. **The workflow is the module's.** The file never carries `curation:status`, `curation:note`, `o:is_public`,
   owner, site or Omeka ids. Each resource is created private and in Borrador. It then goes through the real
   «Proponer» transition (`WorkflowService::propose`), whose curation event names the importing user.
3. **Visibility is the module's.** Every value is public except `dcterms:provenance` and the import key, which
   are private.
4. **Idempotent.** `key` identifies a record across runs. If an item of the REA class already carries it, the
   record is skipped and reported, never duplicated or overwritten.
5. **Fetching is bounded.** Media and the thumbnail are fetched only over `https`, only from hosts the operator
   allows on the command line, and up to the instance's upload limit. Everything else is refused per medium; the
   rest of the record is kept.

## 3. File

A JSON object in UTF-8:

```json
{
  "format": "oermanager-lot/1",
  "lot": {
    "key": "rd-patrimonio-01",
    "title": "Migración Recursos Digitales · Patrimonio de Canarias (piloto)",
    "description": "Lote piloto de la migración desde Recursos Digitales (T-607)."
  },
  "resources": [ { "...": "one record per resource, section 4" } ]
}
```

- **`format`** (required) is the contract version. The module refuses a version it does not know.
- **`lot.key`** (required, `[a-z0-9-]{1,64}`) names the lot's item set. The item set is created private on the
  first run and reused on later runs, found by this key in its `dcterms:identifier`. `title` is required,
  `description` optional.
- **`resources`** (required) holds 1 to 500 records. A larger lot is split.

The pre-check report (`informe.md`) and the hints stay in the memoria repository. They are not part of the file.

## 4. Record

| Key | Type | Required | Written as | Notes |
| --- | --- | --- | --- | --- |
| `key` | string | yes | `dcterms:identifier` (private) | Import key, unique in the file, `source:id` (`formidable:1234`). Drives idempotency |
| `identifiers` | string[] | no | `dcterms:identifier` | Other public identifiers (`formidable-clave:…`) |
| `dcterms:title` | string | yes | literal | — |
| `dcterms:description` | string | no | literal | Plain text. HTML and external links are already removed upstream |
| `dcterms:abstract` | string | no | literal | — |
| `dcterms:creator` | string[] | no | literal | People, or the body for a collective work (ADR-0027 addendum 1) |
| `dcterms:publisher` | string | no | publisher vocabulary term if it matches, else literal | Matched like the wizard does (`oermanager_publisher_vocab_id`) |
| `dcterms:rightsHolder` | string | no | literal | Absent until known: no seal without it |
| `dcterms:license` | URI | no | URI of the licence vocabulary (`oermanager_licence_vocab_id`) | Exact URI with version. Outside the vocabulary: dropped, reported (`missing_license` blocks publishing, ADR-0028) |
| `dcterms:provenance` | string | no | literal (private) | Origin, default licence version, anchoring origin |
| `dcterms:language` | string | no | literal | — |
| `dcterms:created` | `YYYY-MM-DD` | no | literal | Date in the source |
| `lrmi:learningResourceType` | string | no | term of `oermanager_resource_type_vocab_id` | One term, exact label. The REA template admits one. The choice among several source formats is made upstream |
| `schema:targetPopulation` | string[] | no | literal | — |
| `lrmi:educationalLevel` | string[] | no | link to the `cur:Curso` with that `dcterms:identifier` | Declared anchoring (as ADR-0029). Current terms only |
| `schema:about` | string[] | no | link to the `cur:MateriaCurso` with that `dcterms:identifier` | Declared anchoring. A subject whose course is not among `lrmi:educationalLevel` is still written; integrity grades it (ADR-0016) |
| `dcterms:relation` | string[] | no | link to the term of the configured axes set | Thematic axes by term identifier, once TASK-086 exists; at most three |
| `links` | object[] | no | `schema:url` (URI with label) | `{ "url": "https://…", "label": "…" }`. Internal links to keep only |
| `thumbnail` | URL | no | asset, item thumbnail | Not a medium, so it never counts as the downloadable |
| `media` | object[] | no | media, in order | See below |

**`media` entries:**

```json
{ "url": "https://www3.gobiernodecanarias.org/…/actividad.zip", "role": "resource",
  "kind": "scorm", "title": "Actividad interactiva" }
```

- **`role`:** `resource` (the resource itself) or `gallery` (screenshots, loaded after the resource's files).
  The import reports a record whose only media are `gallery`, because OERManager cannot tell a screenshot from
  the resource (`missing_downloadable` passes).
- **`kind`:** `file`, loaded with the `url` ingester, or `scorm`, downloaded and uploaded with the
  `LearningObject` ingester when that module is active. Without it, the medium is refused and reported.
- **`title`:** optional. It defaults to the file name.

Unknown keys are ignored and listed once in the result, so the memoria repository can add fields without
breaking the import.

## 5. Command and result

```text
omeka-s-cli oer:import-lot <lote.json> --site <id> --as <user email> --allow-host <host>… [--dry-run]
```

It is an `omeka-s-cli` command like `oer:integrity-check` and `oer:resync-derived` (README).

- **`--site`:** the target site. For phase 3 this is the resources channel site still to be defined; locally
  and on PRE, the test site.
- **`--as`:** a user with the curator role. That user owns the items and is the contributor of the «Proponer»
  event. Never run it anonymously.
- **`--dry-run`:** validates and resolves everything, fetches nothing, writes nothing, and produces the same
  result.

The result is written next to the input as `resultado.json` and summarised on screen:

```json
{
  "format": "oermanager-lot-result/1", "lot": "rd-patrimonio-01", "item_set": 812, "dry_run": false,
  "resources": [
    { "key": "formidable:1234", "outcome": "created", "item": 9051,
      "dropped": [ { "field": "schema:about", "value": "asig:XX99", "reason": "no current cur: term" } ],
      "media": [ { "url": "https://…/actividad.zip", "outcome": "created", "medium": 33120 } ],
      "blocks_publishing": [ "missing_license" ], "warnings": [ "only_gallery_media" ] }
  ]
}
```

- **`outcome`:** `created`, `skipped` (key already present), `failed` (with a reason; nothing is left half
  created) or, in a dry run, `would_create`.
- **`blocks_publishing`:** comes from `IntegrityPolicy::PUBLISH_GATE_BLOCKS` on the created item. It is the real
  gate, not an estimate. The memoria's lot report can be rebuilt from this file.

## 6. What changes in the memoria repository

1. `lote.py` writes the object of section 3 instead of a bare array. It moves the hints and the pre-check
   fields to its own report, or to a side file.
2. Field renames:
   - `origen.id_formidable` → `key` (`formidable:N`);
   - `schema:about_candidatos` → `schema:about`;
   - `miniatura` → `thumbnail`;
   - `medios` → `media` (`papel` → `role`, with `recurso`/`galeria` → `resource`/`gallery`; `paquete: scorm`
     → `kind: scorm`);
   - `enlaces` with `destino: se conserva` → `links`.
3. The resource type is resolved upstream to one exact term. This is the `TIPOS` table and the choice by first
   file that `cargar.py` does today.
4. `cargar.py` is retired once the command exists. Until then it is only for the local instance.

## 7. To agree before implementing

1. **The field names of section 4.** English structural keys and RDF terms as keys, as proposed, or Spanish
   keys as `lote.py` uses today.
2. **A key that already exists.** The proposal skips and reports. Updating a record on a rerun would need its
   own rules (what to overwrite, the curator's edits since) and is left out.
3. **The lot size cap** (500 per file), and whether PRE needs a larger one.
4. **Themes.** `dcterms:relation` stays optional until TASK-086 delivers the vocabulary. No lot is loaded in
   production without it.

## 8. Tests the implementation needs

- **Contract:** the version is refused when unknown; required keys; unknown keys listed once.
- **Resolution:** each vocabulary and `cur:` lookup, with dropped values reported, never invented.
- **Workflow:** the item is private, in the lot's item set and site, and Propuesto through `propose()` with its
  curation event; the file cannot set status, visibility or owner.
- **Idempotency:** a rerun skips every record; the lot's item set is reused.
- **Fetching:** a disallowed host, `http`, an oversize file and a non-SCORM `scorm` medium are each refused
  without losing the record.
- **Dry run:** no write and no fetch, with the same result as a real run.

## Addendum 1 (2026-12-18): agreed

The memoria repository adopted the format in `memoria-rea-ate` PR #5 (closes its issue #4; commits `9ae5a92` and `87ec0aa` on `t-607-migracion-wordpress`). The four points of section 7 are settled as proposed:

1. English structural keys and RDF terms as keys.
2. A key that already exists is skipped and reported, never updated.
3. At most 500 records per file; a larger lot is split into `lote-01.json`, `lote-02.json`… with the same lot key.
4. `dcterms:relation` stays optional until TASK-086; no lot is loaded in production without it.

`lote.py` now writes hints and pre-check results to a separate `comprobacion.json`. Its media carry only `url`, `role`, `kind` and `title`.

Package rules decided upstream that the command must honour (guidelines § 6):

- **SCORM up to 50 MB:** `kind: scorm`, deployed by LearningObjectAdapter.
- **SCORM from 50 to 100 MB:** also `kind: scorm`, but run off-hours because it is unpacked in memory. The memoria report lists them first; the command needs no flag for it.
- **Larger ZIP files and SCORM inside a folder:** `kind: file`.
- **eXeLearning 3 (`.elpx`):** `kind: file`, played by the ExeLearning module. It is refused per medium when it exceeds the instance's upload limit.
- **Exports of an `.elpx` that is in the same entry:** left out of the lot.

The `oer:import-lot` command can now be implemented. Only loading real lots in production waits for TASK-086.

## Addendum 2 (2026-12-18): implementation

`oer:import-lot` is implemented on branch `feature/task-072-import-lot`:

- **Classes:** `LotFile` (contract), `LotUrlPolicy` (https and allowed hosts), `LotImporter` (the steps), `LotLookup`/`OmekaLotLookup` (read-only catalogue lookups) and `LotFetcher`/`OmekaLotFetcher` (sizes and thumbnails). The command is `Cli\ImportLotCommand`.
- **Order of the steps:** the same as the wizard (ReaWizardSave): item, governance, anchoring and axes, media, template, «Proponer». The wizard's minimum rule is not applied, because the initial import lands in Propuesto whatever it lacks (ADR-0023 §3). What it lacks is reported in `blocks_publishing`.
- **Command options:** the details differ from section 5.
  - `--allow-host` takes a comma-separated list; an entry starting with a dot allows its subdomains.
  - `--max-mb` caps each medium (default 100).
  - `--as` must be a `rea_curador` or a global administrator.
  - The result goes next to the lot: `lote.json` → `resultado.json`, `lote-02.json` → `resultado-02.json`.
  - The command exits 1 when a record fails.
- **SCORM:** the LearningObject ingester accepts only an HTTP upload (`Uploader` requires `is_uploaded_file`). Owner decision: ask for a path the command line can use (ateeducacion/OmekaS-LearningObject#41). Until then a `kind: scorm` medium is loaded with the core `url` ingester as a downloadable ZIP and reported as `scorm_as_zip`.
- **Thumbnail:** the assets API also needs an HTTP upload. The thumbnail is downloaded with `Omeka\File\Downloader`, validated with the core's asset rules and stored as `AssetAdapter` stores an upload.
- **Tests:** host tests for every class and the command. The container check `test/container/import-lot-check.php` runs the real services as a dry run and is read only (9 OK). The `omeka-s-cli` in the development container (0.14.1) has no extension commands, so the command itself has not run there yet.

## Addendum 3 (2026-12-18): security review

An automated security review of the first push found three issues, fixed before merging:

- **Redirects (SSRF).** The URL policy checked only the URL in the file, and Omeka's HTTP client follows redirects. Now every medium and thumbnail is probed with a HEAD request that does not follow redirects. Each hop, up to three, is checked against the policy, and the final URL is the one downloaded.
- **Size cap.** A server that announced no size, or the thumbnail, bypassed `--max-mb`. Now a medium or thumbnail without an announced size, or with a non-2xx answer, is refused, and the thumbnail goes through the same checks.
- **Links (XSS).** `links` were written as `schema:url` values, which the views render as `href`, without checking the scheme. Now a link that is not http(s) (`javascript:`, `data:`) is dropped and reported.

**Follow-up (same day).** A second pass flagged the gap between the probe and Omeka's own download (TOCTOU).
It is closed: the import now downloads each medium and thumbnail itself, once, with curl. The download is https
only, does not follow redirects (a redirect at download time fails that medium) and stops past `--max-mb` while
reading. The local copy is then staged in `WizardUploadStore` and ingested by the module's own `oermanager_wizard`
ingester, which makes no request. The core `url` ingester is no longer used, and the ingester's label now
covers both uses.

## Addendum 4 (2026-12-20): code review of PR #141

An independent review found ten issues. Nine are fixed:

- **Failed rollback.** A rollback that fails no longer stops the lot. The row names the half-built item so it can be removed by hand.
- **Thumbnail.** A thumbnail that cannot be fetched or stored only warns (`thumbnail_failed`); it never fails the record.
- **Integrity report.** It runs after every write has succeeded. If it fails, it warns (`integrity_check_failed`, `blocks_publishing: null`) and never deletes the created REA.
- **Dry run.** It writes `resultado.dry-run.json`, so it never overwrites the result of a real run. A JSON encoding failure is now an error, not an empty file.
- **Relative redirects.** They resolve as RFC 3986 says (`LotImporter::resolveLocation`).
- **Proxy and CA.** The curl download honours the proxy and CA settings of Omeka's `http_client`.
- **Temporary files.** A file that cannot be staged no longer leaves a temporary file behind.
- **Cut values.** Texts over 10,000 characters and lists over 50 values are reported in `dropped`.
- **Keys.** A key ending in a newline is refused.

**Deferred.** The entity manager is not cleared between records. Clearing it detaches the session user that the staged files and the workflow need, so it waits for a measurement on a real lot of 500 in phase 1. The REA class is now read once per lot.

## Addendum 5 (2026-12-21): the command runs in the development container

The development image `erseco/alpine-omeka-s` (tags `develop` and `4.2`) now installs omeka-s-cli 1.0.1, which loads extension commands; addendum 2 noted that 0.14.1 did not. In the local container all six `oer:` commands are listed. A one-record dry run, `omeka-s-cli oer:import-lot lote.json --site 1 --as <admin> --allow-host .gobiernodecanarias.org --dry-run`, reported `would_create`, wrote `resultado.dry-run.json` and created nothing. `test/container/import-lot-check.php` still gives 9 OK. The `develop` tag moved to Omeka S 4.3.0, so a local database from an older image needs `core:migrate`; back it up first. Phase 1, a real local run of a memoria lot, can start.

## Addendum 6 (2026-12-21): phase 1, first real local run

Lot `rd-prueba-072` from the memoria repository: 13 resources chosen to cover the cases of this spec (courses and course subjects, SCORM, galleries, a resource without licence, one without type, a medium over the limit). Local container, REA site 1, run as a global administrator, `--allow-host www3.gobiernodecanarias.org`, default `--max-mb 100`.

- **Before.** The dry run skipped 4 keys: an earlier `cargar.py` run (2026-12-14) had loaded them over REST, without the propose transition. The owner had the 8 items of that run and their item set deleted (database backed up first), so all 13 went through the module.
- **Result.** 13 created, private, in Propuesto through the real transition, in the lot's item set, with thumbnail; 52 media stored; the 2 SCORM packages as ZIP (`scorm_as_zip`). 47 s and 169 MB peak memory for the lot. A rerun skipped all 13 (idempotent).
- **Fixed: a stale report.** The first run reported `missing_rea_site` on 12 REA and `missing_downloadable` on 11 that had both. One process creates the whole lot, and two caches built for a web request went stale: the REA site's members (`ReaSite`, read once) and the item's media collection in the entity manager (the media are created by their own API calls). The importer now calls a hook before each report that refreshes the item and drops the site members (`ReaSite::forget()`). After the fix the report names only real blocks: `missing_license` (the resource without licence) and `missing_downloadable` (the one whose only file, 112 MB, was over the limit).
- **Fixed: a misleading warning.** `only_gallery_media` was given to a resource whose only medium was refused and which had no gallery. It now needs at least one gallery medium created and no resource file.
- **Open: a REA without template escapes the required fields.** Two records came without `lrmi:learningResourceType` (the source type «Web» has no correspondence). Omeka refuses the REA template, which requires it, so the importer leaves the template out and warns `template_not_set`. Without a template the checker requires nothing, so `blocks_publishing` is empty and the publish gate would let them through without a type. To decide: whether the checker applies the configured REA template's required fields to every REA, or the importer reports `template_not_set` as a block. **Decided (owner, same day): the checker applies them ([ADR-0034](../../decisions/0034-rea-template-required-fields-bind-every-rea.md)).** The two REA now show `missing_required` on `lrmi:learningResourceType` and cannot be published until a type is added.
- **Open: the result file of a rerun replaces the previous one.** `resultado.json` is per lot name, so rerunning a lot overwrites the report of the run that created the resources.
- **Open: 112 MB medium.** A resource file over `--max-mb 100` is refused and reported; the lot can be rerun with a higher limit for that resource, or the team decides the limit.

## Addendum 7 (2026-12-22): the two points phase 1 left open

- **The result of an earlier run is kept.** `resultado.json` is always the last run, so its readers do not change. Before writing it, the command renames an existing one after the time it was written (`resultado.20261221-103000.json`, with `-2`, `-3`… if that name is taken). If it cannot rename it, it stops without overwriting. A dry run still replaces the earlier dry run, which holds nothing that cannot be produced again.
- **`--max-mb` defaults to 1024, not 100.** The package rules of addendum 1 load a larger ZIP as a downloadable file (`kind: file`), and the old default refused exactly those. The limit is now a guard against a runaway download, not a rule about resources. The 100 MB threshold that remains is upstream and decides `scorm` or `file`. This also lets in an `.elpx` over 100 MB: the import does not go through PHP's upload limit, which was the reason to expect a refusal.
- **Download time.** One download may take up to an hour instead of five minutes, which a package of that size can need; a transfer under 1 KB/s for a minute is given up.
- **Correction to addendum 6.** It said a lot could be rerun with a higher limit for a refused file. It cannot: the resource already exists, so its key is skipped. To load a medium that was refused or failed, delete the item and rerun the lot; only that record is created again.

## Addendum 8 (2026-12-25): SCORM packages are deployed

OmekaS-LearningObject#41 is closed: its PR #42 added `ingest_url` to the `LearningObject` ingester. It is on that module's `main`, not in a release yet (the last one is 1.0.1), and `main` requires PHP 8.3.

- **What changes.** A `kind: scorm` medium goes through the same checks as before (host, redirects, announced size) and is then created with the `LearningObject` ingester and the final URL. This replaces the interim rule of addendum 2.
- **Fallback.** When the module is missing, too old or refuses the package, the package is loaded as a downloadable ZIP, as until now. The record warns `scorm_as_zip` and the medium carries `scorm_reason`. If the ZIP fails too, the medium is `failed`, with both reasons and no `scorm_as_zip`.
- **Accepted gap (owner, 2026-12-25).** The ingester downloads the URL itself with Omeka's `Downloader`, which follows redirects and has no size cap. For SCORM packages this reopens the gap between check and download that addendum 3 closed; every other medium keeps the single capped download. It was accepted because the hosts are the ones the operator allows with `--allow-host`. Closing it needs an ingester that takes a file already on the server.
- **File names.** The ingester takes the name from `o:source`, so a URL with a query string (`x.zip?v=2`) may be refused and fall back to ZIP.
- **Packages already loaded as ZIP** are not converted by a rerun, because their key is skipped: delete the item and rerun the lot.
- **Verified in a disposable Omeka S 4.2.1** (PHP 8.4, LearningObjectAdapter `655ed0b`), with the real command and small packages made with `simple-scorm-packager`: SCORM 1.2 and 2004 are deployed and open in a browser; deleting the item removes the ZIP and the unpacked files; a ZIP without a manifest, and any package with the module disabled, fall back to ZIP with `scorm_reason`; a rerun skips them.
- **Not verified yet:** packages from Recursos Digitales, and large ones.

## Addendum 9 (2026-12-30): the lot from the administration

TASK-118, [ADR-0054](../../decisions/0054-import-lot-from-the-administration.md). «Importar lote» runs the same importer as an Omeka job. The lot format does not change.

- **The result is the same `oermanager-lot-result/1`.** It has `"stopped": true` only when somebody stopped the job; the resources that were not reached are not in it.
- **The simulation of the screen also asks for each file** (HEAD). A file that does not answer, or passes the limit, is reported before importing; the thumbnail too, as the warning `thumbnail_refused`. `--dry-run` of the command still fetches nothing.
- **Where they are.** In the arguments of the job: `lot` and `result`, each one base64 of gzip of the JSON, and `counts`, the resources by outcome. `GET /api/jobs/:id` gives them in `o:args`.
