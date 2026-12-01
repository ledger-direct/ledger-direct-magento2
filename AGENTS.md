# Notes for coding agents

## Decisions (binding)

Every LedgerDirect decision, also one that concerns this repository only, is an ADR in the private register
https://github.com/ledger-direct/ledger-direct-decisions; this repository holds no ADRs. Before planning or
changing code, run `bin/decisions` (or read INDEX.md there) and read every accepted ADR that applies to the
files you touch. If the register is not accessible in this session, say so at the start; never guess what it
decides.

- Accepted ADRs are binding. If a task conflicts with one, STOP: do not work around it. Write a superseding ADR
  with status `proposed`, explain the conflict, and ask the Maintainers.
- Only accepted ADRs bind. A `proposed` ADR is recorded, not decided, also when it is on `main`; if your task
  conflicts with one, say so, but it does not stop you.
- Agents never accept. Only the Maintainers do, and explicitly: with a line starting with `Accepts:` in the
  description of the register PR they merge, or with `bin/accept`. A merge alone accepts nothing. Never write
  `status: accepted`, never run `bin/accept`, never write an `Accepts:` line into a PR description.
- When your work makes a lasting decision (see the register's README, "What is an ADR"), write a `proposed` ADR
  as a PR in the register and name its id in the PR here. Without access to the register, write no ADR: say in
  the PR here that a decision still has to be recorded.
- The register is private. Never copy ADR text (title, summary, reasons, the wording of its rules) into this
  repository, a commit message or a PR description. ADR ids are public: name them ("Follows LD-0007").
- Never edit an accepted ADR's content. Supersede it with a new ADR, or add to it with one that `refines` it.
