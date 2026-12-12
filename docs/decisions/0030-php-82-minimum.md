# ADR-0030: The module's minimum PHP version is 8.2

## Estado

**Aceptado (2026-12-11)**, by the owner, answering issue #121. It revises PEND-002 and NFR-007, which set
PHP 8.4 as the floor on 2026-06-12.

## Contexto

PEND-002 set `php >= 8.4` because 8.4 was the runtime of the development container. NFR-007 noted it as
«uso interno; revisar si se publica al ecosistema». The usual ATE deployments run PHP 8.3, and the other
Omeka S modules are aligning on PHP 8.2 as the minimum (issue #121).

The 8.4 floor had no technical basis:
- The code uses no feature newer than 8.2. A search found no property hooks, asymmetric visibility,
  `array_find`/`array_any`/`array_all`, `mb_trim`, `Dom\HTMLDocument`, `new X()->` chaining, typed class
  constants, `#[\Override]`, `json_validate` or `str_increment`.
- The strictest dependency in `composer.lock` is PHPUnit 11, which requires `>=8.2`.
- The full suite passes on `php:8.2-cli` (8.2.36) and `php:8.3-cli` (8.3.37) with the CI's extensions:
  1344 tests, 5612 assertions, the same as on 8.4.

## Alternativas consideradas

- **PHP 8.2.** Chosen: it matches the other Omeka S modules.
- **PHP 8.3.** PHP 8.2 leaves security support on 2026-12-31; 8.3 would be the lowest supported version.
  Not chosen, for alignment with the other modules. A deployment's PHP version is the deployment's choice.
- **Keep PHP 8.4.** Excludes the usual 8.3 deployments for no technical reason.

## Decisión

1. `composer.json` declares `php >= 8.2`.
2. CI runs the unit suite on PHP 8.2 in a separate `php_minimum` job. Lint, coverage and the JS tests stay on
   PHP 8.4 in `lint_and_test`.
3. Module code must not use syntax or functions newer than PHP 8.2. The host's newer PHP is for tooling only.

## Consecuencias

- The module installs on PHP 8.2, 8.3 and 8.4 deployments.
- The `php_minimum` job catches newer syntax that the host's PHP would accept.
- Raising the floor again needs a new ADR, for example when PHP 8.2 support ends in the other modules.

## Fuentes

- Issue #121; PEND-002 and NFR-007 in [requirements](../requirements.md).
- The verification of 2026-12-11 recorded in the context above.

---

*Append-only record: ADRs are not deleted or rewritten. To change a decision, create a new ADR and mark this
one «Reemplazado por ADR-NNNN».*
