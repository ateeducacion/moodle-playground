# SDD Index

This page lists every Software Design Document in Moodle Playground. See
[Software Design Documents](README.md) for the policy and
[`SDD-0000-template.md`](SDD-0000-template.md) for the starting point.

The index is maintained by hand. When an SDD is added or changes status,
update the table.

| ID | Title | Status | Date |
|---|---|---|---|
| [SDD-0000](SDD-0000-template.md) | Template | Template | — |
| [SDD-0001](SDD-0001-editable-blueprint-panel.md) | Editable blueprint panel | Implemented | 2026-07-03 |
| [SDD-0002](SDD-0002-incremental-navigation-and-reload-correctness.md) | Incremental navigation and reload correctness | Implemented | 2026-10-16 |
| [SDD-0003](SDD-0003-concise-blueprint-authoring.md) | Concise blueprint authoring: YAML, Gherkin and declarative shorthand | Implemented | 2026-12-07 |

SDD-0002 includes the PR #341 review follow-up, targeted browser validation and
the remaining legacy/manual-plugin recovery limits; it shipped with PR #341 (Implemented).
The second review adds hook-registry invalidation and exact POST/Reset regressions.
