# OERManager

[![codecov](https://codecov.io/gh/ateeducacion/omeka-s-OERManager/branch/main/graph/badge.svg)](https://codecov.io/gh/ateeducacion/omeka-s-OERManager)

<a href="https://ateeducacion.github.io/omeka-s-playground/?blueprint=https%3A%2F%2Fraw.githubusercontent.com%2Fateeducacion%2Fomeka-s-OERManager%2Frefs%2Fheads%2Fmain%2Fblueprint.json">
  <img src="https://raw.githubusercontent.com/ateeducacion/omeka-s-OERManager/refs/heads/main/.github/assets/playground-preview-button.svg" alt="Try OERManager in your browser" width="224">
</a><br>
<small><a href="https://ateeducacion.github.io/omeka-s-playground/?blueprint=https%3A%2F%2Fraw.githubusercontent.com%2Fateeducacion%2Fomeka-s-OERManager%2Frefs%2Fheads%2Fmain%2Fblueprint.json">Try in your browser</a></small>

An Omeka S 4.0+ module for curating `lrmi:LearningResource` catalogs, checking
metadata integrity, and reporting catalog statistics. Requires PHP 8.2 or later.

> Omeka S checks `omeka_version_constraint` when it discovers a module, but it does
> not check the module's PHP requirement when installing from a ZIP. Upgrade PHP
> before installing or activating this module.

Project requirements and decisions are maintained in [docs](docs/).
To deploy it, follow the [deployment runbook](docs/deployment.md).

## omeka-s-cli commands

With an [omeka-s-cli](https://github.com/GhentCDH/Omeka-S-Cli) release that supports extension commands
(1.0.1, shipped in the `erseco/alpine-omeka-s` image, does), an active OERManager module adds these commands. The module declares them under `omeka_s_cli` in
`config/module.config.php`; only omeka-s-cli loads them, and it runs them with administrator rights.

| Command | What it does |
|---|---|
| `oer:integrity-check [--item <id>]` | Check the RDF integrity of every REA, or of one item, and list the issues (`--json`, `--csv`); exit 1 when one has errors |
| `oer:resync-derived` | Recompute the derived stage subject and REA seal of every REA in the foreground, as the configuration page's job does (`--json` for the counts) |
| `oer:stats-export` | Export one CSV of the statistics page: `--type completeness\|coverage\|service\|usage` or `--dimension <name>` with an optional `--cross <name>`, `--year`, `--stage`, `--course`, `-o file` |
| `oer:config-export [-o file]` | Export the settings of the configuration page as JSON, without the LLM API key |
| `oer:config-import <file>` | Import settings from such a JSON file, or `-` for standard input; settings left out keep their value, and nothing is saved if one is invalid |
| `oer:import-lot <lote.json> --site <id> --as <email> --allow-host <hosts>` | Import a migration lot (`oermanager-lot/1`) as proposed REA through the module's workflow; `--dry-run` fetches and imports nothing and writes its result to `resultado.dry-run.json`, `--max-mb` caps each medium (default 1024); writes the result next to the lot and exits 1 when a record fails |
| `oer:migrate-axes <mapping.json> --from <id> --to <id> --as <email>` | Move the thematic axes of every REA to another vocabulary; only simulates unless `--write` is given, and `--revert` undoes a run from its report |
| `oer:link-axes <axes.json> [--set <id>]` | Link each thematic axis to the curriculum subjects it groups, so that the wizard can suggest it (ADR-0036); it only adds the missing links, and only simulates unless `--write` is given |

`oer:config-import` validates each value as the configuration page does (its form, then the curriculum
item set and site checks); it does not accept the LLM API key. The settings hold resource ids, so a
file is meant for the same Omeka S, such as a backup before a change. Data goes to standard output and messages
to standard error:

```sh
omeka-s-cli oer:integrity-check --csv > integrity.csv
omeka-s-cli oer:stats-export --dimension etapa --cross licencia --year 2026 -o etapa-licencia.csv
omeka-s-cli oer:config-export > oer-config.json
omeka-s-cli oer:config-import oer-config.json
```

`oer:import-lot` reads the lot format agreed with the migration scripts of `memoria-rea-ate`
([spec](docs/superpowers/specs/2026-12-18-task-072-lote-json-format-design.md)). Each record is created private
in `--site` and in the lot's item set, owned by the `--as` curator, and proposed with a curation event in their
name; values the catalogue cannot resolve are dropped and reported, never invented, and a key already imported is
skipped. Media are fetched only over https from the `--allow-host` hosts (`.domain` allows its subdomains). SCORM
packages are deployed by the `LearningObject` ingester of
[LearningObjectAdapter](https://github.com/ateeducacion/OmekaS-LearningObject), which needs a version later than
1.0.1 (import by URL). Without it, or when it refuses a package, the package is loaded as a downloadable ZIP file
and reported as `scorm_as_zip`, with the cause in `scorm_reason`. Try a lot with `--dry-run` first:

```sh
omeka-s-cli oer:import-lot lote.json --site 7 --as curadora@example.org --allow-host .gobiernodecanarias.org --dry-run
```

Without a console, a global administrator does the same from OER Manager › Importar lote, and gets the integrity
report from OER Manager › Integridad (ADR-0054).

`--skip-extensions` (or `OMEKA_S_CLI_SKIP_EXTENSIONS=1`) makes omeka-s-cli ignore these commands.

## Development and coverage

Install the locked dependencies with `composer install`, then run `make lint`,
`make test`, and `make test-js`.

After `composer install`, `make up` (or `docker compose up`) starts Omeka S on http://localhost:8080
(admin `admin@example.com` / `password`, editor `editor@example.com` / `password`) with this repository mounted as
`modules/OERManager`, on SQLite (a file in the `omekas_data` volume, no database service; SQLite support
is experimental and for development only). `blueprint.json` is the same file as the Omeka S Playground: on the
first start it installs Omeka S from its `install` block (title, locale, timezone, administrator),
and on every start it applies the rest (users, this module, vocabularies, the demo site). To start
again from scratch, run `make clean`.
The blueprint also imports the LRMI and schema.org vocabularies the module reads, in both
environments. It does not create the curricular graph (DefinedTermSets and their terms) or the
`curation` vocabulary of the Access module.

With PCOV installed, generate the complete PHP coverage report and enforce the
same 90% line threshold used by CI:

```sh
rm -f coverage.xml
php -d pcov.directory=. -d pcov.exclude='~/(vendor|test)/~' vendor/bin/phpunit -c test/phpunit.xml --coverage-clover coverage.xml --coverage-text
php test/check-coverage.php coverage.xml 90
```

Coverage includes `Module.php` and every PHP class in `src/`, including untested
files. The host test suite uses isolated Omeka boundary doubles, without a live
catalog or paid AI calls. CI uploads Clover to Codecov using GitHub OIDC and sets
both project and patch coverage targets to 90%.
