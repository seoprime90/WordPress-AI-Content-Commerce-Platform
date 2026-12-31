# Working in this repository

WordPress plugin (`plugin/`), PHP 8.2+, WordPress 7.0+, modular monolith. The repository is the source of
truth: [status](docs/status.md), [current plan](docs/implementation/milestone-2-plan.md),
[architecture](docs/architecture.md), [decisions](docs/decisions.md),
[risks](docs/implementation/PROD-003-risk-register.md), [checks and layout](docs/development.md).

## Roles
- Claude Code: engineering manager and owner of delivery.
- Google Antigravity: architecture analysis and independent review; may implement self-contained tasks in
  its own worktree.
- Codex: only when the two above cannot resolve something.
- The Product Owner is spoken to in Persian. Code, documents and commits are in English.

## Rules
- Provider calls go only through the AI Gateway. Spending controls fail closed.
- Never put a credential in code, a prompt, a log, a commit or a report. No real provider calls in tests.
- Database changes are additive migrations (ADR-024). Components share only `Aiw\Contracts\*`.
- No run-time Composer or npm dependencies beyond Action Scheduler.
- Run `composer phpcs`, `composer phpstan`, `composer deps`, `composer test:unit` and the integration suite; CI must pass before merge.
- Work on a short-lived branch and open a pull request. Merge only when required checks pass.
- A task is Done only with the evidence its acceptance criteria ask for. Done is not production ready.

## Needs the Product Owner
Destructive or irreversible operations, production changes, unapproved architecture, security or
permission boundary changes, access to real credentials, network exposure, significant cost limits,
risk of data loss, product, legal or commercial decisions, and activating any retention period.
