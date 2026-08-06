# Test Suite for devtracker — Design

**Date:** 2026-08-06
**Status:** Approved for planning

## Goal

Give devtracker a real test suite covering the code that has actually broken, and make
that code testable in the process.

`tasks/lessons.md` records four production bugs. All four are in the Plan.io sync write
path, and three are in the same spot — the drop-out reconcile pass. Nothing in that path
is currently testable: the writers are free functions declared inside a route closure,
the Plan.io client is constructed inline from the `settings` table, and there is no
seam for a database.

The suite therefore has two jobs: pin the sync rules against regression, and prove the
one invariant `CLAUDE.md` calls critical (every entry into `awaiting_feedback` bumps
`feedback_rounds`, sets `last_sent_at`, and writes a `feedback_log` row).

## Decisions

| Decision | Choice |
|---|---|
| Framework | PHPUnit `^11` as `require-dev` in `src/api/composer.json` |
| Depth | Pure mapping logic + database write paths |
| Sync coverage | Orchestration included (loop + reconcile), via a faked Plan.io client |
| Test database | `devtracker_test` schema in the existing `devtracker_mysql` container, built by the real Phoenix migrations |
| Isolation | Per-test truncation, not transaction wrapping |
| Frontend | Out of scope — no Node toolchain is being introduced |

## Coverage Map

Each recorded lesson gets a named regression test. This mapping is the point of the
suite; a test that does not trace to a real failure mode or a stated invariant is not
worth its maintenance.

| Lesson (from `tasks/lessons.md`) | Test |
|---|---|
| 2026-07-30 — enumerated status lists strand rows (`on_hold` missing from the reconcile `IN (...)`) | `PlanioSyncTest`: a task in `on_hold` whose RM resolved upstream and dropped out of the payload ends up `done` |
| 2026-07-30 — verify the upstream mechanism | (methodological; no test) |
| 2026-08-06 — never backfill the history a rule keys on | `PlanioMappingTest`: `previousPlanioStatus === null` produces no hand-back nudge |
| 2026-08-06 — duplicated field lists rot in the least-travelled path | `PlanioMappingTest`: exact key-set assertion on `taskFieldsFromIssue()`; `PlanioSyncTest`: the drop-out path refreshes `title` and `assignee`, not only `status` |
| `CLAUDE.md` critical invariant | `FeedbackTest`: one `sendForFeedback()` call produces all three effects |

## Refactoring

Three extractions. Each is a **pure move** of existing logic — no behaviour change.
Route closures shrink to resolving dependencies and wrapping the result in `json()`.

### `src/api/services/PlanioClient.php` (new)

```php
interface PlanioClient
{
    public function status(): array;
    public function fetchIssue(int $id): array;
    public function syncIssues(): array;
}
```

`PlanioService` implements it; its body is unchanged. Tests use
`Tests\Support\FakePlanioClient`, which returns canned issue payloads and records which
issue ids were fetched individually (needed to assert the reconcile pass actually
re-fetched a dropped-out task).

### `src/api/planio_sync.php` (new)

Free functions, matching the style already established by `planio_mapping.php` — a
framework-free module that a test can `require` directly. Moved out of
`routes/planio.php` unchanged:

- `PLANIO_TASK_COLUMNS`
- `updateTaskFromIssue(\PDO $db, array $row, array $issue, bool $forceTracking = false): string`
- `insertTaskFromIssue(\PDO $db, array $issue): void`

Added, holding the logic currently inline in the route closures:

- `syncFromPlanio(\PDO $db, PlanioClient $client): array` — the main loop plus the
  drop-out reconcile pass. Returns `['imported' => int, 'updated' => int, 'total' => int]`,
  the same shape the route already returns. Note the existing asymmetry in how `updated`
  is counted: the main loop increments for every known issue it touches, the reconcile
  pass only when the status actually changed. That is preserved as-is — this is a move,
  not a cleanup — and a test pins it so the quirk is deliberate rather than latent.
- `importIssue(\PDO $db, PlanioClient $client, int $planioId): array` — returns
  `['task' => array, 'created' => bool]`.

`planioService()` stays in `routes/planio.php`: reading the `settings` table to build a
client is route-level dependency resolution, and keeping it there is what lets the
sync functions stay ignorant of both HTTP and configuration.

### `src/api/feedback_actions.php` (new)

- `sendForFeedback(\PDO $db, int $id, ?string $handedTo, ?string $note): ?array`
- `markFeedbackReceived(\PDO $db, int $id): ?array`

Both return the refreshed task row, or `null` when the task does not exist; the route
turns `null` into the existing 404 envelope. The transaction stays inside
`sendForFeedback` so the three side effects remain atomic in one place.

