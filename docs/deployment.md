# Production deployment of OERManager 1.0

Runbook of TASK-071. **State: followed once on an empty Omeka S 4.3.0 with PHP 8.4 (2026-12-24), without AI, import
or public site; not yet on a copy of the mediateca.** That rehearsal comes first; whatever fails there is corrected here
before production.

Work in order: each step needs the ones before it. Every step says how to check it and how to go back. Steps
marked **[input]** wait for something this repository does not hold (list at the end).

Record the ids you create: the commands and the checks use them, and step 7 chooses the same things by name:

| What | Id |
| --- | --- |
| REA site · «Currículo» site | |
| Curriculum item set · axes `DefinedTermSet` item | |
| REA template | |
| CustomVocab: licences · resource types · publishers · rejection reasons · discard reasons | |

## 0. Before touching anything

1. Back up the database **and** `files/`, and test that the backup restores. It is the only rollback of the data
   loaded in steps 3, 8 and 9.
2. Write down the versions of Omeka S, PHP and every active module.
3. Agree the maintenance window. The mediateca is shared: installing modules affects every site.

## 1. Server

Run `php check.php /path/to/omeka-s --json report.json` (`tools/deploy/check.php`) as the web server's user and with
the PHP that runs Omeka's jobs. It only reads. Exit code 0 means no blocker, 1 at least one, 2 that something could
not be checked. It covers this table except what only the web side knows (web PHP's version, extensions and limits,
the web server's body limit) and the way out to the AI provider, which it lists to be looked at by hand.

| Need | Check |
| --- | --- |
| Omeka S 4.1 or later (EducationalCurriculum needs it; OERManager alone, 4.0) | Admin › System information |
| PHP 8.2 or later. **Omeka does not check this when a ZIP is installed** | `php -v`, web and CLI |
| `zip`, `mbstring`, `openssl`, `zlib` | `php -m` |
| glibc `iconv`; Alpine loses the text of most PDF | the probe in [requisitos-servidor.md](referencia/requisitos-servidor.md) §5 returns a string |
| `memory_limit` of 512M or more for jobs (PHP CLI) | `php -i` with the CLI's configuration |
| `upload_max_filesize`, `post_max_size` and the web server's body limit, for the largest package expected | step ① of the wizard shows it as «Hasta … por fichero» |
| Background jobs run | any Omeka job ends as «Completed» |
| HTTPS out to the AI provider, if AI is used | `curl -I` to its base URL from the server |
| Extension `elpx` allowed | Settings › Security |

Rollback: restore the previous PHP and web server configuration.

## 2. Modules

1. IsolatedSites and CustomVocab must be active. IsolatedSites **before** OERManager: the REA roles inherit from
   its `site_editor`. IsolatedSites 1.0.9 needs Common and Log.
2. Install EducationalCurriculum from its release ZIP. On 2026-12-24 it had no published release. **[input]**
3. Install OERManager from **its release ZIP**, not from a copy of the repository: extract it into `modules/`
   as `OERManager/` and install it in Admin › Modules.
4. Restart PHP after adding or replacing a module if `opcache.validate_timestamps` is off (`php -i`): it would keep
   running the old code.

Check: both appear active; `modules/OERManager/vendor/autoload.php` exists (without it no PDF text is read, and
nothing warns); «OER Manager» is in the menu of a global administrator.

Rollback: uninstall OERManager. It has no tables. Users with a REA role go back to `site_editor`; the RDF values
and the settings stay.

## 3. Vocabularies and curriculum

1. RDF vocabularies, with these prefixes: `lrmi` (`http://purl.org/dcx/lrmi-terms/`), `schema`
   (`https://schema.org/`), `curation` (`https://omeka.org/s/vocabs/curation/`) and `skos`. EducationalCurriculum
   installs `skos` if it is missing, and the Access module brings `curation`; without Access, import it from
   Access's `data/vocabularies/curation.ttl`. Do not import a second copy of one that already exists. The sources of
   `lrmi` and `schema` are in `blueprint.json` of the repository.
2. Create the «Currículo» site, **unpublished**, and choose it in Modules › EducationalCurriculum › Configure.
3. On the **Curriculum** page upload `curriculo.json`, `curriculo.json.sha256` and `cur.ttl` of the current
   release, review the report and apply it (about 2 and a half minutes for 15 438 items).

Check: `curation` has `status`, `note` and `data`; the page shows the loaded version and no term outside the
site. If there are any, run «Add the curriculum to the site».

Rollback: discard the import before applying. Once applied, only the backup removes the items cleanly:
uninstalling the module leaves them.

## 4. Lists

Create them in Admin › Custom Vocab. The module reads them by id and never creates them.

1. **Licences**, of URI type: canonical URI and label. A licence that only allows publication is one more entry,
   for example `http://rightsstatements.org/vocab/InC/1.0/` «Todos los derechos reservados».
2. **Resource types**. **[input]**
3. **Rejection reasons** and **discard reasons**, technical only. Do not load the lists of the TASK-039 spec:
   they are out of date. **[input]**
4. **Publishers**, optional; without it the publisher is free text.
5. **Thematic axes**: one `schema:DefinedTermSet` item, and one item per axis that points to it in
   `schema:inDefinedTermSet`, with its definition in `dcterms:description`. The 18 themes of the content team
   (2026-12-23) are in `test/container/provisional-vocabularies.json` of the repository, not in the package; that
   file also serves point 7 below and the migration of the previous axes.
6. Add the axes and their set to the «Currículo» site with Omeka's batch edit, *adding* the site.
7. Link each axis to the `cur:Materia` it groups (ADR-0036), once step 7 has the curriculum item set:
   `omeka-s-cli oer:link-axes axes.json --set <axes set id>` simulates; read the subjects without an axis and the
   names it did not find, then add `--write`. The file has one entry per axis: `{"themes": [{"id": "<the axis's
   dcterms:identifier>", "subjects": ["Biología", "materia:B6RO"]}]}`. It only adds links: repeat it after a
   curriculum release that brings new subjects. Without links, no axis is suggested; the rest works.

Check: a non-administrator of step 6 finds an axis when searching. Rollback: delete the lists; nothing uses them
until step 7.

## 5. REA site and template

1. Choose or create the REA site. Every REA belongs to it. **[input]**
2. Create the REA template with its fields, and assign `lrmi:learningResourceType` and `dcterms:license` to their
   CustomVocab. Mark the required fields: they block publishing for **every** REA, with or without the template
   (ADR-0034). Mark the axis (`dcterms:relation`) once the content team closes it (ADR-0028 §5). **[input]**
3. Do not mark a required field that the import cannot fill unless curators will complete it one by one.

Rollback: unmark the field; it stops blocking at once.

## 6. People

1. Give each person **one** role: «Proponente de recursos educativos» (`rea_proponente`) or «Curador de recursos
   educativos» (`rea_curador`). A curator can also propose. Other roles, `site_admin` included, get nothing from
   this module.
2. The role brings a permission on the REA site and a **viewer** permission on the «Currículo» site (ADR-0047), **if
   both sites are already chosen in the configuration (step 7)**. Otherwise, or for people who already had the role,
   give them by hand.
   **Give nobody else a permission on the «Currículo» site.** IsolatedSites does not look at the role of that
   permission: any other user who holds one, viewer included, can edit and delete the curriculum. OERManager
   prevents it only for its own two roles (ADR-0039).
3. By hand, **save the permissions page**: adding a user to the list saves nothing by itself.

Check, with a real person of each role and never as a global administrator (it hides permission faults): the
proposer sees «Mis recursos educativos» and the curriculum stages in the wizard; the curator sees the queue.

Rollback: write down the previous role of each user, and give it back.

## 7. Configuration

1. OER Manager › Configuración: choose by name what the table above records. Save, and then choose the default licence
   (its list comes from the saved licence vocabulary) and the rights holder. If a vocabulary is missing from a list,
   its type does not fit: licences need URIs, and the reasons need plain terms.
   Fill in «Tipo de recurso sugerido según el fichero», one line per type (`pdf, odt, docx = Documento`): empty,
   the wizard suggests none (ADR-0038).
   Write the text of the «Declaración responsable» (ADR-0040), with basic formatting if needed (ADR-0043): empty,
   proposing asks for none. **[input]**
   «Avisar por correo» (ADR-0050) is off. Before turning it on, check that Omeka sends mail (a password reset is
   enough), and write the address of the team's mailbox. **[input]**
   «Contar aperturas y descargas» (ADR-0051) is off too. Turn it on once the data protection officer knows, and
   include `files/oermanager-usage` in the backups. **[input]**
2. AI, optional: provider, base URL, models and key. The key is written there and never exported. «Activar
   visión» sends the files of the resources to the provider: switch it on only if that is authorised. The
   reference values are those of development, measured in `docs/evaluations/`.
3. With omeka-s-cli 1.0.1 or later, keep a copy: `omeka-s-cli oer:config-export -o oer-config.json`. The file
   holds ids, so it is valid only for the same installation: do not import the rehearsal's into production.

**If the «Currículo» site changes later**, the permissions do not follow it. OERManager looks only at the site
configured at that moment, also when a role is taken away or the module is uninstalled, and does not record which
permissions it gave. First write down the permissions of both sites: going back means restoring them by hand too,
because `oer:config-import` brings back only the settings. Then, on the permissions page of each site, and saving it:

1. On the new site, give «viewer» to everybody with a REA role. Saving those users again does not give it.
2. On the old site, remove the «viewer» permission of everybody with a REA role, and of whoever had one before and is
   still on that page. Leave the other users as they are. Skip this if the old site is also the REA site.
   If the old site still holds the curriculum, whoever keeps that permission can edit it once they have no REA role
   (step 6, ADR-0039).
3. Open both pages again: everybody with a REA role is on the new site and, unless it is the REA site, not on the old one.

Check: the configuration page saves without warnings about the sites, the item set or the suggested types.
Rollback: `oer:config-import` of the earlier copy.

## 8. Existing REA

No console is needed, except for point 2.

1. OER Manager › Integridad, «Preparar el informe», and download the CSV: the starting point. With a console,
   `omeka-s-cli oer:integrity-check --csv > integrity.csv`.
2. If they carry axes of an earlier vocabulary, set the new axes in the configuration and, at once, migrate them:
   `oer:migrate-axes <mapping.json> --from <id> --to <id> --as <curator's e-mail>` simulates; add `--write` after
   reading the result. Keep the report: `--revert` needs it.
3. On the configuration page, «Recalcular los valores derivados…» (or `omeka-s-cli oer:resync-derived`). Repeat
   it after each curriculum release.

A public REA with no state shows «Público sin publicar». It is expected: curators regularise them from the
queue.

## 9. Import, lot by lot

A global administrator does it from Omeka, without a console (ADR-0054). Omeka must be able to start background jobs,
and the server must reach the servers of the files.

1. OER Manager › Importar lote: upload `lote.json`, choose the curator who proposes the resources, write the allowed
   servers and simulate. No resource is created; the lot and its result stay in the Omeka job.
2. Read the result, and import from that same page. It can run again: what is already imported is skipped. To stop
   it, use the page of the Omeka job.
3. When the import ends, read «Qué revisar» in its result. A resource whose file could not be fetched is created
   without it, and importing again skips that resource. Delete it, correct the cause (the file, the allowed servers
   or the size limit) and start from a new simulation.
4. Check a sample in the queue before the next lot. Everything arrives private and in «Propuesto».

With a console, the same: `omeka-s-cli oer:import-lot lote.json --site <REA site> --as <curator's e-mail>
--allow-host <hosts> --dry-run`, read `resultado.dry-run.json`, and then without `--dry-run`.

Rollback: the REA of a lot share an item set; delete them from there after looking at them.

## 10. Public site

In AdvancedSearch of the REA site: the «Materia» facet uses `lrmi:educationalAlignment`; add «Recurso educativo
abierto» on `schema:additionalType`. No REA carries that seal without author, rights holder and an open licence.

Check **without a session**: a published REA shows neither who catalogued it, nor its history, nor the
accessibility warning; a REA in the queue is not found.

## 11. Acceptance

With real users, never as a global administrator:

- [ ] A proposer adds a REA with a PDF in the wizard, accepts the declaration and proposes it.
- [ ] The proposer cannot change it while it is proposed, and can withdraw it.
- [ ] A curator rejects it with a reason; the proposer reads the reason, corrects it and proposes it again.
- [ ] A curator re-catalogues it, undoes it from «Historial», and does it again.
- [ ] «Proponer con IA» ends and reports the PDF as read.
- [ ] A curator records an accessibility warning; the proposer sees it in «Mis recursos educativos».
- [ ] A curator publishes it, and it is seen without a session. «Despublicar» hides it.
- [ ] The statistics page opens in an acceptable time (about 6 900 queries at 3 000 REA: slow if the database is
      remote).
- [ ] Omeka's log has no OERManager errors.

## Going back completely

Deactivating OERManager hides its screens **and stops its protections**: the state, the notes and the
visibility of a REA can then be edited in Omeka's native form. It also leaves the team with a role that Omeka no
longer knows: give them back their previous role first (step 6). Uninstalling does that by itself. To return to the
earlier state of the data, restore the backup of step 0.

## Waiting for

| Input | From | Step |
| --- | --- | --- |
| Copy of the mediateca, for the rehearsal | owner | all |
| Image or server with glibc and `zip` | owner | 1 |
| Published release of EducationalCurriculum | owner | 2 |
| Resource types, reasons, axes with definitions and subjects | content team | 4 |
| REA site, and the template's required fields | owner, content team | 5 |
| Final text of the responsible declaration | content team, legal services | 7 |
