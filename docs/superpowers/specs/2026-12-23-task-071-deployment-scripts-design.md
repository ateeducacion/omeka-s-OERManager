# TASK-071: deployment scripts for pre-production and production

**Status:** approved by the owner on 2026-12-23. Script 1 is specified in full; scripts 2 to 4 only in
outline, because their design depends on what script 1 reports. The steps themselves, their reasons and their
rollback stay in the runbook, [deployment.md](../../deployment.md): the scripts execute it and do not replace it.

## 1. Goal and constraints

Deploy OERManager 1.0 with the same scripts in pre-production and then in production, so that the rehearsal
proves something about production.

Said by the owner (2026-12-23):

- A pre-production mediateca exists.
- The owner has an administrator account but no access to the server. The systems team runs anything on it.
- The mediateca has more than 700 sites and gigabytes of items. The exact sizes are unknown.
- Several scripts are preferred to one if that is safer.

Assumed, to be confirmed by script 1:

- Pre-production resembles production in versions, modules and data. If it does not, passing there proves less,
  and the differences are listed before going on.
- PHP CLI on the server can read Omeka's `config/database.ini` and reach its database.

Success: the systems team deploys in production by running, in order, what already ran without changes in
pre-production; the owner checks the result from the admin; the other sites notice nothing.

## 2. The four scripts

| # | Script | Writes | Runs |
| --- | --- | --- | --- |
| 1 | `check`: is this server ready, and what is on it | nothing | pre-production and production, now |
| 2 | `install`: the modules, from pinned ZIPs | `modules/`, module tables | maintenance window |
| 3 | `configure`: vocabularies, lists, sites, template, permissions, settings | the database, through Omeka | after 2; simulates by default |
| 4 | `verify`: is the result what the runbook asks for | nothing | after 3, and whenever there is doubt |

They live in `tools/deploy/`, which the release package leaves out (`tools/check-package.sh` checks it). The
systems team receives a separate bundle: the scripts, the module ZIPs, the `omeka-s-cli` PHAR and a `SHA256SUMS`.

Rules for all of them:

1. **Same files in both environments.** Only one configuration file per environment changes. It holds no secret.
2. **No id is copied between environments.** Each thing is found by a stable name (site slug, vocabulary
   namespace, template label, `dcterms:identifier`). No match or more than one stops the script.
3. **They can run again.** They create what is missing and leave alone what is already right.
4. **They stop at the first error** and say which step failed and which steps were done.
5. **Backup and restore belong to the systems team.** Script 2 does not start without an explicit statement that a
   backup of the database and `files/` exists and that its restore was tested. No script ever calls `db:import`,
   `db:clear` or a `delete` command.
6. **No personal data and no secret in any output.** The AI key is typed in the admin.

The REA import is not part of this: `oer:import-lot` already does it, lot by lot (runbook, step 9).

## 3. Script 1: `check.php`

### 3.1 Form

One PHP file with no dependencies, run with the PHP that Omeka uses for its jobs, as the web server's user:

```sh
php check.php /path/to/omeka-s                    # report on the screen
php check.php /path/to/omeka-s --json report.json # the same, also as JSON
```

- **It does not start Omeka or load any module.** It reads `config/database.ini` for the connection and runs a
  fixed list of `SELECT` queries inside a read-only transaction. This way it works even if a module is broken, and
  triggers no module code.
- **It needs nothing installed**, `omeka-s-cli` included; it only reports whether that is present.
- **Its syntax is PHP 7.4**, so that an old PHP gets a clear «PHP 8.2 needed» and not a parse error.
- Messages are in Spanish, for the systems team. The only file it writes is the one given to `--json`, and it
  refuses to overwrite one.
- It makes no network request. Whether the server reaches the AI provider is a line in the manual list (§3.4).

### 3.2 What it checks

Each line has a level: **BLOQUEA** (1.0 cannot be installed), **AVISO** (it works worse, or someone must decide),
**OK** or **DATO** (information only).

| Area | Check | If it fails |
| --- | --- | --- |
| PHP | version 8.2 or later | BLOQUEA |
| PHP | `zip`, `mbstring`, `openssl`, `zlib`, `pdo_mysql` | BLOQUEA |
| PHP | `iconv` with `//TRANSLIT` (the probe of `requisitos-servidor.md` §5) | AVISO: PDF text is lost |
| PHP | CLI `memory_limit` of 512M or more, or unlimited | AVISO: the curriculum load can fail |
| PHP | `proc_open` or `exec` available (`disable_functions`) | AVISO: jobs may not start |
| Omeka | version in `application/Module.php`, 4.1 or later | BLOQUEA |
| Omeka | the file store is the local one and `files/` exists | AVISO: the module needs local paths |
| Modules | IsolatedSites and CustomVocab active, and loaded by Omeka: folder and `module.ini` present, no upgrade pending | BLOQUEA |
| Modules | AdvancedSearch active; Access active | AVISO: public facets; `curation` must be imported by hand |
| Modules | every module: name, state, version in the database and on disk | DATO; AVISO if the two versions differ |
| Modules | OERManager or EducationalCurriculum already there | AVISO |
| Vocabularies | `lrmi`, `schema`, `skos`, `curation`, `cur`: absent, or present with the expected namespace | DATO; BLOQUEA if a prefix has another namespace |
| Vocabularies | the expected namespace under another prefix | BLOQUEA: the module uses the prefixes |
| Jobs | latest job completed, and counts by state in the last 30 days | AVISO if none completed, ever or among those of the last 30 days |
| Settings | `elpx` among the allowed extensions | AVISO |
| Permissions | the user who runs it is not root and owns `files/` | AVISO: the permission lines below would say nothing |
| Permissions | the current user can write in `modules/` and `files/` | AVISO, naming the user |
| Tools | `omeka-s-cli` in the `PATH`, and its version (1.0.1 or later) | DATO |
| Size | database (data and indexes); originals, as the sum of `media.size`; free disk space | DATO |
| Size | items, media, sites, users by role (counts only) | DATO |
| Database | server version; whether it is on another machine (yes or no, never the address) | DATO; AVISO if remote: the statistics page makes about 6 900 queries |