### Not changed

`db/Database.php` is left alone. Every extracted function takes `\PDO` explicitly —
exactly as `updateTaskFromIssue` already does — so tests construct their own connection
and the singleton never participates. No test-only API is added to production code.

## Test Database

`devtracker_test`, in the existing `devtracker_mysql` container. Real MySQL, so `ENUM`
columns, `NOW()`, `ON UPDATE CURRENT_TIMESTAMP`, and the `updated_at = updated_at`
preservation trick in the reorder route all behave as they do in production.

The schema is built by running the project's own Phoenix migrations with
`DB_NAME=devtracker_test`. Both `phoenix.php` and `Database.php` already read `DB_NAME`
from the environment, so this needs no new configuration. A hand-maintained test schema
is explicitly rejected: a second definition of the same tables is the duplicated-source
failure mode `lessons.md` warns about.

The `devtracker` MySQL user has privileges only on `devtracker`, so the test database is
created as `root` (credentials already in `docker-compose.yml`) and granted:

```sql
CREATE DATABASE IF NOT EXISTS devtracker_test
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL ON devtracker_test.* TO 'devtracker'@'%';
```

### Safety guard

The test bootstrap asserts the resolved database name ends in `_test` and aborts
otherwise, before opening a connection. The test schema lives on the same server as the
live board, so a mistyped `DB_NAME` is the one mistake that could destroy real data.

### Isolation

Each test truncates `task_links`, `feedback_log`, and `tasks` in `setUp()`, wrapped in
`SET FOREIGN_KEY_CHECKS = 0` / `= 1` — plain `TRUNCATE` fails on `tasks` because
`feedback_log` and `task_links` reference it.

Transaction-wrapped isolation is not used: `sendForFeedback()` opens its own
transaction and MySQL does not nest them, so wrapping would silently commit or error.

`settings` is not truncated; it keeps the defaults its migration seeds.

## Layout

```
src/api/phpunit.xml
src/api/tests/
  bootstrap.php                        # composer autoload, DB_NAME override, _test guard
  DatabaseTestCase.php                 # shared PDO, truncation, task factory
  Support/FakePlanioClient.php
  Unit/PlanioMappingTest.php
  Integration/PlanioWriterTest.php
  Integration/PlanioSyncTest.php
  Integration/FeedbackTest.php
```

`DatabaseTestCase` holds one static PDO for the whole run (reconnecting per test is the
main cost in a suite this size) and a `makeTask(array $overrides = []): int` factory
that inserts a task with sane defaults and returns its id. Fixtures are built through
that factory rather than raw SQL in each test, so a future column addition touches one
place.

`Unit/PlanioMappingTest` needs no database and does not extend `DatabaseTestCase`.

## Test Cases

### `Unit/PlanioMappingTest`

Ported from `tools/test_planio_mapping.php`, which is deleted once the port is verified
to assert the same things. The existing case table becomes a PHPUnit data provider —
its rows already read as `(local, previous Plan.io, current Plan.io) → expected`, which
maps onto a provider directly.

Carried over unchanged:

- Status resolution, all 12 existing cases: hand-back detection, the false positive it
  must not cause (sent locally while Plan.io never left `In Progress`), `null` previous
  status treated as unknown, terminal status winning, deploy-approval nudges, `on_hold`
  and `in_progress` being unaffected, `new` always taking the Plan.io status.
- Field extraction: each expected column, the exact key set
  (`array_keys($fields) === array_keys($expected)`), unassigned/projectless/undated
  issues yielding `null`, approval statuses yielding a `deploy_approval`, and a missing
  Plan.io status recording `null` rather than `''`.

Added:

- `mapPlanioStatus()` is case- and whitespace-insensitive (it already lowercases and
  trims; that is load-bearing for upstream statuses like `Approved for Production` and
  currently unpinned).
- An unrecognised Plan.io status maps to `new`.

### `Integration/PlanioWriterTest`

- `insertTaskFromIssue()` writes every Plan.io-owned column, sets `requester` from the
  issue author, and derives the initial `status` from the Plan.io status.
- `updateTaskFromIssue()` writes every column in `taskFieldsFromIssue()` — asserted
  against that function's key set rather than a hand-listed set, so a new tracked column
  cannot be added to the mapping and silently skipped by the writer.
- `updateTaskFromIssue()` leaves `requester` alone (author never changes).
- A real status change re-enables `tracking_enabled`; a title-only refresh does not.
- `forceTracking: true` re-enables `tracking_enabled` even when nothing else changed.
- `PLANIO_TASK_COLUMNS` selects every key `updateTaskFromIssue()` reads from `$row`
  (`id`, `status`, `planio_status`, `tracking_enabled`) — the guard for the class of bug
  where a writer starts reading a column its callers never selected.

