# Changelog

What changes for the people who use, install or run OERManager. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the versions follow
[Semantic Versioning](https://semver.org/). The full history of each `TASK` is in the backlog of the
[repository](https://github.com/ateeducacion/omeka-s-OERManager/tree/main/docs).

## [Unreleased]

### Added

- The list of resources can be filtered by those without a course, a subject, saberes or criteria, and by «Todos menos
  los descartados». (TASK-116)
- «Importar lote», for global administrators: upload a `lote.json`, simulate it and import it from the result, without a
  console. It does the same as `oer:import-lot`, and its simulation also checks that the files respond. (TASK-118)
- «Integridad», for global administrators: the report of `oer:integrity-check`, resource by resource, with its CSV.
  (TASK-118)

### Changed

- Statistics has tabs, each with its own address: Resumen, Cobertura, Calidad, Revisión, Uso, and Explorar y descargar.
  It opens on the summary. The figures open the list of their resources when the list can bring the same ones. The map
  shows one stage at a time, counts public resources and shows apart those not published yet. The coverage CSV has two
  amounts, `públicos` and `sin publicar`, instead of `conteo`, and every CSV ends with a row that says its date, its
  period and how many resources it is computed on. (TASK-116)
- Statistics: the proposals that wait are the same as in the menu, also those older than the history. Each Creative
  Commons licence has one row, whatever text was stored with it, and there is a row for the resources without a
  licence. Each block says how many resources it is computed on. Completeness lists its reasons, those that stop a
  publication first, also in the CSV. The colours of the map mean fixed amounts: 1, 2–4, 5–9 and 10 or more. A term
  that cannot be read no longer shows its internal number. The CSV of the review has one more row, the proposals
  without a known date. (TASK-115)

### Removed

- The movable cards of the statistics. The order and the folded stages that each user saved are no longer read; the
  stages can still be folded. (TASK-116)

## [1.0.0] - Unreleased

The contents of the last release candidate, once accepted by real users on a copy of the production site.

## [1.0.0-rc.2] - 2026-12-27

Second release candidate, for the rehearsal of the deployment and the acceptance. **Not for production yet.** What
changes since 1.0.0-rc.1:

### Changed

- `oer:import-lot` deploys SCORM packages with the LearningObjectAdapter module when it can import them by
  URL (a version later than 1.0.1). Otherwise they are loaded as ZIP files, as before, and the result says
  why. (TASK-072)

### Added

- The history shows each proposal, rejection with its reason, withdrawal and publication. Whoever proposes
  again a rejected resource can answer the curator. (TASK-103)
- The wizard accepts resources that belong to no course, always asks for the rights holder, says what is
  missing before moving on and shows the curriculum in full. (TASK-104)
- The menu separates «Propuestas pendientes» from «Públicos sin publicar», and each proposal says who sent it
  and how long ago. The drawer warns of possible duplicates before publishing and opens on the resource.
  The resource type can be assigned in batch. (TASK-106)
- Giving somebody a REA role also gives them permission on the REA and «Currículo» sites. A proposer lands on
  «Mis recursos educativos» after signing in, and no longer gets an error page. A permission that an administrator
  removes stays removed, also when the person goes from one REA role to the other. If the «Currículo» site changes,
  its permissions are moved by hand: see step 7 of the deployment runbook. (TASK-107, #191)
- Themes, and the course with its subject, can be assigned in batch, with preview and undo. A resource that
  already has knowledge or criteria keeps its course. (TASK-108)
- The wizard asks, without requiring it, for the language, the duration in minutes, the accessibility features and
  the use of artificial intelligence. (TASK-109)
- E-mail notices, off by default: the team hears of each proposal, and its author of the rejection, with the
  reason, or the publication. (TASK-110)
- The statistics show the review service: proposals waiting, days until the decision, decisions and reasons to
  reject or discard, with their CSV. (TASK-111)
- Count of openings and downloads of each published REA, off by default and without personal data, with its block
  in the statistics and its CSV. (TASK-112)
- «Mis recursos educativos» shows the openings and downloads of each published REA, and offers its record of
  publication to print when an administrator turns it on. (TASK-113)

### Fixed

- When Omeka refuses a change because the resource lacks fields that its template requires, the panel, the workflow
  and the batches name those fields instead of answering «Error inesperado». (TASK-102)
- Whoever creates a resource can no longer write the curators' accessibility warning, which was shown to visitors
  once published. (TASK-114)
- The panel, the wizard and the record of publication refuse items that are not educational resources of the
  catalogue. (TASK-114)

## [1.0.0-rc.1] - 2026-12-24

Release candidate of the first version, to rehearse the deployment and the acceptance. **Not for production yet.**
It manages the `lrmi:LearningResource` items (REA) of an Omeka S catalogue.

### Catalogue

- Master view of the REA with its own configurable columns, quick filters, advanced search and filter
  chips. (TASK-003, TASK-028, TASK-045, TASK-096)
- Detail drawer with four tabs: curriculum, governance, resource and history. When it leaves a REA that
  was changed in it, the row of the table shows the change. (TASK-034, TASK-090, TASK-094)
- Integrity check of each REA: required fields, licence, curricular anchoring, links and downloadable
  file. (TASK-005, TASK-084)
- Statistics with a coverage map by subject and course, filters by year, stage and course, and CSV
  export. (TASK-006, TASK-047)

### Curation

- Re-cataloguer: course, subject, knowledge, criteria and thematic axes chosen from the curriculum, with
  a review before writing. At most three axes, suggested from the subject. (TASK-004, TASK-064, TASK-065,
  TASK-086)
- Licence, authorship, publisher, rights holder, source, resource type and accessibility warning, one
  REA at a time; the licence and authorship also in batches. (TASK-028, TASK-083, TASK-095)
- History of every curation change, private, with undo for single changes and for governance batches.
  (TASK-007, TASK-028, TASK-074)
- Seal of open educational resource derived from the licence. (TASK-085)

### Workflow

- Two roles, proposer and curator, and the states Borrador, Propuesto, Rechazado, Descartado and
  Publicado. The visibility and the writes of a REA follow them on every path, Omeka's own form and API
  included. (TASK-067, TASK-078, TASK-079)
- Curation queue with its counter, and the next REA one click away. (TASK-070)
- «Mis recursos educativos» and a guided wizard to add a REA from its files. It offers the anchoring that an
  eXeLearning package declares and suggests the resource type. (TASK-077, TASK-080, TASK-082)
- «Mis recursos educativos» shows the anchoring and one next step per REA, and its titles open the detail drawer:
  read, propose, withdraw or continue without Omeka's native page. (TASK-099)
- Responsible declaration, accepted and recorded with each proposal. Its text is written on the configuration
  page with a visual editor: bold, italics, lists and links. (TASK-088, TASK-098, TASK-100)
- One REA seal and one state badge on every page. The badge also says the visibility, and warns when both disagree.
  (TASK-098)
- Reasons to reject and discard from controlled lists. (TASK-039, TASK-083)

- The curriculum and the thematic axes are read only for proposers and curators, although they hold a
  permission on the site that shows them. (TASK-097)

### AI assistance (optional, off without a configured model)

- Proposal of the curricular anchoring and the axes from the REA's metadata and files, with a reason for
  each knowledge and criterion. A person reviews it before anything is written. (TASK-010, TASK-015,
  TASK-019, TASK-023, TASK-091)
- Proposals in batches, in the background. (TASK-011)
- Reads PDF, ZIP, SCORM and eXeLearning packages, and images if vision is enabled. Enabling it sends the
  content of the files to the configured provider. (TASK-019, TASK-053, TASK-060)

### Administration

- Configuration page in the admin menu, where vocabularies, sites and item sets are chosen by name.
  (TASK-029, TASK-092)
- Commands for omeka-s-cli: integrity, statistics, configuration, lot import, and migration and links of
  the thematic axes. See the README. (TASK-072, TASK-086)

### Requirements

- Omeka S 4.0 or later and PHP 8.2 or later. **Omeka does not check the PHP version when a module is
  installed from a ZIP.**
- The curriculum is loaded by the EducationalCurriculum module; OERManager only reads it.
- PHP's `zip` extension to read packages.
- Before installing in production, follow the deployment runbook of the repository
  ([docs/deployment.md](https://github.com/ateeducacion/omeka-s-OERManager/blob/main/docs/deployment.md)).
