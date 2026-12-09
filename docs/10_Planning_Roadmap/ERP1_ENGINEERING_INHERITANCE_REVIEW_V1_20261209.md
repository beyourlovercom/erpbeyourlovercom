# ERP1 Engineering Inheritance Review V1.0 / 技术资产继承与退役复盘

Date: 2026-12-09. Owner authorized the historical-asset review and recording of conclusions only. ERP1 remains the sole active ERP. This document is historical evidence and advisory engineering guidance, not a new development roadmap, production release, runtime change, or replacement for AGENTS.md.

## R1 Historical evidence
- Retirement PRs [#1095](https://github.com/beyourlovercom/erpbeyourlovercom/pull/1095) and [#1096](https://github.com/beyourlovercom/erpbeyourlovercom/pull/1096). Retrieved deletion diff at [a7df62d8](https://github.com/beyourlovercom/erpbeyourlovercom/commit/a7df62d8b441e007eba7a06a4ac210d08ee078bf), and archive cleanup at [39a13329](https://github.com/beyourlovercom/erpbeyourlovercom/commit/39a133297ca407c131485be1e6bc3fb8813c540d). Historical documents and code diffs remain readable without recreating branches or environments.
- Historical UI standards [#883](https://github.com/beyourlovercom/erpbeyourlovercom/pull/883), [#885](https://github.com/beyourlovercom/erpbeyourlovercom/pull/885); logistics candidates [#846](https://github.com/beyourlovercom/erpbeyourlovercom/pull/846), [#848](https://github.com/beyourlovercom/erpbeyourlovercom/pull/848); map [#875](https://github.com/beyourlovercom/erpbeyourlovercom/pull/875); SKU [#887](https://github.com/beyourlovercom/erpbeyourlovercom/pull/887); shared authority [#878](https://github.com/beyourlovercom/erpbeyourlovercom/pull/878). Candidate-only test evidence is not production acceptance.
- Read current main AGENTS.md: manual-first policy, canonical SKU identity, actual payment/shipment facts, scope and release gates prevail over earlier experimental standards.

## R2 Disposition
| Asset | Evidence | Disposition |
|---|---|---|
| Offline warehouse map | #875 -> #891, production receipt #892 | Native ERP1; preserve attribution, no port |
| Unified Grid V2 / native UI | #918 and release #963 | Native foundation; reuse on affected pages, no claim of universal coverage |
| Compact workspace | #707, #712 | Existing ERP1 standard; reuse |
| Global Feedback Island | #105, #879, #910; current operational error policy | Existing foundation; no parallel renderer |
| Tab KeepAlive V2 | #964, release #967 | Existing scoped release; extend only on demonstrated need |
| Workspace Persistence V3 | #969, release #971 | Existing release; preserve scoped account state |
| Module RBAC | #998, release #1000 | Existing release; no legacy identity gateway revival |
| Logistics and SKU candidates | #846, #848, #878, #887, #889 | Historical reference only; current ERP1 business contracts prevail; no wholesale cherry-pick |
| Real isolated data clone | #832, #836; current All-in-One Migration #1087 | Reuse current migration project; real restoration acceptance remains separate |
| Vben UI, dual-site gateway and migration engine | #766, #1095, #1096 | Retired; do not restore |
| Advanced parity checklist | #885 and deleted standard in a7df62d8 | Retain principles only, not dual-site certification or new tools |

## R3 Scope-proportional regression checklist for future ERP1 changes
Use existing ERP1 standards and checks; no new gate hierarchy or blanket re-audit.
1. Function: preserve applicable existing actions and states.
2. Data: use canonical business service/identity; compare same-record facts before/after when appropriate.
3. Permissions: verify applicable allowed/denied roles and account isolation.
4. Interaction: avoid unnecessary steps; respect manual-first and actionable warnings.
5. Layout: retain compact workbench and responsive behavior.
6. Components: reuse existing shared grid, account preferences, feedback, tabs and form components when applicable.
7. Feedback: accurate visible results, preserve safety-blocking validation and audit evidence.
8. Acceptance: exercise changed real business paths in appropriate isolated environment with applicable CI/UAT/release/rollback evidence; no live writes without authorization.
For meaningful releases, preserve exact source/build revision, affected routes, test evidence and previous rollback target using existing processes. Do not revive the old dual-site manifest/preflight scripts, require duplicate review, invent PASS, or re-test unrelated modules for a small fix.

## R4 Boundary / closure
No demonstrated missing production-critical feature justifies a new port from the retrieved historical evidence. Keep historical Git commits/PRs; no history rewrite or recovery branch. Do not recreate the retired domain, database, dedicated tasks or gateway. No new development work package. This review is based on historical PRs, retrieved deletion diffs and current governance; not an exhaustive source-level comparison of every historical branch, current production browser check, or zero-residue device scan. Local-only uncommitted artifacts may not be recoverable. Prior device cleanup completion remains separately verifiable; do not claim all devices zero-hit. No runtime, DB, production or external provider writes performed by this review.
