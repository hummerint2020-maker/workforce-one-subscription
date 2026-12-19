# Working method

Three steps for every release: **design, implement, review.** The design and the review run as read-only subagents on the strongest available model (the Agent tool with a `model` override). They never edit, commit or push. The main session implements.

## 1. Design (the architect)

For a new feature, a new request type, a schema change, or anything touching money, permissions, the approval engine or payroll. Small fixes skip it.

- Brief the architect with the owner's decisions (docs/tasks/*.md), the mockup, and the files the change will touch.
- It returns a design: data model and upgrade path, the exact files and functions to add or change, how it stays off by default, edge cases, the test list, and the risks.
- It lists **open questions for the owner** instead of deciding them. Product decisions belong to the owner; never settle one inside a design.
- The design is saved in `docs/tasks/<feature>.md` before implementation starts.

## 2. Implement

In the main session, following the design. Where the code has to differ from the design, say so in the PR section. Run the checks: unit, phpstan, phpcs, modules, translations, and the related e2e suites.

## 3. Review

Before the release is delivered, the reviewer reads the release diff against the design. Ask for ranked findings with `file:line`, a failing scenario and a fix, marked CONFIRMED or PLAUSIBLE.

- Money, permissions, concurrency and upgrade paths are always in the brief.
- A feature that is off by default must change nothing when off.
- Fix every CONFIRMED finding (and the PLAUSIBLE ones that hold up when traced), then rerun the affected tests. The PR section says which findings were fixed and which were not, and why.

Then deliver the report and the zip. A release is never treated as approved: wait for the owner.

## Conventions

- HTML mockups before any new UI. Company-site features (Saas-workforceone-app) are switchable and off by default.
- Always fetch and merge; never force-push. One release per approval type.

## This repository

- The plugin is `wfo-hq/`; only that folder ships. Composer, `vendor/` and `tests/` are for development.
- Architecture rules: PLAN.md, section «المعمارية». Domain = pure PHP, Application = services in a transaction, Infrastructure = WordPress. `python3 tests/check_boundaries.py` enforces the boundaries.
- Checks before a PR: `vendor/bin/phpunit`, `vendor/bin/phpstan analyse`, `vendor/bin/phpcs`, `python3 tests/check_boundaries.py`, and the integration scripts (`wp eval-file tests/integration/run.php`) on WordPress + MySQL.
- Migrations: a new numbered file in `wfo-hq/migrations/`, safe to run twice, never edited after merge; raise `Migrations::LATEST` in the same PR.
- Every change to money, state or keys goes through `Audit->record()` inside the same transaction. Nothing updates or deletes `audit_log` rows.
- Lost access to HQ: `wp user add-cap <user> wfohq_manage` from the server.
