---
name: verify
description: "Verify the OERManager module broadly, from security to functionality, with emphasis on architecture and code quality: runs the host gates, reviews the code, and exercises the module in a disposable Omeka S (roles, REST writes, workflow, browser). Use when asked to verify, audit or review the whole module, before a release, or to check a change end to end. Not for the deployment check of a server (tools/deploy, TASK-071), nor for fixing what it finds."
---

# Verify OERManager

Produces a report of verified findings. It changes no code: fix only when asked, afterwards, on a branch.

**Scope.** «Verify the module» means every phase. For a change (`git diff main...`), run phases 1 and 4 whole
and limit phases 2 and 3 to the files touched and what calls them. State the scope and the commit in the report.

**Three rules**

1. **Evidence or it is not a finding.** A finding names `file:line` and what was run or read to prove it. What was
   only suspected goes apart, as suspected.
2. **PASS, FAIL and SKIP are three results.** What could not run (no Docker, no pcov, no curriculum) is SKIP with
   its reason, never a pass. Say what remains unverified because of it.
3. **Never a live catalogue.** Only the disposable instance below. An existing Omeka, `make up` included, may
   hold the owner's work: do not write to it, and do not run `make clean`.

## Phase 1. Host gates

```sh
composer install
.agents/skills/verify/scripts/host-gates.sh
```

Lint, PHPUnit (with the 90 % coverage threshold if pcov is loaded), JS tests, `composer validate`/`audit`,
platform requirements, translations, `actionlint`, and the release ZIP built and checked in a temporary copy.
A failure is a finding: read its log before going on. The host's PHP is not the minimum: syntax or functions
later than PHP 8.2 (ADR-0030) are only caught by the `php_minimum` job of CI, so check its last run too.

## Phase 2. Architecture and code quality

Follow [references/architecture-and-quality.md](references/architecture-and-quality.md): the project's own
constraints first (they are checkable), then design, then the quality of the tests.

## Phase 3. Security

Follow [references/security.md](references/security.md): from each entry point to what it writes. It lists this
module's controls and where each one is tested. The general checklist is in the `omeka-s-security` skill, and
workflows are covered by `github-actions-hardening`.

## Phase 4. Functionality on a real Omeka S

```sh
S=.agents/skills/verify/scripts/disposable-omeka.sh
$S up                    # Omeka S + MariaDB, this checkout mounted read only
$S probe                 # every action x every role x GET and POST without a token
$S check rea-seal-check  # any harness of test/container, by name
node .agents/skills/verify/scripts/browser-smoke.cjs   # pages, panel, screenshots
$S down                  # always, also after a failure
```

Read [references/container.md](references/container.md) before judging a harness that fails: some need IsolatedSites,
CustomVocab or the curriculum, which a clean instance does not have. Look at the screenshots. For a change, also
drive the changed flow by hand as the role that uses it: a passing suite does not show that the feature works.

## Phase 5. Report

Before writing, try to refute each finding: is the guard elsewhere, does an ADR accept it, does it reproduce? Check
`docs/decisions/`, `docs/open-questions.md` and `docs/backlog.md`: a known and accepted limit is not a new finding.

1. **Verdict**, in one line: ready, ready with reservations, or not ready; and the commit.
2. **Coverage**: one row per phase with PASS, FAIL or SKIP, the real figures, and what was left out.
3. **Findings**, worst first. Each one: severity, `file:line`, what happens and to whom, evidence, smallest fix.
   - **Critical**: a role without permission writes or reads data, data are lost, or a secret leaks.
   - **High**: a main flow breaks, or a project constraint is violated.
   - **Medium**: a wrong result in a real but limited case, or debt that will cause errors.
   - **Low**: clarity, duplication, an untested minor branch.
4. **Suspected**, with what would confirm each one.
5. **Tests that no longer hold**: harnesses that fail because they are out of date, apart from the module's faults.

Write it in the language of the person who asked. Show a vulnerability only to them: never in a public issue or PR.
