# 059 — kern/operations: the task engine out of TaxOS

**Milestone:** (outside the milestones) **Status:** ADR 0034 step 1 complete.
**Date:** 2026-12-07

## What was built

- **`packages/operations`** (`Kern\Operations`): what was `Kern\TaxRomania\Operations` — the run ledger,
  the schedule switches, the Tasks/Jobs/activity endpoints (the same 8 routes, names and middleware; checked
  against a snapshot of all 305 routes before and after), `kern:operations:running`, its migrations (file
  names unchanged, so nothing re-runs) and its translations.
- **The enum is gone.** A task is an `OperationTask` (key, command, schedule config key, module, arguments,
  listed, readOnly, long) that a package declares to `TaskRegistry` from its provider. The registry refuses a
  duplicate key and is sealed in `booted()`. Who declares what:
  - `kern/operations` — the core's four (`audit.verify_chains`, `access.sync`, `identity.prune_sessions`,
    `system.health_watch`);
  - `kern/tax-romania` (`TaxOsTasks`) — TaxOS's own, and `kern/legislation`'s and `kern/investments'`;
  - the application (`App\Companies\CompaniesTasks`) — `kern/companies`'s eight.
- **Config follows its owner.** The engine keeps `long_tasks`, `activity`, `scheduler`, `runs` and the core's
  two crons. Each task's cron moved to its package (`tax_romania.schedule.*`, `legislation.schedule.*`,
  `investments.schedule.*`, `companies.tasks.*`); freshness and the FX backfill's
  first year to `tax_romania`; the legislation document types to `legislation.form.document_types`; the
  health-probe timeout to `kern.health.timeout_seconds`. **Variable names and defaults are unchanged**: all
  20 schedules compared equal before and after, so an existing `.env` needs no edit.
- **What stayed in TaxOS** is `PlatformData` (freshness, the source allowlist), a deptrac layer with no grants
  in place of the old `Operations` one.

## Security

- No row, request or config value names a command: the registry is code and closed after boot; key and
  command are pattern-checked on declaration (no space, no option).
- The queued job carries only the key and resolves the task when it runs; an undeclared key runs nothing.
- **Fixed on the way:** a run of a task no package declares (one since removed, or a module not installed)
  was shown in the top-bar activity; it is now hidden, as is a Jobs-screen error line for such a job.
- The 404 for an unknown or hidden task is one method (`TaskModules::findFor`), used by run, pause and history.

## Review (two Sonnet agents: pentest, code quality) — fixed

- A failed task run could be re-queued by uuid with only `operations.run`, whatever its module, and the replay
  reused the run's id and lock owner. Now refused: 404 for a task the operator may not see, otherwise 409
  `TASK_RUN_AGAIN_FROM_TASKS` — it is started again from Tasks, as a new run.
- A queued companies job still ran after the module was switched off: the job now resolves its task through
  `TaskModules::find()` (declared *and* on).
- The run lock is per command, not per key: an import and its backfill share a command and wrote the same rows.
- A queue that refused a manual run left the task locked for the lock's lifetime: the lock is now released.
- A mistyped or unset cron expression is reported by name and only that task is unscheduled; it used to throw
  at tick time (mistyped) or vanish silently (unset).
- Failed jobs serialized before the move (`Kern\TaxRomania\Operations\…`) carry no readable key: their error
  line is now hidden and they are not retried (`RunOperationTask::isIn()`, one reader for both places).
- Task keys are bounded to the 64 characters their columns hold; the key pattern is one constant.
- Stale comments (enum, `config/operations.php`) in the front end, a migration, the configs and ADR 0015.

## Tests

- The app's operations tests moved to `tests/Feature/Operations`, on keys (`declaredTask('fx.import_daily')`).
- New: `DeclaredTasksTest` (every schedule resolves to a valid cron, bad ones reported, undeclared or switched-off
  tasks run nothing and show nowhere, shared-command lock, lock freed on dispatch failure, retry refused, 404s); the package's own suite (`Unit`: key/command rules, duplicates, seal;
  `Integration`: installs with the core alone, four tasks, two schedules, every endpoint behind sign-in).

## Follow-ups

- The crons keep code defaults so existing `.env` files keep working; dropping them (strict, as the rest of
  config) needs every installation's `.env` to carry them first.
- `operations.view` / `operations.run` are still in the platform's access catalogue; they move with step 2.
- Next: `KERN_WORKSPACES` (ADR 0034 step 2).
