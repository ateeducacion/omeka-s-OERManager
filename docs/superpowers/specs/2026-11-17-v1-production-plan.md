# OERManager 1.0: production plan

Agreed with the owner on 2026-11-17 (TASK-066 session). Decisions in
[ADR-0023](../../decisions/0023-profiles-workflow-shared-mediateca.md). The module has never had
a release (`config/module.ini` version `0.0.0`).

## Goal

A first production version of OERManager in the shared mediateca of the Consejería, where the ATE
team curates about 3 000 imported REA, private until curated, and then adds REA one by one.
Interface and workflow come first; tuning the AI's internals waits until after 1.0.

## Milestones

| Milestone | Tasks | Done when |
| --- | --- | --- |
| **0. Owner decisions** | ADR-0023 review; PEND-012 (required fields of the REA template); TASK-039 (reasons to reject and to discard); source, format and a sample of about 20 records of the initial import; AI budget | every input of the table below is in |
| **1. Security and base workflow** | TASK-069 (curriculum and axes in the «Currículo» site, EducationalCurriculum change); TASK-067 (REA roles, ACL, uninstall, new states, out-of-flow detection absorbing TASK-038, «Mis propuestas», queue counter); TASK-039; TASK-074 (private audit annotations) | a `rea_curador` and a `rea_proponente` who are not administrators work the whole flow in the container |
| **2. Panel and queue** | TASK-035 (the panel stops reading through `/api`: today a private REA cannot be re-catalogued, and the whole initial import is private); TASK-070 (curation queue); TASK-065 (usability pass after curators try the queue) | curators confirm and publish imported REA from the queue |
| **3. Volume** | TASK-068 (a) (AI baseline on `cur:`); TASK-011 (batch AI proposal); TASK-052 (statistics at 3 000 REA in 86 000 items, isolation on) | the batch proposal runs on a load with a known accuracy and the pages hold at production scale |
| **4. Production** | TASK-071 (deployment runbook, rehearsed on a copy); TASK-072 (initial import, rehearsed on the copy); container image with glibc and `zip` (TASK-024 (b), TASK-031 (a)); TASK-030 (acceptance with real users of each role); TASK-073 (release 1.0) | the rehearsal on the copy passes TASK-030 and 1.0 is published |

TASK-047 closes whenever the owner reviews it; it does not block the plan.

**Critical path:** owner decisions → TASK-069 and TASK-067 → TASK-035 → TASK-070 → TASK-011 →
TASK-072 rehearsal → TASK-030 → TASK-073. TASK-052 and TASK-071 run in parallel from milestone 1.

**After 1.0:** TASK-068 (b) (model comparison), TASK-058, TASK-016, TASK-053 to TASK-055, the
statistics panels TASK-048, TASK-050 and TASK-051 (TASK-049 is blocked by data), TASK-028 (5c),
e-mail notifications, batch publication, an ACL that limits a curator to REA items.

## What the owner provides, and when

| Input | Unblocks | When |
| --- | --- | --- |
| Review of ADR-0023 | TASK-067 | now |
| PEND-012 and the reason lists | milestone 1 | during milestone 1 |
| A copy of the production mediateca | TASK-071, TASK-072, TASK-030 | before milestone 4 |
| A sample of the initial import | TASK-072 | before milestone 4 |
| The new container image | TASK-030 | before milestone 4 |
| AI budget (about $0.8 for the baseline, about $16 for 3 000 proposals at $0.0052 each, TASK-062) | TASK-068 (a), TASK-011 | milestone 3 |
| Curators who try the queue | TASK-065 | milestone 2 |

## Main risks

1. Batch AI on 3 000 REA without a valid baseline on `cur:`: TASK-068 (a) goes first.
2. No copy of production: deployment and import would be untested. It is an owner input.
3. Isolation: every check by a non-administrator depends on TASK-069; Jobs read without isolation,
   accepted in ADR-0023.
4. Performance with 86 000 items and isolation joins: TASK-052.
5. Checks run as `global_admin` hide ACL and isolation: TASK-067 and TASK-030 use real users with
   REA roles.

## Addendum 1 (2026-11-26): TASK-077 joins milestone 2

