---
description: Work with Omeka S metadata as linked data, including RDF vocabularies (Dublin Core, schema.org, SKOS, custom vocabularies), importing vocabularies, resource templates, data types, JSON-LD output and @context, and portable references between installations with the community o-ref:id and o-ref:ref terms. Use when modelling or exchanging Omeka S metadata. Not for generic RDF, SPARQL or triple-store work outside Omeka S, or for writing REST API clients.
license: MIT (complete terms in LICENSE.txt)
metadata:
    author: omeka-s-contrib
    github-path: skills/omeka-s-linked-data
    github-ref: refs/tags/v1.0.2
    github-repo: https://github.com/omeka-s-contrib/omeka-s-skills
    github-repo-id: "1491147774"
    github-tree-sha: 5c6ea9f1755d998994b3c49de87eee51296d7880
    version: 1.0.2
name: omeka-s-linked-data
---
# Omeka S linked data

How Omeka S models descriptive metadata, and how to move records between installations without relying on internal ids.

**Authority.** Vocabularies, resource templates, data types and the JSON-LD API output are official Omeka S behaviour. The `o-ref:id` / `o-ref:ref` terms (<https://github.com/omeka-s-contrib/omeka-s-ref>) are a community convention, not part of Omeka S core; the portable JSON-LD import/export commands belong to the third-party Omeka-S-Cli.

## When to use

Choosing or importing vocabularies, designing resource templates, interpreting or producing JSON-LD, mapping external data into Omeka S, exporting/importing portable content, citing stable identifiers.

## 1. Model in brief (official Omeka S behaviour)

- Resources (items, item sets, media) carry **values** keyed by a vocabulary **property** (`dcterms:title`). A resource may have a **resource class** (`dctype:StillImage`) and a **resource template** (a form-and-validation profile, not an RDF concept).
- Each value has a **data type**: `literal`, `uri`, `resource` (any resource), `resource:item`, `resource:itemset`, `resource:media`, plus custom vocabulary and module-provided types. Check which data types the installation offers before generating data.
- Vocabularies are identified by a namespace URI and a prefix (`dcterms` = `http://purl.org/dc/terms/`). Property and class **ids are installation-specific**; terms are portable.
- The API emits JSON-LD (`@context`, `o:` terms for Omeka's own vocabulary at `http://omeka.org/s/vocabs/o#`). See `omeka-s-rest-api`.

## 2. Vocabularies (Omeka-S-Cli)

```bash
omeka-s-cli vocabulary:list --json | jq -r '.[] | "\(.prefix)\t\(.namespaceUri)"'
omeka-s-cli vocabulary:import --source vocab.ttl --namespace-uri "https://example.org/archive#" \
  --prefix arch --label "Archive" --format turtle
omeka-s-cli vocabulary:create-import-config --source vocab.ttl --namespace-uri ... --prefix arch --label ... --output vocab.json
omeka-s-cli vocabulary:import --config vocab.json
```

Re-importing an existing namespace is a no-op with a notice; pass `--update` to apply changes. Prefer importing a vocabulary over mapping properties onto the wrong existing term. Blueprints do the same declaratively (`vocabularies` key, identity = `namespaceUri`).

## 3. Resource templates

```bash
omeka-s-cli resource-template:list --json
omeka-s-cli resource-template:import letter.json [--label "Letter (incoming)"] [--update]
omeka-s-cli resource-template:export "Letter" letter.json
```

Resource-template import in Omeka-S-Cli requires the Common module and the vocabularies the template uses. Import vocabularies first; keep templates in version control.

## 4. Portable references (`o-ref`, community specification)

Internal ids (`o:id`) break when content moves. The `o-ref` namespace (`https://omeka-s-contrib.github.io/omeka-s-ref/ns#`, prefix `o-ref`, v0.1.0) adds two terms:

| Term | Where | Meaning |
|---|---|---|
| `o-ref:id` | top level of a record | The record's own identity: `{"<term>": "<value>"}`; used to find an existing copy (duplicate check) |
| `o-ref:ref` | where Omeka writes `{"o:id": …}` (`o:item_set`, a `resource:*` value) | Link to another record by one property value |

```json
"o-ref:id": {"dcterms:identifier": "obj-1"},
"o:item_set": [{"o-ref:ref": {"dcterms:identifier": "set-paintings"}}]
```

Each node has exactly one property and one value. A reference must match exactly one record. This is a community convention used by Omeka-S-Cli (`item:export`, `item:import`) and Blueprints; stock Omeka S does not understand it.

```bash
omeka-s-cli item-set:export <id> --reference-by dcterms:identifier   # item sets first, the same way
omeka-s-cli item:export <id> --reference-by dcterms:identifier       # portable JSON-LD, one resource per file
omeka-s-cli item-set:import set.jsonld
omeka-s-cli item:import item.jsonld --dry-run                        # preview; --json shows status "exists" if already present
```

Rules for a portable corpus: give every record a stable `dcterms:identifier` (or another unique property) and always export with `--reference-by` (the default is `dcterms:title`, and an import without `o-ref:id` falls back to matching by title), import item sets before items, and re-run imports safely (existing records are left as they are). In a Blueprint, reference such files with `{"source": "./content/items/x.jsonld"}`.

## 5. Decision rules

- Choose terms from established vocabularies first (Dublin Core Terms, schema.org, SKOS, FOAF, Bibframe, domain standards); create a custom vocabulary only when none fits and document it.
- Match property **terms**, never ids, in scripts and fixtures.
- Identify records by a unique, persistent identifier property; do not use titles as identity unless duplicates are impossible.
- Keep `@language` tags on literals when the source has them.
- Do not claim stock Omeka S supports a feature that only exists in a module (Custom Vocab, Numeric Data Types, Value Suggest, ...); name the module and check that it is installed.

## 6. Common mistakes

- Copying property ids between instances.
- Importing a resource template before its vocabulary exists.
- Using non-unique identifiers with `o-ref:ref` (zero or multiple matches is an error).
- Mixing `o-ref:id` identifiers with changed values and expecting the existing record to update (existing records are left as they are).
- Treating the JSON-LD `@context` as a full RDF graph: Omeka's JSON-LD is an API serialisation with Omeka-specific structures.

## 7. Verify

```bash
omeka-s-cli vocabulary:list --json | jq 'map(.prefix)'
curl -s "$OMEKA_URL/api/properties?term=dcterms:title" | jq '.[0]["o:id"]'
omeka-s-cli item:import item.jsonld --dry-run --json
```

## References

- [references/o-ref.md](references/o-ref.md); namespace page <https://omeka-s-contrib.github.io/omeka-s-ref/ns>; Omeka S docs on vocabularies and resource templates: <https://omeka.org/s/docs/user-manual/content/>