### `Integration/PlanioSyncTest`

Driven by `FakePlanioClient`. Asserts database end state, not return values alone.

- An unseen issue is inserted as a new task; the return count reports it as imported.
- A known issue is refreshed, not duplicated.
- **Reconcile — the `on_hold` regression:** a tracked task in `on_hold`, absent from the
  payload, is individually re-fetched; a `Resolved` upstream status moves it to `done`.
- **Reconcile — column parity:** a task absent from the payload gets `title` and
  `assignee` refreshed, not merely `status`. This is the exact bug from
  2026-08-06 (RM15416 showed a subject Plan.io had changed weeks earlier).
- **Reconcile — predicate breadth:** a task in every non-`done` status is re-fetched
  when absent from the payload. The status list is read from the schema at runtime
  (`SHOW COLUMNS FROM tasks LIKE 'status'`, parsed, minus `done`) rather than hard-coded,
  so a status added to the enum is covered automatically and narrowing the reconcile
  predicate back to an explicit `IN (...)` list fails the test. This is the 2026-07-30
  lesson applied to the test itself: an enumerated list in the test would rot the same
  way the one in the query did.
- A `done` task is not re-fetched.
- A task with `planio_issue_id IS NULL` (created by hand in the app) is never touched
  by sync.
- An issue that 404s on individual re-fetch leaves local state completely unchanged —
  the `catch { continue; }` path.
- Sync never deletes a task.
- Hand-back through the full path: a task `awaiting_feedback` with
  `planio_status = 'Feedback'` whose issue arrives as `In Progress` ends
  `feedback_received`, and its stored `planio_status` is updated to `In Progress` so the
  next sync does not re-trigger.

### `Integration/FeedbackTest`

- **The invariant:** one `sendForFeedback()` call increments `feedback_rounds`, sets
  `last_sent_at`, sets `status` to `awaiting_feedback`, and inserts exactly one
  `feedback_log` row — all four asserted from a single call.
- A second round increments to 2 and produces a second log row.
- `handed_to` and `note` are persisted; an empty-string `handed_to` is stored as `null`
  (the `?: null` coercion in the current route).
- `sendForFeedback()` on a missing id returns `null`, writes nothing, and inserts no log
  row.
- `markFeedbackReceived()` sets the status and does **not** touch `feedback_rounds`,
  `last_sent_at`, or the log.

## Running

New `./dev test` command:

1. Create and grant `devtracker_test` as root (idempotent).
2. Run Phoenix migrations against it with `DB_NAME=devtracker_test`.
3. `php vendor/bin/phpunit` from `/var/www/api`.

Accepts pass-through arguments, e.g. `./dev test --filter PlanioSync`.

PHPUnit is a `require-dev` dependency. The Dockerfile's `composer install --no-dev`
stays as it is — the shipped image gains nothing. Because `src/api` is bind-mounted and
`vendor/` is the `devtracker_vendor` named volume, dev dependencies arrive via a
one-time `./dev composer install` (no `--no-dev`) into that volume. `./dev test` detects
a missing `vendor/bin/phpunit` and says exactly that rather than failing obscurely.

`src/api/composer.lock` is gitignored, so the committed change is `composer.json` only.

## Verification

The refactoring is the risky part — it moves working sync code that touches live data.

1. Extract in one commit with **no test changes**, then run a real sync against Plan.io
   and confirm the response counts and the affected rows are identical to a snapshot
   taken immediately before. Per `lessons.md`: snapshot `before.tsv` → act →
   `after.tsv` → `diff`, because the board drifts on its own while you work.
2. Add the suite in a following commit. It must fail if the extraction is reverted to a
   narrower column list, which is the property the whole suite exists to hold.
3. Confirm the `_test` guard actually aborts by pointing `DB_NAME` at `devtracker` and
   observing the abort before any connection opens.

## Out of Scope

- **HTTP layer** — routing, JSON envelopes, status codes. Routes become thin enough
  after the extraction that the logic worth testing is all below them.
- **`PlanioService`'s curl code** — needs a stub HTTP server to test meaningfully.
- **Frontend** (`store.js`, `board.js`, `taskCard.js`) — would require adding npm and a
  bundler to a project that deliberately has no build step.
- **Migration correctness** beyond "they run and produce a working schema."
- **`routes/settings.php`** and the task/link CRUD routes — thin PDO wrappers with no
  branching logic and no recorded failures.