The owner added **TASK-077**, a guided screen to add a REA from «Mis propuestas», for proposers and
curators, driven by the configured REA template and centred on the curricular anchoring. It belongs to
milestone 2 (panel and queue): the single additions of ADR-0023 §3 start there. It depends on TASK-069
(isolated users must reach the curriculum) and on PEND-012 (the template's required fields). Its exit
check: a `rea_proponente` who is not an administrator adds and proposes a REA through it in the container.

## Addendum 2 (2026-12-04): the channel launch meeting (TASK-081 to TASK-089)

The channel launch meeting of 2026-11-30 ([note](2026-11-30-channel-launch-meeting-requests.md))
turned the REA site into the channel of all the Consejería's educational resources, open or not, and
opened TASK-081 to TASK-089. The rule for placing them: a task enters 1.0 when it changes what is
published, imported or accepted, because the import of about 3 000 REA (TASK-072) and the acceptance
with real users (TASK-030) must run on the final rules and labels.

| Milestone | Joins | Why there |
| --- | --- | --- |
| **0. Owner decisions** | Q1 to Q4 ([open questions](../../open-questions.md)); the ADR that revises ADR-0016 on the publish gate (TASK-084); the addendum to ADR-0025 that removes the wizard's link (TASK-081) | every new task starts with that gate |
| **1. Security and base workflow** | TASK-083 (technical rejection reasons), TASK-084 (publish gate), TASK-085 (licences that only allow publication, REA seal), TASK-088 (responsible declaration, after TASK-074) | they change who may publish what, before the queue receives the import |
| **2. Panel and queue** | TASK-081 (files only), TASK-082 (resource type from the extension), TASK-089 (labels) | the wizard and the visible names that TASK-030 accepts |
| **3. Volume** | TASK-086 (axes redefined; absorbs TASK-058) | before the AI baseline of the axes (TASK-068 (a)) and the batch proposal on the import (TASK-011), so 3 000 REA do not get the old axes |

**After 1.0:** TASK-087 (subject grouping). Where the grouping lives is decided outside this module
first, and Q1 may make it unnecessary. TASK-058 leaves the after-1.0 list: TASK-086 absorbs it.

**Not module work** (owner rulings of 2026-12-04): anchoring to key competences is dropped, and which
anchoring elements the public view shows is the theme's; the template's required fields are set when the
content team finalises the REA template, and TASK-071 applies it.

**New inputs** (content team, through the owner):

| Input | Unblocks | When |
| --- | --- | --- |
| Simplified resource-type vocabulary | TASK-082 | milestone 2 |
| List of technical rejection reasons | TASK-083 | milestone 1 |
| Axes vocabulary with a definition per term | TASK-086 | before milestone 3 |
| Text of the responsible declaration | TASK-088 | milestone 1 |
| The final REA template | TASK-071, TASK-084 | before milestone 4 |

**Critical path, revised:** owner decisions (now with Q1 to Q4 and the content team's inputs) →
TASK-069, TASK-083 to TASK-085 → TASK-086 → TASK-011 on the import → TASK-072 rehearsal → TASK-030 →
TASK-073. **New risk:** the content team's inputs are now on the critical path; the axes vocabulary is
the latest one needed (milestone 3) and the most work to produce.

**Update (2026-12-05):** Q1 to Q4 are answered by [ADR-0027](../../decisions/0027-channel-launch-rulings.md). The owner
decisions left in milestone 0 are the ADR on the publish gate (TASK-084) and the authorship and licensor study
that TASK-085 needs. TASK-089 is unblocked; TASK-087 stays after 1.0, now as theme display only.

**Update (2026-12-07):** both owner decisions of milestone 0 are taken: the authorship and licensor study
became ADR-0027 addendum 1 (TASK-085 done), and the publish gate is
[ADR-0028](../../decisions/0028-publish-gate-technical-validation.md) (TASK-084 done).

**Update (2026-12-18):** the owner closed TASK-065. Its work was delivered (PR #89) and TASK-090 later redesigned the drawer. The curators' trial of the queue, which closed milestone 2 through TASK-065, now runs inside TASK-030 with real users of each role; «Curators who try the queue» is needed by then.

**Update (2026-12-18), TASK-072:** the import source is Recursos Digitales (4 245 entries, 1 805 candidates), migrated lot by lot under `memoria-rea-ate` T-607. The module imports the `lote.json` of each lot through its own workflow (owner decision). No lot is loaded before TASK-086, so the critical path becomes TASK-086 → pilot lot (Patrimonio de Canarias) on the TASK-071 copy → TASK-011 on the imported lots → TASK-030 → TASK-073.

**Update (2026-12-18), import process:** local tests to refine the migration → a partial test migration on the PRE server → the final migration in production, lot by lot as lots are decided, into the resources channel site still to be defined.