`files/` is not walked: with gigabytes of media that would load the disk. The sum of `media.size` leaves out
thumbnails and says so.

The expected namespaces are those of the runbook, step 3. For `skos` and `cur` they are taken from what
EducationalCurriculum installs.

### 3.3 Output

- A report grouped by area, ending with the count of BLOQUEA and AVISO and what to do about each.
- Exit code **0** without blockers, **1** with at least one, **2** if the check could not finish (wrong path, no
  connection). A query that fails is reported as «no comprobado», never as OK, and the result is 2.
- The JSON has stable, sorted keys and a `format` version, so the reports of pre-production and production are
  compared with `diff`.

**Never printed, in either output:** the database address, name, user or password; e-mails or names of users; the
value of any setting other than the list of allowed extensions; the content of `local.config.php`. A connection
error is shown as its code, because the message of the driver can hold the user and the address.

### 3.4 What it cannot see

PHP CLI and web PHP can have different versions and limits. The report ends with a short list to look at by hand:

- Admin › System information, which any administrator allowed to see it can send: web PHP version, `memory_limit`,
  `upload_max_filesize`, `post_max_size` and extensions.
- For the systems team: the body limit and the timeouts of the web server or proxy, HTTPS out to the AI provider,
  and how and when backups are made.

### 3.5 Tests

- PHPUnit on the decisions, which are pure functions separate from the reading: versions, sizes such as `512M` and
  `-1`, vocabulary conflicts, levels and exit code.
- A test that a report built from data holding a known password, address and e-mail contains none of them.
- A test that every query in the list is a `SELECT`.
- `php -l` with PHP 7.4, if an image is at hand; otherwise it is reported as not checked.
- One run against the development container, comparing the counts with the admin. It only reads.

## 4. Scripts 2 to 4, in outline

Their design closes with the reports of script 1. What is known today:

**2, `install`.** `omeka-s-cli module:download` accepts a ZIP file and `module:install` installs it. Order:
IsolatedSites and CustomVocab already active, then EducationalCurriculum, then OERManager. The script checks each
ZIP against `SHA256SUMS` first and works without downloading anything.

**3, `configure`.** The core steps have a command (`vocabulary:import`, `custom-vocabulary:import`,
`resource-template:import`, `site:add`, `site:set-permission`, `user:update --role`, `config:set`), and the module
adds `oer:link-axes`, `oer:config-import` and `oer:resync-derived`. Four points found while writing this:

- **It has two halves.** The configuration needs ids that exist only after the curriculum is loaded, and
  EducationalCurriculum loads it from its admin page, with a review in the middle. It has no command. Either the
  owner does that step in the admin between the two halves, or that module gets a command. To decide.
- **`site:add` needs `--private --no-assign-new-items`.** Without the second, the new site can receive every item
  that the school users create from then on.
- **`item:import` falls back to the default site when it does not find the one asked for.** For the axes, the
  script must check the site before and after.
- **Most of these commands have no simulation of their own.** The script has to compare the current state with the
  wanted one and print the difference; it writes only with `--write`.

**4, `verify`.** Reuses the checks of script 1 and adds those of the runbook, steps 2 to 8. The acceptance with
real people (step 11, TASK-030) is not automated.

## 5. Risks

| Risk | Answer |
| --- | --- |
| The systems team does not allow `omeka-s-cli` | Ask when sending script 1. Without it, scripts 2 and 3 are redesigned |
| Pre-production differs from production | Compare the two JSON reports before designing further |
| Neither OERManager nor EducationalCurriculum has a published release (checked 2026-12-23) | Rehearse with release candidates; publish both before production, and repeat script 2 in pre-production with the final ZIPs |
| A failure half way through script 3 | It can run again; if the data is wrong, the systems team restores the backup |
| Queries on a large database | They are counts and sums over single tables; run script 1 outside peak hours in production |

## 6. Order of work

1. The owner approves this spec; script 1 is planned and written.
2. The owner sends it to the systems team with a covering message; they run it in both environments.
3. The runbook is corrected with the results, and the detail of scripts 2 to 4 is added to this spec for review.
4. Scripts 2 to 4 are written, tried in the development container and rehearsed in pre-production.
5. Production, with the final lists, after TASK-030.
