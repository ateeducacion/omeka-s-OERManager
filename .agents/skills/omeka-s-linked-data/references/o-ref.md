# o-ref notes

Source: `omeka-s-contrib/omeka-s-ref` (`ns.ttl`, `README.md`), `owl:versionInfo 0.1.0`, and Omeka-S-Cli v0.22.0 `docs/commands/items.md`, Blueprints `docs/reference.md`.

- Namespace URI never changes; terms are only added, never removed or redefined.
- Machine-readable forms: `ns.ttl`, `ns.jsonld`, `ns.rdf` under <https://omeka-s-contrib.github.io/omeka-s-ref/>.
- Blueprint integration: classes are named `{"o:term": "dctype:StillImage"}`, resource templates `{"o:label": ...}`, sites `{"o:slug": ...}`; properties are matched by namespace URI, so the file's prefixes need not match the installation's. Item sets are created before items; a reference should point to a record declared earlier or already present.
- Export example (Omeka-S-Cli): `@context` with `dcterms`, `o`, `o-ref`; `@type: o:Item`; `o-ref:id`; values with `type`, `is_public`, `@value`; resource links as `{"type": "resource:item", "o-ref:ref": {...}}`.
