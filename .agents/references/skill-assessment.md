# Skill selection

Reviewed on 2026-09-12. The community `omeka-s` skill in
[szweibel/claude-skills](https://github.com/szweibel/claude-skills/tree/main/omeka-s)
was not installed: it assumes named Docker containers, recommends direct edits to compiled CSS
in one workflow, and includes broad SQL updates to resource visibility and site membership.
Those are unsuitable defaults for this repository. No official Omeka-maintained Agent Skills
collection was identified in this review. Use the [Omeka S developer documentation](https://omeka.org/s/docs/developer/)
and the supported core version for API contracts; local skills describe this project's behavior.

`github-actions-hardening` was installed with `gh skills` from `github/awesome-copilot`.
It applies to the existing CI and the new skill updater. Keep the upstream copy unchanged;
the repository's version-tag policy overrides its SHA-pinning recommendation.
License: `../licenses/github-awesome-copilot-MIT.txt`.

The guidance separates always-needed repository constraints from task-triggered procedures,
following [OpenAI's skills and prompts guidance](https://developers.openai.com/blog/rethinking-skills-and-prompts-for-gpt-6-astra),
[Anthropic's prompting guidance](https://platform.claude.com/docs/en/build-with-claude/prompt-engineering/prompting-claude-opus-5),
[context engineering](https://www.anthropic.com/engineering/effective-context-engineering-for-ai-agents),
and [Agent Skills](https://www.anthropic.com/engineering/equipping-agents-for-the-real-world-with-agent-skills).

## Omeka S community skills (v0.2.1)

Reviewed on 2026-12-10. Nine skills from
[omeka-s-contrib/omeka-s-skills](https://github.com/omeka-s-contrib/omeka-s-skills) (tag
`v0.2.1`, MIT) were installed with
`gh skills install omeka-s-contrib/omeka-s-skills <skill>@v0.2.1 --dir .agents/skills`; they keep
GitHub provenance for the weekly updater and each keeps its upstream `LICENSE.txt`.

Selected: `omeka-s-module-development` (module lifecycle, services, controllers, listeners and
column types), `omeka-s-testing` (PHPUnit under `test/`, the `node --test` JS suite, CI),
`omeka-s-mutation-testing` (whether the PHP and JS tests catch real faults; no engine is installed
yet), `omeka-s-security` (curation writes, RDF values, ACL, integrity/sealing and file parsing),
`omeka-s-linked-data` (lrmi:LearningResource, vocabularies, resource templates and RDF curation),
`omeka-s-blueprints` (`blueprint.json`), `omeka-s-playground` (PR preview), `omeka-s-docker`
(compose stack) and `omeka-s-router` (orientation).

Not installed: `omeka-s-theme-development`, `omeka-s-rest-api`, `omeka-s-cli` and
`omeka-s-cli-extension`.

Project rules take precedence; the module targets Omeka S `^4.0.0` and PHP `>=8.2` (ADR-0030).

## Local `verify` skill

Written on 2026-12-25 for this repository; the updater skips it. It orders what already exists (the `make`
gates, the harnesses of `test/container/` and the skills above) into one review with a report, and adds a
disposable Omeka S, the role and action matrix over HTTP, and a browser check. It is not `verify`, the fourth
deployment script of TASK-071, which checks a server and lives in `tools/deploy/`.
