# ADR-0053: The Composer package is named like the other modules of the organization

## Estado

**Aceptado (2026-12-29)**, by the owner, who asked for it that day after a review of the organization's repositories.
TASK-117. It replaces the package name of ADR-0003; the licence decided there stays.

## Contexto

ADR-0003 confirmed the provisional name `ate/oer-manager`, as the one consistent with the organization. The other
Omeka S modules of the organization are named `ateeducacion/omeka-s-<module>` (`ateeducacion/omeka-s-diskquota`,
`ateeducacion/omeka-s-isolatedsites`, `ateeducacion/omeka-s-helpassistant`) and have the type `omeka-s-module`.
This one was the only one with another vendor, and its type was `library`, so Composer would not install it under
`modules/` if a site required it.

The package is not on Packagist, so nothing requires it by the old name.

## Alternativas consideradas

- **Keep `ate/oer-manager` and `library`.** Nothing to do, and the module stays the exception.
- **`ateeducacion/omeka-s-oermanager` and `omeka-s-module` (chosen).** The vendor is the GitHub organization, and
  the type is the one Omeka's installer knows.

## Decisión

The package is `ateeducacion/omeka-s-oermanager`, of type `omeka-s-module`. The namespace, the directory and the
module id stay `OERManager`.

## Consecuencias

- `composer.lock` changes only its content hash.
- Whoever had written the old name in a `composer.json` of their own must change it. None is known.

## Fuentes

- ADR-0003.
- The `composer.json` of DiskQuota, IsolatedSites and HelpAssistant.
- Request of the owner (2026-12-29).
