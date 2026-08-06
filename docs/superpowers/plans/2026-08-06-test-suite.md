# devtracker Test Suite Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Give devtracker a PHPUnit suite covering the Plan.io mapping rules, the Plan.io sync write paths, and the send-feedback invariant — extracting that logic out of Slim route closures so it can be tested.

**Architecture:** Route closures currently hold the sync writers, the sync loop, and the feedback invariant inline, and build their Plan.io client from the `settings` table. Three extractions move that logic into framework-free modules that take an explicit `\PDO` and a `PlanioClient` interface. Tests then drive them against a real `devtracker_test` MySQL schema (built by the project's own Phoenix migrations) with a faked Plan.io client.

**Tech Stack:** PHP 8.4, Slim 4, PDO/MySQL 8, Phoenix migrations, PHPUnit 11, Docker Compose.

**Source spec:** `docs/superpowers/specs/2026-08-06-test-suite-design.md`

## Global Constraints

- PHPUnit `^11.5`, added as `require-dev` in `src/api/composer.json`. The Dockerfile's `composer install --no-dev` stays unchanged.
- Test database is `devtracker_test`, inside the existing `devtracker_mysql` container. Schema built by the project's real Phoenix migrations with `DB_NAME=devtracker_test` — never by a hand-written schema file.
- `tests/bootstrap.php` MUST abort before opening any connection if the resolved database name does not end in `_test`. The live board lives on the same MySQL server.
- `src/api/db/Database.php` is NOT modified. Every extracted function takes `\PDO` explicitly. No test-only API is added to production code.
- All three extractions are **pure moves**. Preserve existing behaviour exactly, including the asymmetric `updated` counting in sync (main loop counts every touched issue; reconcile pass counts only status changes). Do not "fix" anything while moving it.
- Free functions in non-namespaced files (matching `planio_mapping.php`'s established style) for `planio_sync.php` and `feedback_actions.php`. Namespaced classes under `App\` for services, `Tests\` for test support.
- Tests use per-test truncation, never transaction wrapping — `sendForFeedback()` opens its own transaction and MySQL does not nest.
- Test names use `snake_case` after a `test_` prefix.
- Every test must trace to a bug in `tasks/lessons.md` or a stated invariant.
- Containers must be running (`./dev up`) for any task from Task 1 onward.

## File Structure

**Created:**
| File | Responsibility |
|---|---|
| `src/api/phpunit.xml` | PHPUnit config: bootstrap, two test suites (unit/integration) |
| `src/api/tests/bootstrap.php` | Autoload, resolve test DB name, `_test` safety guard |
| `src/api/tests/DatabaseTestCase.php` | Shared PDO, per-test truncation, task factory |
| `src/api/tests/Support/FakePlanioClient.php` | Canned `PlanioClient` — payload set vs. individually-fetchable set |
| `src/api/tests/Support/Issue.php` | Builds Plan.io issue payload arrays for fixtures |
| `src/api/tests/Unit/PlanioMappingTest.php` | Pure mapping/status-resolution rules (no DB) |
| `src/api/tests/Integration/TestHarnessTest.php` | Proves the harness itself: `_test` DB, factory, truncation |
| `src/api/tests/Integration/PlanioWriterTest.php` | `updateTaskFromIssue` / `insertTaskFromIssue` against MySQL |
| `src/api/tests/Integration/PlanioSyncTest.php` | `syncFromPlanio` / `importIssue` orchestration |
| `src/api/tests/Integration/FeedbackTest.php` | The three-effect `awaiting_feedback` invariant |
| `src/api/services/PlanioClient.php` | Interface: the slice of Plan.io sync needs |
| `src/api/planio_sync.php` | Sync writers + orchestration, no HTTP, no config |
| `src/api/feedback_actions.php` | `sendForFeedback`, `markFeedbackReceived`, `taskById` |

**Modified:**
| File | Change |
|---|---|
| `src/api/composer.json` | `require-dev` + `autoload-dev` |
| `src/api/services/PlanioService.php:8` | `implements PlanioClient` |
| `src/api/routes/planio.php` | Writers and orchestration removed; closures become thin |
| `src/api/routes/feedback.php` | Both closures delegate to `feedback_actions.php` |
| `src/api/planio_mapping.php:6-7` | Comment points at the PHPUnit test, not the deleted script |
| `dev` | New `test` command |
| `.gitignore` | Ignore `src/api/.phpunit.cache/` |
| `README.md` | Testing section; project layout |
| `CLAUDE.md` | Replace "No test framework is specified"; new backend files |

**Deleted:**
- `src/api/tools/test_planio_mapping.php` (ported to `Unit/PlanioMappingTest.php` in Task 2)

---

### Task 1: Test harness

Installs PHPUnit, creates the test database plumbing and the `_test` safety guard, and adds `./dev test`. Deliverable: `./dev test` runs green against a schema built by the real migrations.

**Files:**
- Modify: `src/api/composer.json`
- Create: `src/api/phpunit.xml`
- Create: `src/api/tests/bootstrap.php`
- Create: `src/api/tests/DatabaseTestCase.php`
- Test: `src/api/tests/Integration/TestHarnessTest.php`
- Modify: `dev:44` (add a `test)` case before the `*)` default), `dev:59` (usage text)
- Modify: `.gitignore`

**Interfaces:**
- Consumes: nothing.
- Produces: `Tests\DatabaseTestCase`, an abstract `PHPUnit\Framework\TestCase` subclass exposing `protected \PDO $db`, `protected function makeTask(array $overrides = []): int` (returns the new task id), and `protected function task(int $id): array` (asserts the row exists, returns it). Every later DB-backed test extends it. Also produces the `./dev test [phpunit-args...]` command.

- [ ] **Step 1: Add PHPUnit as a dev dependency**

Edit `src/api/composer.json` to add `require-dev` and `autoload-dev`. Full file after the edit:

```json
{
    "require": {
        "php": ">=8.4",
        "slim/slim": "^4.12",
        "slim/psr7": "^1.6",
        "php-di/php-di": "^7.0",
        "vlucas/phpdotenv": "^5.6",
        "lulco/phoenix": "^2.6"
    },
    "require-dev": {
        "phpunit/phpunit": "^11.5"
    },
    "autoload": {
        "psr-4": {
            "App\\": ""
        }
    },
    "autoload-dev": {
        "psr-4": {
            "Tests\\": "tests/"
        }
    }
}
```

- [ ] **Step 2: Install it into the vendor volume**

`vendor/` is the `devtracker_vendor` named volume, and the image was built with `--no-dev`, so dev dependencies have to be installed into the running container:

```bash
./dev composer install
```

Expected: PHPUnit 11.x is installed. Verify:

```bash
docker exec devtracker_app test -f /var/www/api/vendor/bin/phpunit && echo present
```

Expected output: `present`

- [ ] **Step 3: Create the PHPUnit config**

Create `src/api/phpunit.xml`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="tests/bootstrap.php"
         cacheDirectory=".phpunit.cache"
         colors="true"
         failOnRisky="true"
         failOnWarning="true"
         beStrictAboutOutputDuringTests="true">
    <testsuites>
        <testsuite name="unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="integration">
            <directory>tests/Integration</directory>
        </testsuite>
    </testsuites>
</phpunit>
```

- [ ] **Step 4: Create the bootstrap with the safety guard**

Create `src/api/tests/bootstrap.php`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

// The test schema lives on the same MySQL server as the live board, so the one
// mistake that could destroy real data is a wrong database name. Refuse to run
// unless the name is unmistakably a test database, and refuse before opening any
// connection.
$name = getenv('TEST_DB_NAME') ?: 'devtracker_test';

if (!str_ends_with($name, '_test')) {
    fwrite(STDERR, "Refusing to run: database name '$name' does not end in '_test'.\n");
    exit(1);
}

// Both DatabaseTestCase and App\db\Database read DB_NAME from the environment, so
// setting it here is enough — nothing needs a test-only code path.
putenv("DB_NAME=$name");
$_ENV['DB_NAME'] = $name;
```

- [ ] **Step 5: Create the base test case**

Create `src/api/tests/DatabaseTestCase.php`:

```php
<?php
declare(strict_types=1);

namespace Tests;

use PDO;
use PHPUnit\Framework\TestCase;

// Base class for tests that touch MySQL. One connection for the whole run, and
// every test starts from empty tables.
abstract class DatabaseTestCase extends TestCase
{
    private static ?PDO $pdo = null;

    protected PDO $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = self::pdo();
        $this->truncateAll();
    }

    protected static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $env = fn(string $k, string $d): string => (string)($_ENV[$k] ?? getenv($k) ?: $d);

            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                $env('DB_HOST', 'mysql'),
                $env('DB_PORT', '3306'),
                $env('DB_NAME', 'devtracker_test')
            );

            self::$pdo = new PDO($dsn, $env('DB_USER', 'devtracker'), $env('DB_PASS', 'devtracker'), [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        }

        return self::$pdo;
    }

    // TRUNCATE fails on `tasks` while feedback_log and task_links reference it,
    // so FK checks come off for the duration. `settings` is left alone — it keeps
    // the defaults its migration seeds.
    protected function truncateAll(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['task_links', 'feedback_log', 'tasks'] as $table) {
            $this->db->exec("TRUNCATE TABLE $table");
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    // Inserts a task and returns its id. Defaults describe a hand-made local task;
    // pass overrides only for the columns a test actually cares about. Fixtures go
    // through here rather than raw SQL so a future column touches one place.
    protected function makeTask(array $overrides = []): int
    {
        $row = array_merge([
            'planio_issue_id'  => null,
            'title'            => 'A task',
            'project'          => null,
            'requester'        => null,
            'assignee'         => null,
            'status'           => 'new',
            'tracking_enabled' => 1,
            'deploy_approval'  => null,
            'planio_status'    => null,
            'priority'         => 2,
            'due_date'         => null,
            'notes'            => null,
            'feedback_rounds'  => 0,
            'last_sent_at'     => null,
        ], $overrides);

        $columns      = array_keys($row);
        $placeholders = implode(', ', array_map(fn(string $c): string => ":$c", $columns));

        $this->db->prepare(
            'INSERT INTO tasks (' . implode(', ', $columns) . ") VALUES ($placeholders)"
        )->execute($row);

        return (int)$this->db->lastInsertId();
    }

    protected function task(int $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM tasks WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        self::assertIsArray($row, "task $id not found");

        return $row;
    }
}
```

- [ ] **Step 6: Write the failing harness test**

Create `src/api/tests/Integration/TestHarnessTest.php`. These three tests are not ceremony: the first is the live-data guard, and the third is the only thing that proves isolation actually works (it passes only because `setUp()` truncated what the test before it inserted).

```php
<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\DatabaseTestCase;

final class TestHarnessTest extends DatabaseTestCase
{
    public function test_it_is_connected_to_a_test_database(): void
    {
        $name = (string)$this->db->query('SELECT DATABASE()')->fetchColumn();

        self::assertStringEndsWith('_test', $name);
    }

    public function test_make_task_inserts_a_row_with_the_given_overrides(): void
    {
        $id = $this->makeTask(['title' => 'RM1 - a thing', 'status' => 'on_hold']);

        $task = $this->task($id);

        self::assertSame('RM1 - a thing', $task['title']);
        self::assertSame('on_hold', $task['status']);
    }

    // Runs after the test above, which left a row behind. Passes only if setUp()
    // truncated it.
    public function test_tables_are_empty_at_the_start_of_each_test(): void
    {
        self::assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM tasks')->fetchColumn());
    }
}
```

- [ ] **Step 7: Add the `./dev test` command**

In `dev`, insert this case immediately before the `*)` default case (currently `dev:45`):

```bash
  test)
    if ! docker exec devtracker_app test -f /var/www/api/vendor/bin/phpunit; then
      echo "PHPUnit is not installed. Dev dependencies live in the vendor volume:"
      echo "  ./dev composer install"
      exit 1
    fi
    # The devtracker user has no CREATE DATABASE privilege, so root does this part.
    docker exec devtracker_mysql mysql -uroot -proot -e \
      "CREATE DATABASE IF NOT EXISTS devtracker_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
       GRANT ALL ON devtracker_test.* TO 'devtracker'@'%';
       FLUSH PRIVILEGES;"
    # Same migrations as production, pointed at the test schema.
    docker exec -e DB_NAME=devtracker_test devtracker_app \
      php /var/www/api/vendor/bin/phoenix migrate --config /var/www/api/phoenix.php
    docker exec -w /var/www/api devtracker_app php vendor/bin/phpunit "${@:2}"
    ;;
```

And add to the usage text after the `migrate:create` line (`dev:57`):

```bash
    echo "  test            Run the PHPUnit suite (e.g. ./dev test --filter PlanioSync)"
```

- [ ] **Step 8: Run the suite**

```bash
./dev test
```

Expected: `OK (3 tests, 5 assertions)`. If it fails with `Unknown database 'devtracker_test'`, the root grant step did not run — re-read Step 7. If it fails with `Access denied`, check `MYSQL_ROOT_PASSWORD` is still `root` in `docker-compose.yml:28`.

- [ ] **Step 9: Verify the safety guard actually aborts**

```bash
docker exec -w /var/www/api -e TEST_DB_NAME=devtracker devtracker_app php vendor/bin/phpunit; echo "exit=$?"
```

Expected: `Refusing to run: database name 'devtracker' does not end in '_test'.` and `exit=1`. No tests run, no connection opened.

- [ ] **Step 10: Ignore the PHPUnit cache**

Add to `.gitignore`:

```
src/api/.phpunit.cache/
```

- [ ] **Step 11: Commit**

```bash
git add .gitignore dev src/api/composer.json src/api/phpunit.xml src/api/tests
git commit -m "test: add PHPUnit harness and devtracker_test database

Per-test truncation rather than transaction wrapping — sendForFeedback opens
its own transaction and MySQL does not nest them. Bootstrap refuses to run
against a database whose name does not end in _test, because the test schema
shares a server with the live board."
```

---

### Task 2: Port the Plan.io mapping tests to PHPUnit

`tools/test_planio_mapping.php` already asserts the right things with a hand-rolled `check()` helper. Port it, add two cases it misses, delete it. No production logic changes.

**Files:**
- Create: `src/api/tests/Unit/PlanioMappingTest.php`
- Modify: `src/api/planio_mapping.php:6-7` (comment reference)
- Delete: `src/api/tools/test_planio_mapping.php`

**Interfaces:**
- Consumes: `Tests\DatabaseTestCase` is *not* used here — these functions need no database.
- Produces: nothing later tasks depend on. Confirms the signatures later tasks call: `taskFieldsFromIssue(array $issue): array` returning keys `title, project, assignee, due_date, deploy_approval, planio_status`; `mapPlanioStatus(string): string`; `mapPlanioApproval(string): ?string`; `resolvePlanioStatus(string $localStatus, string $mappedStatus, ?string $approval, ?string $previousPlanioStatus = null): string`.

- [ ] **Step 1: Write the test class**

Create `src/api/tests/Unit/PlanioMappingTest.php`. The 12 status-resolution cases and every field-extraction assertion are carried over from the deleted script; the last two test methods are new. `planio_mapping.php` holds free functions in the global namespace, so it is `require_once`d rather than autoloaded, and the functions are called with a leading `\`.

```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../planio_mapping.php';

final class PlanioMappingTest extends TestCase
{
    // (local status, last-seen Plan.io status, current Plan.io status) → expected
    // local status. Mirrors what routes/planio.php computes on every sync.
    public static function statusResolutionCases(): array
    {
        return [
            'requester hands an RM back: Feedback → In Progress' =>
                ['awaiting_feedback', 'Feedback', 'In Progress', 'feedback_received'],
            'requester hands back to a fresh New state' =>
                ['awaiting_feedback', 'Feedback', 'New', 'feedback_received'],

            // The false positive this rule must not cause: sending for feedback from
            // the app without touching Plan.io leaves the RM in In Progress. That is
            // not a hand-back, so the card must keep waiting — otherwise the next
            // sync destroys the days-blocked tracking.
            'sent for feedback locally, Plan.io never left In Progress' =>
                ['awaiting_feedback', 'In Progress', 'In Progress', 'awaiting_feedback'],

            // lessons.md 2026-08-06: NULL means "never observed", and an unknown
            // previous status must never trigger an action.
            'last-seen Plan.io status unknown (pre-migration row)' =>
                ['awaiting_feedback', null, 'In Progress', 'awaiting_feedback'],

            'still waiting: Plan.io still in Feedback' =>
                ['awaiting_feedback', 'Feedback', 'Feedback', 'awaiting_feedback'],
            'parked upstream is not a hand-back' =>
                ['awaiting_feedback', 'Feedback', 'On hold', 'awaiting_feedback'],

            'terminal status still wins over a hand-back' =>
                ['awaiting_feedback', 'Feedback', 'Resolved', 'done'],
            'deploy approval still nudges' =>
                ['awaiting_feedback', 'Feedback', 'Approved for staging', 'feedback_received'],
            'in_progress is not affected by the hand-back rule' =>
                ['in_progress', 'Feedback', 'In Progress', 'in_progress'],
            'a parked task stays parked' =>
                ['on_hold', 'Feedback', 'In Progress', 'on_hold'],
            'a new task always takes the Plan.io status' =>
                ['new', 'Feedback', 'In Progress', 'in_progress'],
            'terminal status still moves a parked task to done' =>
                ['on_hold', 'Feedback', 'Closed', 'done'],
        ];
    }

    #[DataProvider('statusResolutionCases')]
    public function test_resolves_planio_status_against_the_local_one(
        string $local,
        ?string $previousPlanioStatus,
        string $currentPlanioStatus,
        string $expected,
    ): void {
        $actual = \resolvePlanioStatus(
            $local,
            \mapPlanioStatus($currentPlanioStatus),
            \mapPlanioApproval($currentPlanioStatus),
            $previousPlanioStatus,
        );

        self::assertSame($expected, $actual, sprintf(
            'local=%s prev=%s planio=%s',
            $local,
            $previousPlanioStatus ?? 'null',
            $currentPlanioStatus,
        ));
    }

    public function test_extracts_every_tracked_field_from_an_issue(): void
    {
        $fields = \taskFieldsFromIssue([
            'id'          => 15497,
            'subject'     => 'Global - Invalid characters remain on vehicle plates',
            'project'     => ['name' => 'Enterprise: Stallion'],
            'assigned_to' => ['name' => 'Misun Gweon'],
            'author'      => ['name' => 'Misun Gweon'],
            'due_date'    => '2026-08-14',
            'status'      => ['name' => 'Feedback'],
        ]);

        self::assertSame([
            'title'           => 'RM15497 - Global - Invalid characters remain on vehicle plates',
            'project'         => 'Enterprise: Stallion',
            'assignee'        => 'Misun Gweon',
            'due_date'        => '2026-08-14',
            'deploy_approval' => null,
            'planio_status'   => 'Feedback',
        ], $fields);
    }

    // lessons.md 2026-08-06: three bugs came from separate code paths keeping their
    // own column lists. This pins the exact key set so adding a field to the mapping
    // without teaching every writer about it cannot pass silently.
    public function test_tracks_exactly_the_expected_column_set(): void
    {
        $fields = \taskFieldsFromIssue(['id' => 1, 'subject' => 'x', 'status' => ['name' => 'New']]);

        self::assertSame(
            ['title', 'project', 'assignee', 'due_date', 'deploy_approval', 'planio_status'],
            array_keys($fields),
        );
    }

    public function test_absent_issue_fields_become_null(): void
    {
        $fields = \taskFieldsFromIssue(['id' => 1, 'subject' => 'x', 'status' => ['name' => 'New']]);

        self::assertNull($fields['assignee']);
        self::assertNull($fields['project']);
        self::assertNull($fields['due_date']);
    }

    public function test_an_approval_status_yields_a_deploy_approval_and_keeps_the_raw_name(): void
    {
        $fields = \taskFieldsFromIssue([
            'id' => 2, 'subject' => 'y', 'status' => ['name' => 'Approved for Production'],
        ]);

        self::assertSame('production', $fields['deploy_approval']);
        self::assertSame('Approved for Production', $fields['planio_status']);
    }

    // Never '' — resolvePlanioStatus treats NULL as "unknown, take no action", and an
    // empty string would read as a real observation.
    public function test_a_missing_planio_status_records_null_not_an_empty_string(): void
    {
        $fields = \taskFieldsFromIssue(['id' => 3, 'subject' => 'z']);

        self::assertNull($fields['planio_status']);
    }

    // New: the trim/lowercase in mapPlanioStatus is load-bearing for upstream names
    // like "Approved for Production" and was previously unpinned.
    public function test_status_mapping_ignores_case_and_surrounding_whitespace(): void
    {
        self::assertSame('in_progress', \mapPlanioStatus('  IN PROGRESS  '));
        self::assertSame('awaiting_feedback', \mapPlanioStatus('feedback'));
        self::assertSame('on_hold', \mapPlanioStatus('ON HOLD'));
        self::assertSame('feedback_received', \mapPlanioStatus(' approved for staging '));
    }

    // New: an unrecognised upstream status must land somewhere harmless.
    public function test_an_unrecognised_planio_status_maps_to_new(): void
    {
        self::assertSame('new', \mapPlanioStatus('Awaiting Third Party'));
        self::assertNull(\mapPlanioApproval('Awaiting Third Party'));
    }
}
```

- [ ] **Step 2: Run the new test class**

```bash
./dev test --filter PlanioMappingTest
```

Expected: PASS — 19 tests (12 from the data provider, 7 methods). These assert existing behaviour, so they must pass immediately. If a data-provider case fails, the port is wrong, not the production code — compare against the case table in `tools/test_planio_mapping.php:34-67` before changing anything in `planio_mapping.php`.

- [ ] **Step 3: Confirm the old script still agrees, then delete it**

Run the script one last time to confirm both agree on the same 12 cases:

```bash
docker compose exec -T app php /var/www/api/tools/test_planio_mapping.php
```

Expected: `25 passed, 0 failed`. Then:

```bash
git rm src/api/tools/test_planio_mapping.php
```

`src/api/tools/` becomes empty and disappears with it.

- [ ] **Step 4: Update the comment that pointed at the deleted script**

In `src/api/planio_mapping.php`, replace lines 6-7 — currently:

```php
// no DB or HTTP, so the sync rules can be exercised directly by
// tools/test_planio_mapping.php without booting Slim. routes/planio.php is the
// only consumer.
```

with:

```php
// no DB or HTTP, so the sync rules can be exercised directly by
// tests/Unit/PlanioMappingTest.php without booting Slim or touching MySQL.
// routes/planio.php and planio_sync.php are the only consumers.
```

- [ ] **Step 5: Run the whole suite**

```bash
./dev test
```

Expected: `OK (22 tests, ...)` — Task 1's 3 plus these 19.

- [ ] **Step 6: Commit**

```bash
git add src/api/tests/Unit/PlanioMappingTest.php src/api/planio_mapping.php
git commit -m "test: port Plan.io mapping checks to PHPUnit

Same 12 status-resolution cases and field-extraction assertions the hand-rolled
tools/ script carried, as a data provider. Adds two it missed: case/whitespace
insensitivity in mapPlanioStatus, and an unrecognised status mapping to 'new'."
```

---

### Task 3: Extract the sync writers behind a client interface

Moves `PLANIO_TASK_COLUMNS`, `updateTaskFromIssue()`, and `insertTaskFromIssue()` out of `routes/planio.php` into a new `planio_sync.php`, and introduces the `PlanioClient` interface that Task 4 needs. Test-first: the tests are written against the new file before it exists.

**Files:**
- Create: `src/api/services/PlanioClient.php`
- Create: `src/api/planio_sync.php`
- Modify: `src/api/services/PlanioService.php:8`
- Modify: `src/api/routes/planio.php:9`, `:33-100` (remove moved code)
- Test: `src/api/tests/Integration/PlanioWriterTest.php`

**Interfaces:**
- Consumes: `Tests\DatabaseTestCase` (`$this->db`, `makeTask()`, `task()`) from Task 1. The mapping functions confirmed in Task 2.
- Produces:
  - `App\services\PlanioClient` — interface with `status(): array`, `fetchIssue(int $id): array`, `syncIssues(): array`. Task 4's fake implements it.
  - `planio_sync.php` global constant `PLANIO_TASK_COLUMNS` (string, a SQL select list) and functions `updateTaskFromIssue(\PDO $db, array $row, array $issue, bool $forceTracking = false): string` (returns the resolved status) and `insertTaskFromIssue(\PDO $db, array $issue): void`. Task 4 adds two more functions to this same file.

- [ ] **Step 1: Write the failing writer test**

Create `src/api/tests/Integration/PlanioWriterTest.php`:

```php
<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\DatabaseTestCase;

require_once __DIR__ . '/../../planio_sync.php';

final class PlanioWriterTest extends DatabaseTestCase
{
    private const ISSUE = [
        'id'          => 15497,
        'subject'     => 'Invalid characters remain on vehicle plates',
        'project'     => ['name' => 'Enterprise: Stallion'],
        'assigned_to' => ['name' => 'Misun Gweon'],
        'author'      => ['name' => 'Priya Raman'],
        'due_date'    => '2026-08-14',
        'status'      => ['name' => 'Feedback'],
    ];

    // Selects exactly what the production callers select, so a column dropped from
    // PLANIO_TASK_COLUMNS shows up here as changed behaviour rather than as a
    // silently-null read.
    private function trackedRow(int $planioIssueId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . PLANIO_TASK_COLUMNS . ' FROM tasks WHERE planio_issue_id = ?'
        );
        $stmt->execute([$planioIssueId]);
        $row = $stmt->fetch();

        self::assertIsArray($row, "no tracked row for issue $planioIssueId");

        return $row;
    }

    public function test_insert_writes_every_planio_owned_column(): void
    {
        \insertTaskFromIssue($this->db, self::ISSUE);

        $task = $this->task((int)$this->db->lastInsertId());

        self::assertSame(15497, (int)$task['planio_issue_id']);
        self::assertSame('RM15497 - Invalid characters remain on vehicle plates', $task['title']);
        self::assertSame('Enterprise: Stallion', $task['project']);
        self::assertSame('Misun Gweon', $task['assignee']);
        self::assertSame('2026-08-14', $task['due_date']);
        self::assertSame('Feedback', $task['planio_status']);
        self::assertNull($task['deploy_approval']);
        // Derived from the Plan.io status, because a brand new task has no local
        // status to defend.
        self::assertSame('awaiting_feedback', $task['status']);
    }

    public function test_insert_records_the_issue_author_as_the_requester(): void
    {
        \insertTaskFromIssue($this->db, self::ISSUE);

        self::assertSame('Priya Raman', $this->task((int)$this->db->lastInsertId())['requester']);
    }

    // The parity assertion. Derives what to check from taskFieldsFromIssue()'s own
    // key set rather than a hand-written list, so a column added to the mapping and
    // skipped by the writer fails here instead of stranding data in production.
    public function test_update_refreshes_every_column_the_mapping_tracks(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15497,
            'title'           => 'RM15497 - the old subject',
            'project'         => 'Some Other Project',
            'assignee'        => 'Someone Else',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        \updateTaskFromIssue($this->db, $this->trackedRow(15497), self::ISSUE);

        $task = $this->task($id);
        foreach (\taskFieldsFromIssue(self::ISSUE) as $column => $expected) {
            self::assertSame($expected, $task[$column], "column '$column' was not refreshed");
        }
    }

    public function test_update_leaves_the_requester_alone(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15497,
            'requester'       => 'Original Author',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        \updateTaskFromIssue($this->db, $this->trackedRow(15497), self::ISSUE);

        self::assertSame('Original Author', $this->task($id)['requester']);
    }

    public function test_a_status_change_re_enables_tracking(): void
    {
        $id = $this->makeTask([
            'planio_issue_id'  => 15497,
            'status'           => 'in_progress',
            'planio_status'    => 'In Progress',
            'tracking_enabled' => 0,
        ]);

        // Resolved upstream forces 'done' — a real status change.
        $issue = array_merge(self::ISSUE, ['status' => ['name' => 'Resolved']]);
        $status = \updateTaskFromIssue($this->db, $this->trackedRow(15497), $issue);

        self::assertSame('done', $status);
        self::assertSame(1, (int)$this->task($id)['tracking_enabled']);
    }

    public function test_a_title_only_refresh_does_not_re_enable_tracking(): void
    {
        $id = $this->makeTask([
            'planio_issue_id'  => 15497,
            'title'            => 'RM15497 - the old subject',
            'status'           => 'in_progress',
            'planio_status'    => 'In Progress',
            'tracking_enabled' => 0,
        ]);

        // Still In Progress upstream, so the local status is unchanged; only the
        // subject moved.
        $issue = array_merge(self::ISSUE, ['status' => ['name' => 'In Progress']]);
        \updateTaskFromIssue($this->db, $this->trackedRow(15497), $issue);

        $task = $this->task($id);
        self::assertSame(0, (int)$task['tracking_enabled'], 'a cosmetic refresh must not re-surface a task');
        self::assertSame('RM15497 - Invalid characters remain on vehicle plates', $task['title']);
    }

    public function test_force_tracking_re_enables_tracking_when_nothing_changed(): void
    {
        $id = $this->makeTask([
            'planio_issue_id'  => 15497,
            'title'            => 'RM15497 - Invalid characters remain on vehicle plates',
            'status'           => 'in_progress',
            'planio_status'    => 'In Progress',
            'tracking_enabled' => 0,
        ]);

        $issue = array_merge(self::ISSUE, ['status' => ['name' => 'In Progress']]);
        \updateTaskFromIssue($this->db, $this->trackedRow(15497), $issue, forceTracking: true);

        self::assertSame(1, (int)$this->task($id)['tracking_enabled']);
    }

    // A hand-back is resolved from the *previous* Plan.io status, which the writer
    // reads out of its $row argument. Selecting that row through
    // PLANIO_TASK_COLUMNS is what proves the shared select list still carries
    // planio_status — drop it and this test sees NULL and no hand-back.
    public function test_the_shared_select_list_carries_what_the_writer_reads(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15497,
            'status'          => 'awaiting_feedback',
            'planio_status'   => 'Feedback',
        ]);

        $issue = array_merge(self::ISSUE, ['status' => ['name' => 'In Progress']]);
        $status = \updateTaskFromIssue($this->db, $this->trackedRow(15497), $issue);

        self::assertSame('feedback_received', $status);
        self::assertSame('feedback_received', $this->task($id)['status']);
    }
}
```

- [ ] **Step 2: Run it and confirm it fails for the right reason**

```bash
./dev test --filter PlanioWriterTest
```

Expected: a fatal error — `Failed to open stream: No such file or directory` for `planio_sync.php`. Not an assertion failure: the file does not exist yet.

- [ ] **Step 3: Create the client interface**

Create `src/api/services/PlanioClient.php`:

```php
<?php
declare(strict_types=1);

namespace App\services;

// The slice of Plan.io that sync and import need. PlanioService is the real
// implementation; tests substitute a fake so the sync rules can be driven with
// canned issue payloads instead of the network — lessons.md 2026-07-30 records
// ambient Plan.io drift being misattributed to a code change.
interface PlanioClient
{
    public function status(): array;

    public function fetchIssue(int $id): array;

    public function syncIssues(): array;
}
```

- [ ] **Step 4: Declare that PlanioService implements it**

In `src/api/services/PlanioService.php`, change line 8 from:

```php
class PlanioService
```

to:

```php
class PlanioService implements PlanioClient
```

No other change — the three method signatures already match.

- [ ] **Step 5: Create planio_sync.php with the moved writers**

Create `src/api/planio_sync.php`. The constant, both functions, and their comments are moved verbatim from `routes/planio.php:33-100`:

```php
<?php
declare(strict_types=1);

// Plan.io → local write paths. Takes a PDO explicitly and knows nothing about
// Slim, HTTP, or the settings table, so sync can be exercised against a test
// database with a faked client. routes/planio.php resolves the dependencies and
// calls in here.

require_once __DIR__ . '/planio_mapping.php';

// Columns every caller needs to refresh a tracked task from a Plan.io issue.
const PLANIO_TASK_COLUMNS = 'id, planio_issue_id, status, planio_status, tracking_enabled';

// Refreshes an already-tracked task from its Plan.io issue and returns the status
// it ended up in. The single write path for sync's main loop, sync's drop-out
// reconcile pass, and manual import — keeping them here is what stops one path
// from tracking fewer columns than another.
//
// $forceTracking re-surfaces the task regardless of whether anything changed;
// import sets it because asking for an RM by number is an explicit request to see
// it on the board.
function updateTaskFromIssue(\PDO $db, array $row, array $issue, bool $forceTracking = false): string
{
    $fields    = taskFieldsFromIssue($issue);
    $newStatus = resolvePlanioStatus(
        $row['status'],
        mapPlanioStatus((string)$fields['planio_status']),
        $fields['deploy_approval'],
        $row['planio_status']
    );

    // A real status change on the RM re-surfaces a task the developer stopped
    // tracking; a mere title/project refresh does not.
    $trackingEnabled = ($forceTracking || $newStatus !== $row['status'])
        ? 1
        : (int)$row['tracking_enabled'];

    $db->prepare(
        'UPDATE tasks SET title = ?, project = ?, assignee = ?, due_date = ?, deploy_approval = ?,
                          planio_status = ?, status = ?, tracking_enabled = ?
         WHERE id = ?'
    )->execute([
        $fields['title'],
        $fields['project'],
        $fields['assignee'],
        $fields['due_date'],
        $fields['deploy_approval'],
        $fields['planio_status'],
        $newStatus,
        $trackingEnabled,
        (int)$row['id'],
    ]);

    return $newStatus;
}

// Inserts a task for a Plan.io issue we have never seen. `requester` is only set
// here — an issue's author doesn't change, so refreshes leave it alone.
function insertTaskFromIssue(\PDO $db, array $issue): void
{
    $fields = taskFieldsFromIssue($issue);

    $db->prepare(
        'INSERT INTO tasks (planio_issue_id, title, project, requester, assignee, due_date,
                            deploy_approval, planio_status, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        (int)$issue['id'],
        $fields['title'],
        $fields['project'],
        $issue['author']['name'] ?? null,
        $fields['assignee'],
        $fields['due_date'],
        $fields['deploy_approval'],
        $fields['planio_status'],
        mapPlanioStatus((string)$fields['planio_status']),
    ]);
}
```

- [ ] **Step 6: Remove the moved code from the route file**

In `src/api/routes/planio.php`:

1. Change line 9 from `require_once __DIR__ . '/../planio_mapping.php';` to `require_once __DIR__ . '/../planio_sync.php';`
2. Delete lines 33-100 — the `PLANIO_TASK_COLUMNS` constant and both functions, including their comment blocks. `planioService()` at lines 11-22 and all four route closures stay exactly as they are.

- [ ] **Step 7: Run the writer test**

```bash
./dev test --filter PlanioWriterTest
```

Expected: PASS — 8 tests.

- [ ] **Step 8: Confirm the app still boots and the move changed nothing**

```bash
./dev test
curl -s http://localhost:8980/api/tasks | head -c 200
```

Expected: full suite green (30 tests), and the tasks endpoint returns `{"success":true,"data":[...]}`. A PHP fatal about a redeclared function or an undefined constant means Step 6 left a duplicate behind.

- [ ] **Step 9: Commit**

```bash
git add src/api/planio_sync.php src/api/services/PlanioClient.php \
        src/api/services/PlanioService.php src/api/routes/planio.php \
        src/api/tests/Integration/PlanioWriterTest.php
git commit -m "refactor: move Plan.io writers into planio_sync.php behind PlanioClient

Pure move — the writers, their comments, and PLANIO_TASK_COLUMNS are unchanged.
They now live outside the route closure and take a PDO explicitly, which is what
lets PlanioWriterTest drive them against a real schema. The parity test derives
the columns it checks from taskFieldsFromIssue()'s own key set, so a field added
to the mapping and skipped by the writer fails instead of stranding data."
```

---

### Task 4: Extract and test the sync orchestration

Moves the sync loop, the drop-out reconcile pass, and the import flow out of the route closures. This is where the two most expensive recorded bugs live — the reconcile predicate and the two-path column parity.

**Files:**
- Create: `src/api/tests/Support/FakePlanioClient.php`
- Create: `src/api/tests/Support/Issue.php`
- Modify: `src/api/planio_sync.php` (append two functions)
- Modify: `src/api/routes/planio.php` (both closures become thin)
- Test: `src/api/tests/Integration/PlanioSyncTest.php`

**Interfaces:**
- Consumes: `PLANIO_TASK_COLUMNS`, `updateTaskFromIssue()`, `insertTaskFromIssue()`, `App\services\PlanioClient` from Task 3. `Tests\DatabaseTestCase` from Task 1.
- Produces:
  - `syncFromPlanio(\PDO $db, \App\services\PlanioClient $client): array` returning `['imported' => int, 'updated' => int, 'total' => int]`.
  - `importIssue(\PDO $db, \App\services\PlanioClient $client, int $planioId): array` returning `['task' => array, 'created' => bool]`.
  - `Tests\Support\FakePlanioClient` — constructor `(array $payload = [], array $fetchable = [])`, public `array $fetched`.
  - `Tests\Support\Issue::make(int $id, string $planioStatus, array $overrides = []): array`.

- [ ] **Step 1: Create the fake client**

Create `src/api/tests/Support/FakePlanioClient.php`. The two-set constructor is the point: an issue can be individually fetchable while absent from the payload, and that gap is exactly what the reconcile pass exists to close.

```php
<?php
declare(strict_types=1);

namespace Tests\Support;

use App\services\PlanioClient;
use RuntimeException;

// Canned Plan.io.
//
// $payload is what syncIssues() returns — the assigned-to-me-and-open set.
// $fetchable is every issue an individual fetchIssue() can see, keyed by id, and
// is deliberately a different set: an issue resolved upstream or handed to someone
// else disappears from the payload while remaining perfectly fetchable. Reproducing
// that gap is the only way to exercise the drop-out reconcile pass.
final class FakePlanioClient implements PlanioClient
{
    /** @var list<int> ids passed to fetchIssue(), in call order */
    public array $fetched = [];

    /**
     * @param list<array>       $payload
     * @param array<int, array> $fetchable keyed by issue id
     */
    public function __construct(
        private array $payload = [],
        private array $fetchable = [],
    ) {}

    public function status(): array
    {
        return ['login' => 'tester'];
    }

    public function fetchIssue(int $id): array
    {
        $this->fetched[] = $id;

        if (!isset($this->fetchable[$id])) {
            // Matches what PlanioService throws for a deleted or inaccessible issue.
            throw new RuntimeException("Plan.io API error 404 for /issues/$id.json");
        }

        return $this->fetchable[$id];
    }

    public function syncIssues(): array
    {
        return $this->payload;
    }
}
```

- [ ] **Step 2: Create the issue fixture builder**

Create `src/api/tests/Support/Issue.php`:

```php
<?php
declare(strict_types=1);

namespace Tests\Support;

// Builds Plan.io issue payloads in the shape the REST API returns them, so tests
// state only the fields they care about.
final class Issue
{
    public static function make(int $id, string $planioStatus, array $overrides = []): array
    {
        return array_merge([
            'id'          => $id,
            'subject'     => "Issue $id",
            'project'     => ['name' => 'Enterprise: Stallion'],
            'assigned_to' => ['name' => 'Frank Wallen'],
            'author'      => ['name' => 'Misun Gweon'],
            'due_date'    => null,
            'status'      => ['name' => $planioStatus],
        ], $overrides);
    }

    /** Keys a list of issues by id, for FakePlanioClient's $fetchable argument. */
    public static function fetchable(array ...$issues): array
    {
        return array_column($issues, null, 'id');
    }
}
```

- [ ] **Step 3: Write the failing sync test**

Create `src/api/tests/Integration/PlanioSyncTest.php`:

```php
<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\DatabaseTestCase;
use Tests\Support\FakePlanioClient;
use Tests\Support\Issue;

require_once __DIR__ . '/../../planio_sync.php';

final class PlanioSyncTest extends DatabaseTestCase
{
    public function test_an_unseen_issue_is_inserted_as_a_new_task(): void
    {
        $client = new FakePlanioClient([Issue::make(15497, 'In Progress')]);

        $result = \syncFromPlanio($this->db, $client);

        self::assertSame(['imported' => 1, 'updated' => 0, 'total' => 1], $result);

        $task = $this->db->query('SELECT * FROM tasks')->fetch();
        self::assertSame('RM15497 - Issue 15497', $task['title']);
        self::assertSame('in_progress', $task['status']);
        self::assertSame('In Progress', $task['planio_status']);
        self::assertSame('Misun Gweon', $task['requester']);
    }

    public function test_a_known_issue_is_refreshed_not_duplicated(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15497,
            'title'           => 'RM15497 - stale subject',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        \syncFromPlanio($this->db, new FakePlanioClient([Issue::make(15497, 'In Progress')]));

        self::assertSame(1, (int)$this->db->query('SELECT COUNT(*) FROM tasks')->fetchColumn());
        self::assertSame('RM15497 - Issue 15497', $this->task($id)['title']);
    }

    // lessons.md 2026-07-30. The reconcile query used to enumerate the statuses it
    // should re-check and omitted on_hold, so a parked task resolved upstream never
    // left On Hold — silently, forever.
    public function test_reconcile_moves_a_parked_task_resolved_upstream_to_done(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15397,
            'status'          => 'on_hold',
            'planio_status'   => 'On hold',
        ]);

        // Resolved is a *closed* status, so the issue is absent from the payload
        // entirely — but still individually fetchable.
        $client = new FakePlanioClient([], Issue::fetchable(Issue::make(15397, 'Resolved')));

        \syncFromPlanio($this->db, $client);

        self::assertSame([15397], $client->fetched, 'the parked task was never re-checked');
        self::assertSame('done', $this->task($id)['status']);
    }

    // lessons.md 2026-08-06. The drop-out path kept its own, shorter column list, so
    // a task assigned away from the developer held a stale title and assignee for as
    // long as it stayed away (RM15416 showed a subject Plan.io had changed weeks
    // earlier).
    public function test_reconcile_refreshes_title_and_assignee_not_only_status(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15416,
            'title'           => 'RM15416 - the subject from weeks ago',
            'assignee'        => 'Frank Wallen',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        // Handed to someone else, so it left the assigned-to-me payload.
        $issue = Issue::make(15416, 'In Progress', [
            'subject'     => 'the subject Plan.io actually has',
            'assigned_to' => ['name' => 'Someone Else'],
        ]);

        \syncFromPlanio($this->db, new FakePlanioClient([], Issue::fetchable($issue)));

        $task = $this->task($id);
        self::assertSame('RM15416 - the subject Plan.io actually has', $task['title']);
        self::assertSame('Someone Else', $task['assignee']);
    }

    // The generalisation of the on_hold bug: the predicate must cover every state
    // except the terminal one. The status list is read from the schema rather than
    // hard-coded, because an enumerated list in the test would rot exactly the way
    // the one in the query did.
    public function test_reconcile_re_checks_a_task_in_every_non_done_status(): void
    {
        $statuses = $this->nonDoneStatuses();
        self::assertNotEmpty($statuses);

        $issues = [];
        foreach ($statuses as $i => $status) {
            $planioId = 20000 + $i;
            $this->makeTask([
                'planio_issue_id' => $planioId,
                'status'          => $status,
                'planio_status'   => 'In Progress',
            ]);
            $issues[] = Issue::make($planioId, 'In Progress');
        }

        $client = new FakePlanioClient([], Issue::fetchable(...$issues));

        \syncFromPlanio($this->db, $client);

        foreach ($statuses as $i => $status) {
            self::assertContains(
                20000 + $i,
                $client->fetched,
                "a task in '$status' was never re-checked — the reconcile predicate is too narrow",
            );
        }
    }

    public function test_reconcile_leaves_done_tasks_alone(): void
    {
        $this->makeTask(['planio_issue_id' => 900, 'status' => 'done', 'planio_status' => 'Closed']);

        $client = new FakePlanioClient([], Issue::fetchable(Issue::make(900, 'Closed')));

        \syncFromPlanio($this->db, $client);

        self::assertNotContains(900, $client->fetched);
    }

    public function test_sync_never_touches_a_task_without_a_planio_issue_id(): void
    {
        $id = $this->makeTask(['title' => 'A hand-made local task', 'status' => 'in_progress']);

        $client = new FakePlanioClient();

        \syncFromPlanio($this->db, $client);

        self::assertSame([], $client->fetched);
        self::assertSame('A hand-made local task', $this->task($id)['title']);
        self::assertSame('in_progress', $this->task($id)['status']);
    }

    public function test_an_issue_that_cannot_be_fetched_leaves_local_state_untouched(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 404,
            'title'           => 'RM404 - deleted upstream',
            'status'          => 'awaiting_feedback',
            'planio_status'   => 'Feedback',
        ]);
        $before = $this->task($id);

        // 404 is fetchable by nobody, so fetchIssue throws and the pass moves on.
        \syncFromPlanio($this->db, new FakePlanioClient([], []));

        self::assertSame($before, $this->task($id));
    }

    public function test_sync_never_deletes_a_task(): void
    {
        $this->makeTask(['planio_issue_id' => 700, 'status' => 'in_progress', 'planio_status' => 'In Progress']);
        $this->makeTask(['title' => 'local only']);

        \syncFromPlanio($this->db, new FakePlanioClient([], Issue::fetchable(Issue::make(700, 'Closed'))));

        self::assertSame(2, (int)$this->db->query('SELECT COUNT(*) FROM tasks')->fetchColumn());
    }

    // The hand-back rule through the whole path, including the part that stops it
    // re-firing: the new Plan.io status must be recorded, or the next sync sees
    // "was Feedback, now In Progress" all over again.
    public function test_a_hand_back_moves_the_task_and_records_the_new_planio_status(): void
    {
        $id = $this->makeTask([
            'planio_issue_id' => 15497,
            'status'          => 'awaiting_feedback',
            'planio_status'   => 'Feedback',
        ]);

        \syncFromPlanio($this->db, new FakePlanioClient([Issue::make(15497, 'In Progress')]));

        $task = $this->task($id);
        self::assertSame('feedback_received', $task['status']);
        self::assertSame('In Progress', $task['planio_status']);
    }

    // Pins the existing asymmetry rather than endorsing it: the main loop counts
    // every known issue it touches, the reconcile pass counts only real status
    // changes. Preserved by the extraction; recorded here so it is deliberate.
    public function test_update_counts_follow_the_existing_asymmetry(): void
    {
        // Main loop: nothing actually changes, still counted.
        $this->makeTask([
            'planio_issue_id' => 100,
            'title'           => 'RM100 - Issue 100',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        $result = \syncFromPlanio($this->db, new FakePlanioClient([Issue::make(100, 'In Progress')]));
        self::assertSame(['imported' => 0, 'updated' => 1, 'total' => 1], $result);

        $this->truncateAll();

        // Reconcile pass: same no-op, not counted.
        $this->makeTask([
            'planio_issue_id' => 200,
            'title'           => 'RM200 - Issue 200',
            'status'          => 'in_progress',
            'planio_status'   => 'In Progress',
        ]);

        $result = \syncFromPlanio(
            $this->db,
            new FakePlanioClient([], Issue::fetchable(Issue::make(200, 'In Progress'))),
        );
        self::assertSame(['imported' => 0, 'updated' => 0, 'total' => 0], $result);
    }

    public function test_import_inserts_an_unseen_issue_and_reports_it_as_created(): void
    {
        $result = \importIssue(
            $this->db,
            new FakePlanioClient([], Issue::fetchable(Issue::make(15497, 'Feedback'))),
            15497,
        );

        self::assertTrue($result['created']);
        self::assertSame('RM15497 - Issue 15497', $result['task']['title']);
        self::assertSame('awaiting_feedback', $result['task']['status']);
    }

    // Asking for an RM by number is an explicit request to see it on the board, so
    // import re-surfaces it even when nothing about the issue changed.
    public function test_import_re_enables_tracking_on_an_existing_task(): void
    {
        $this->makeTask([
            'planio_issue_id'  => 15497,
            'title'            => 'RM15497 - Issue 15497',
            'status'           => 'in_progress',
            'planio_status'    => 'In Progress',
            'tracking_enabled' => 0,
        ]);

        $result = \importIssue(
            $this->db,
            new FakePlanioClient([], Issue::fetchable(Issue::make(15497, 'In Progress'))),
            15497,
        );

        self::assertFalse($result['created']);
        self::assertSame(1, (int)$result['task']['tracking_enabled']);
    }

    // Reads the enum straight out of the schema so a status added later is covered
    // without editing this test.
    private function nonDoneStatuses(): array
    {
        $type = (string)$this->db->query("SHOW COLUMNS FROM tasks LIKE 'status'")->fetch()['Type'];
        preg_match_all("/'([^']+)'/", $type, $matches);

        return array_values(array_diff($matches[1], ['done']));
    }
}
```

- [ ] **Step 4: Run it and confirm it fails for the right reason**

```bash
./dev test --filter PlanioSyncTest
```

Expected: every test errors with `Call to undefined function syncFromPlanio()` (and `importIssue()`). Not assertion failures — the functions do not exist yet.

- [ ] **Step 5: Append the orchestration to planio_sync.php**

Add this to `src/api/planio_sync.php` immediately before the existing `require_once` line:

```php
use App\services\PlanioClient;
```

Then append these two functions to the end of the file. Both are moved from the route closures in `routes/planio.php` with `$planio` renamed to `$client`; the comment blocks come with them because they record why the predicate is written the way it is:

```php
// Refreshes every tracked task from Plan.io. Returns the counts the sync endpoint
// reports.
//
// The `updated` count is deliberately asymmetric and is preserved from the original
// route: the main loop counts every known issue it touches, the reconcile pass only
// counts a task whose status actually moved.
function syncFromPlanio(\PDO $db, PlanioClient $client): array
{
    $issues  = $client->syncIssues();
    $new     = 0;
    $updated = 0;

    foreach ($issues as $issue) {
        $existing = $db->prepare('SELECT ' . PLANIO_TASK_COLUMNS . ' FROM tasks WHERE planio_issue_id = ?');
        $existing->execute([(int)$issue['id']]);
        $row = $existing->fetch(\PDO::FETCH_ASSOC);

        if ($row) {
            // title/project/assignee/due_date/deploy_approval always track
            // Plan.io. status is developer-owned once past 'new' (see
            // resolvePlanioStatus), except: a resolved/closed ticket forces
            // 'done', a deploy approval nudges in-flight tasks →
            // feedback_received, and an RM moving out of "Feedback" upstream is
            // a hand-back → feedback_received.
            updateTaskFromIssue($db, $row, $issue);
            $updated++;
        } else {
            insertTaskFromIssue($db, $issue);
            $new++;
        }
    }

    // Reconcile tasks that dropped out of the open-issue set. The sync query is
    // restricted to issues open *and* assigned to us, so a ticket that was
    // resolved upstream or handed to someone else never appears above — it just
    // goes missing. Re-fetch every not-yet-done tracked task that wasn't in this
    // sync and refresh it exactly as the main loop would.
    //
    // These tasks go through the same updateTaskFromIssue() as everything else.
    // This pass used to write a hand-picked subset of columns, which is why a
    // task assigned away kept a stale assignee and title for as long as it
    // stayed away — the RM most likely to be edited by someone else was the one
    // we refreshed least.
    //
    // The predicate is every queue except 'done' rather than an explicit status
    // list: an omitted queue silently strands tasks forever (on_hold used to be
    // missing here, so a parked ticket resolved upstream never left On Hold),
    // and any column added later is covered automatically.
    $syncedIds  = array_map('intval', array_column($issues, 'id'));
    $unfinished = $db->query(
        'SELECT ' . PLANIO_TASK_COLUMNS . " FROM tasks
         WHERE planio_issue_id IS NOT NULL
           AND status <> 'done'"
    )->fetchAll(\PDO::FETCH_ASSOC);

    foreach ($unfinished as $task) {
        $pid = (int)$task['planio_issue_id'];
        if (in_array($pid, $syncedIds, true)) {
            continue; // already handled in the loop above
        }
        try {
            $issue = $client->fetchIssue($pid);
        } catch (\Throwable $e) {
            continue; // deleted or inaccessible upstream — leave local state alone
        }

        if (updateTaskFromIssue($db, $task, $issue) !== $task['status']) {
            $updated++;
        }
    }

    return ['imported' => $new, 'updated' => $updated, 'total' => count($issues)];
}

// Pulls one RM onto the board by number, inserting it or refreshing it in place.
// Always re-enables tracking: asking for an RM explicitly is a request to see it.
function importIssue(\PDO $db, PlanioClient $client, int $planioId): array
{
    $issue = $client->fetchIssue($planioId);

    $existing = $db->prepare('SELECT ' . PLANIO_TASK_COLUMNS . ' FROM tasks WHERE planio_issue_id = ?');
    $existing->execute([$planioId]);
    $row = $existing->fetch(\PDO::FETCH_ASSOC);

    $created = !$row;
    if ($row) {
        updateTaskFromIssue($db, $row, $issue, forceTracking: true);
    } else {
        insertTaskFromIssue($db, $issue);
    }

    $task = $db->prepare('SELECT * FROM tasks WHERE planio_issue_id = ?');
    $task->execute([$planioId]);

    return ['task' => $task->fetch(\PDO::FETCH_ASSOC), 'created' => $created];
}
```

- [ ] **Step 6: Thin out the route closures**

In `src/api/routes/planio.php`, replace the import and sync closures with these. The `rm_id` validation stays in the route — parsing and validating request input is route work, not sync work:

```php
$app->post('/api/planio/import', function (Request $request, Response $response): Response {
    try {
        $body     = (array)$request->getParsedBody();
        $planioId = (int)($body['rm_id'] ?? 0);
        if ($planioId <= 0) {
            return json($response, null, false, 'Invalid RM ID', 400);
        }

        return json($response, importIssue(Database::get(), planioService(), $planioId));
    } catch (\Throwable $e) {
        return json($response, null, false, $e->getMessage(), 400);
    }
});

$app->get('/api/planio/sync', function (Request $request, Response $response): Response {
    try {
        return json($response, syncFromPlanio(Database::get(), planioService()));
    } catch (\Throwable $e) {
        return json($response, null, false, $e->getMessage(), 400);
    }
});
```

`planioService()` and the `/api/planio/status` closure are unchanged. The `use App\services\PlanioService;` import at the top stays — `planioService()` still constructs one.

- [ ] **Step 7: Run the sync test**

```bash
./dev test --filter PlanioSyncTest
```

Expected: PASS — 13 tests.

- [ ] **Step 8: Run the whole suite and check the app**

```bash
./dev test
curl -s http://localhost:8980/api/tasks | head -c 120
```

Expected: full suite green (43 tests), tasks endpoint still returns its envelope.

- [ ] **Step 9: Commit**

```bash
git add src/api/planio_sync.php src/api/routes/planio.php src/api/tests
git commit -m "refactor: move sync orchestration into planio_sync.php, with tests

Pure move of the sync loop, the drop-out reconcile pass, and the import flow out
of the route closures, now driven by a PlanioClient so tests can feed canned
payloads. Covers the two bugs the closures hid: the reconcile predicate (asserted
across every non-done status, read from the schema rather than hard-coded) and
the drop-out path refreshing title/assignee rather than status alone."
```

---

### Task 5: Extract and test the send-feedback invariant

`CLAUDE.md` calls this the critical invariant: every transition into `awaiting_feedback` must increment `feedback_rounds`, set `last_sent_at`, and insert a `feedback_log` row. Right now that lives in a route closure where nothing can assert it.

**Files:**
- Create: `src/api/feedback_actions.php`
- Modify: `src/api/routes/feedback.php` (whole file)
- Test: `src/api/tests/Integration/FeedbackTest.php`

**Interfaces:**
- Consumes: `Tests\DatabaseTestCase` from Task 1.
- Produces: `sendForFeedback(\PDO $db, int $id, ?string $handedTo, ?string $note): ?array`, `markFeedbackReceived(\PDO $db, int $id): ?array`, `taskById(\PDO $db, int $id): ?array`. All three return `null` for a task that does not exist.

- [ ] **Step 1: Write the failing feedback test**

Create `src/api/tests/Integration/FeedbackTest.php`:

```php
<?php
declare(strict_types=1);

namespace Tests\Integration;

use Tests\DatabaseTestCase;

require_once __DIR__ . '/../../feedback_actions.php';

final class FeedbackTest extends DatabaseTestCase
{
    private function logFor(int $taskId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM feedback_log WHERE task_id = ? ORDER BY id ASC');
        $stmt->execute([$taskId]);

        return $stmt->fetchAll();
    }

    // THE invariant (CLAUDE.md): one call, three side effects, asserted together.
    // They live in one function so they cannot drift apart — this is the test that
    // proves they haven't.
    public function test_sending_for_feedback_produces_all_three_side_effects(): void
    {
        $id = $this->makeTask(['status' => 'in_progress']);

        $task = \sendForFeedback($this->db, $id, 'Misun Gweon', 'Waiting on plate format confirmation');

        self::assertIsArray($task);
        self::assertSame('awaiting_feedback', $task['status']);
        self::assertSame(1, (int)$task['feedback_rounds']);
        self::assertNotNull($task['last_sent_at']);
        self::assertCount(1, $this->logFor($id));
    }

    public function test_a_second_round_increments_the_counter_and_adds_a_second_log_row(): void
    {
        $id = $this->makeTask(['status' => 'in_progress']);

        \sendForFeedback($this->db, $id, 'Misun Gweon', 'first ask');
        \markFeedbackReceived($this->db, $id);
        $task = \sendForFeedback($this->db, $id, 'Misun Gweon', 'second ask');

        self::assertSame(2, (int)$task['feedback_rounds']);
        self::assertCount(2, $this->logFor($id));
    }

    public function test_the_note_and_recipient_are_persisted(): void
    {
        $id = $this->makeTask(['status' => 'in_progress']);

        \sendForFeedback($this->db, $id, 'Misun Gweon', 'Waiting on plate format confirmation');

        $entry = $this->logFor($id)[0];
        self::assertSame('Misun Gweon', $entry['handed_to']);
        self::assertSame('Waiting on plate format confirmation', $entry['note']);
    }

    // The UI sends an empty string when the field is left blank; that means "nobody
    // recorded", not a person named ''.
    public function test_an_empty_recipient_is_stored_as_null(): void
    {
        $id = $this->makeTask(['status' => 'in_progress']);

        \sendForFeedback($this->db, $id, '', null);

        self::assertNull($this->logFor($id)[0]['handed_to']);
    }

    public function test_sending_for_feedback_on_a_missing_task_writes_nothing(): void
    {
        $result = \sendForFeedback($this->db, 99999, 'Someone', 'a note');

        self::assertNull($result);
        self::assertSame(0, (int)$this->db->query('SELECT COUNT(*) FROM feedback_log')->fetchColumn());
    }

    // Coming back from awaiting_feedback is not a new round: it must not touch the
    // counter, the clock, or the log, or the days-blocked tracking becomes fiction.
    public function test_marking_feedback_received_touches_only_the_status(): void
    {
        $id = $this->makeTask(['status' => 'in_progress']);
        \sendForFeedback($this->db, $id, 'Misun Gweon', 'first ask');
        $sent = $this->task($id);

        $task = \markFeedbackReceived($this->db, $id);

        self::assertSame('feedback_received', $task['status']);
        self::assertSame(1, (int)$task['feedback_rounds']);
        self::assertSame($sent['last_sent_at'], $task['last_sent_at']);
        self::assertCount(1, $this->logFor($id));
    }

    public function test_marking_feedback_received_on_a_missing_task_returns_null(): void
    {
        self::assertNull(\markFeedbackReceived($this->db, 99999));
    }
}
```

- [ ] **Step 2: Run it and confirm it fails for the right reason**

```bash
./dev test --filter FeedbackTest
```

Expected: fatal error, `Failed to open stream` for `feedback_actions.php`. The file does not exist yet.

- [ ] **Step 3: Create feedback_actions.php**

Create `src/api/feedback_actions.php`. The transaction and both SQL statements are moved verbatim from `routes/feedback.php`. The one thing that moves *into* the function is the empty-string coercion for `$handedTo`, which was previously inline in the route where no test could reach it:

```php
<?php
declare(strict_types=1);

// The feedback loop's two transitions, outside the route closures and taking a PDO
// explicitly so the invariant below can be asserted directly.
//
// Entering awaiting_feedback has three side effects that must never drift apart:
// the round counter, the last_sent_at clock, and the feedback_log row. They are what
// power the "days blocked" and round-count UI. One function, one transaction —
// no caller can perform two of the three.

function sendForFeedback(\PDO $db, int $id, ?string $handedTo, ?string $note): ?array
{
    if (taskById($db, $id) === null) {
        return null;
    }

    // The UI posts an empty string for a blank recipient; that is "nobody recorded".
    $handedTo = ($handedTo ?? '') !== '' ? $handedTo : null;

    $db->beginTransaction();
    $db->prepare(
        "UPDATE tasks SET status = 'awaiting_feedback',
                          feedback_rounds = feedback_rounds + 1,
                          last_sent_at = NOW()
         WHERE id = ?"
    )->execute([$id]);
    $db->prepare('INSERT INTO feedback_log (task_id, handed_to, note) VALUES (?, ?, ?)')
       ->execute([$id, $handedTo, $note]);
    $db->commit();

    return taskById($db, $id);
}

// Coming back from awaiting_feedback is not a new round: it must leave
// feedback_rounds, last_sent_at, and the log alone.
function markFeedbackReceived(\PDO $db, int $id): ?array
{
    if (taskById($db, $id) === null) {
        return null;
    }

    $db->prepare("UPDATE tasks SET status = 'feedback_received' WHERE id = ?")->execute([$id]);

    return taskById($db, $id);
}

function taskById(\PDO $db, int $id): ?array
{
    $stmt = $db->prepare('SELECT * FROM tasks WHERE id = ?');
    $stmt->execute([$id]);

    return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
}
```

- [ ] **Step 4: Thin out the feedback routes**

Replace the whole body of `src/api/routes/feedback.php` with:

```php
<?php
declare(strict_types=1);

use App\db\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

require_once __DIR__ . '/../feedback_actions.php';

$app->post('/api/tasks/{id}/send-feedback', function (Request $request, Response $response, array $args): Response {
    $body = (array)$request->getParsedBody();

    $task = sendForFeedback(
        Database::get(),
        (int)$args['id'],
        $body['handed_to'] ?? null,
        $body['note'] ?? null,
    );

    return $task === null
        ? json($response, null, false, 'Task not found', 404)
        : json($response, $task);
});

$app->post('/api/tasks/{id}/got-feedback', function (Request $request, Response $response, array $args): Response {
    $task = markFeedbackReceived(Database::get(), (int)$args['id']);

    return $task === null
        ? json($response, null, false, 'Task not found', 404)
        : json($response, $task);
});
```

- [ ] **Step 5: Run the feedback test**

```bash
./dev test --filter FeedbackTest
```

Expected: PASS — 7 tests.

- [ ] **Step 6: Exercise both endpoints against the live app**

The routes changed shape, so check them for real. Create a throwaway task, send it for feedback, bring it back, then delete it:

```bash
TASK=$(curl -s -X POST http://localhost:8980/api/tasks \
  -H 'Content-Type: application/json' \
  -d '{"title":"TEMP route smoke test"}' | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
echo "task=$TASK"
curl -s -X POST "http://localhost:8980/api/tasks/$TASK/send-feedback" \
  -H 'Content-Type: application/json' -d '{"handed_to":"","note":"smoke"}'
echo
curl -s -X POST "http://localhost:8980/api/tasks/$TASK/got-feedback"
echo
curl -s -X POST http://localhost:8980/api/tasks/99999/send-feedback \
  -H 'Content-Type: application/json' -d '{}'
echo
curl -s -X DELETE "http://localhost:8980/api/tasks/$TASK"
```

Expected: send-feedback returns `"status":"awaiting_feedback"`, `"feedback_rounds":1`, a non-null `last_sent_at`; got-feedback returns `"status":"feedback_received"`; the missing id returns `{"success":false,"error":"Task not found"}`; the delete returns `{"success":true,"data":null}`. Confirm the temp task is gone from the board at http://localhost:8980.

- [ ] **Step 7: Run the whole suite**

```bash
./dev test
```

Expected: `OK (50 tests, ...)`.

- [ ] **Step 8: Commit**

```bash
git add src/api/feedback_actions.php src/api/routes/feedback.php \
        src/api/tests/Integration/FeedbackTest.php
git commit -m "refactor: extract the feedback transitions, and test the invariant

Entering awaiting_feedback must bump feedback_rounds, set last_sent_at, and write
a feedback_log row. All three are now asserted from a single call, and
markFeedbackReceived is pinned as touching only the status — otherwise the
days-blocked and round-count UI is reporting fiction."
```

---

### Task 6: Verify against production data and document the suite

The suite is green, but green tests over moved code prove only that the tests match the code as moved. This task proves the move itself was behaviour-preserving against real Plan.io data, and leaves the docs true.

**Files:**
- Modify: `README.md` (project layout block at `:195-215`, the mapping paragraph at `:217-224`, and the `./dev` helper list at `:85-87`)
- Modify: `CLAUDE.md:28` (test framework claim), `CLAUDE.md:37-39` (backend file list)
- No production code changes.

**Interfaces:**
- Consumes: everything from Tasks 1-5.
- Produces: nothing.

- [ ] **Step 1: Snapshot the live board before syncing**

`lessons.md` 2026-07-30: the board drifts on its own while you work, so the snapshot must be taken immediately before the action, not minutes earlier.

```bash
docker exec devtracker_mysql mysql -u devtracker -pdevtracker devtracker -B -e \
  "SELECT id, planio_issue_id, status, planio_status, tracking_enabled, assignee, title
   FROM tasks ORDER BY id" > /tmp/before.tsv
wc -l /tmp/before.tsv
```

- [ ] **Step 2: Run a real sync and snapshot again**

```bash
curl -s http://localhost:8980/api/planio/sync; echo
docker exec devtracker_mysql mysql -u devtracker -pdevtracker devtracker -B -e \
  "SELECT id, planio_issue_id, status, planio_status, tracking_enabled, assignee, title
   FROM tasks ORDER BY id" > /tmp/after.tsv
diff /tmp/before.tsv /tmp/after.tsv || true
```

Expected: the endpoint returns `{"success":true,"data":{"imported":N,"updated":N,"total":N}}` — no error envelope, which is what a broken `planioService()` wiring or a missing `require` would produce.

The diff is where judgement is required. An empty diff is the clean result. Any changed row must be verified against Plan.io itself before you accept it — per `lessons.md` 2026-08-06, three of four rows being right is what a plausible-but-wrong change looks like. If rows changed, check each one's real Plan.io status and confirm the new local status is what the documented rules produce. Do not proceed until every changed row is explained.

- [ ] **Step 3: Confirm the suite actually catches a regression**

The suite's whole purpose is holding the column-parity property. Prove it does by breaking it deliberately. In `src/api/planio_sync.php`, temporarily remove `assignee = ?,` from the `UPDATE` in `updateTaskFromIssue()` and its matching `$fields['assignee'],` binding, then:

```bash
./dev test --filter "PlanioWriterTest|PlanioSyncTest"
```

Expected: FAIL — `test_update_refreshes_every_column_the_mapping_tracks` reports `column 'assignee' was not refreshed`, and `test_reconcile_refreshes_title_and_assignee_not_only_status` fails too. Then revert:

```bash
git checkout src/api/planio_sync.php
./dev test
```

Expected: green again. If removing that column had left the suite green, the suite does not do its job and this task is not finished.

- [ ] **Step 4: Update the README's `./dev` helper list**

In `README.md`, after the `migrate:create` line (`:87`), add:

```
./dev test             Run the PHPUnit suite (e.g. ./dev test --filter PlanioSync)
```

- [ ] **Step 5: Update the README's project layout**

Replace the `src/api/` portion of the layout block (`README.md:204-213`) with:

```
└── api/                    # Slim app — sits OUTSIDE the document root
    ├── public/index.php    # Slim bootstrap + route wiring
    ├── routes/             # tasks.php, feedback.php, planio.php, settings.php
    ├── planio_mapping.php   # pure Plan.io ⇄ local field + status rules (no DB/HTTP)
    ├── planio_sync.php      # Plan.io → local write paths + sync/import orchestration
    ├── feedback_actions.php # the awaiting_feedback ⇄ feedback_received transitions
    ├── services/            # PlanioClient.php (interface), PlanioService.php (REST client)
    ├── db/Database.php      # PDO singleton
    ├── migrations/          # Phoenix migrations
    ├── tests/               # PHPUnit: Unit/ (no DB), Integration/ (devtracker_test), Support/
    ├── phpunit.xml
    └── composer.json
```

- [ ] **Step 6: Replace the README paragraph that pointed at the deleted script**

Replace `README.md:217-228` — the paragraph ending in the `docker compose exec` command plus the "Sync has two write paths" paragraph — with:

````markdown
The Plan.io mapping rules — which columns a task takes from an issue, and how a Plan.io status
resolves against your local one — live in `planio_mapping.php` rather than in the route, so they can
be exercised without booting Slim or touching MySQL.

Sync has two write paths (issues in the payload, and tracked tasks that dropped out of it) plus
manual import. All three refresh a task through the same `updateTaskFromIssue()` in
`planio_sync.php` — keep it that way. Each time those paths kept their own column list, the narrower
one silently stranded data.

## Tests

```bash
./dev test                        # everything
./dev test --testsuite unit       # pure mapping rules, no database
./dev test --filter PlanioSync    # one class
```

`./dev test` creates `devtracker_test` in the MySQL container if needed, migrates it with the
project's own Phoenix migrations, and runs PHPUnit. Dev dependencies live in the `devtracker_vendor`
volume rather than the image, so run `./dev composer install` once first.

The suite deliberately covers the paths that have actually broken — the Plan.io status and field
rules, both sync write paths, the drop-out reconcile pass, and the invariant that entering
`awaiting_feedback` bumps `feedback_rounds`, sets `last_sent_at`, and writes a `feedback_log` row.
The HTTP layer, `PlanioService`'s curl code, and the frontend JS are not covered.

Integration tests share a MySQL server with your live board, so `tests/bootstrap.php` refuses to run
against any database whose name does not end in `_test`.
````

- [ ] **Step 7: Update CLAUDE.md**

Replace the last sentence of `CLAUDE.md:28` — `No test framework is specified in the spec.` — with:

```
Tests are PHPUnit 11 (`src/api/tests/`, run with `./dev test`); the integration suite runs against a `devtracker_test` schema built by the project's own Phoenix migrations.
```

And replace the backend file list at `CLAUDE.md:37-39` with:

```markdown
- `api/public/index.php` — Slim bootstrap + route wiring
- `api/routes/{tasks,feedback,planio,settings}.php` — route groups; thin, they resolve dependencies and delegate
- `api/planio_mapping.php` — pure Plan.io ⇄ local field/status rules, no DB or HTTP
- `api/planio_sync.php` — Plan.io write paths and sync/import orchestration; takes a `\PDO` and a `PlanioClient`
- `api/feedback_actions.php` — the `awaiting_feedback` ⇄ `feedback_received` transitions
- `api/services/PlanioClient.php` — interface sync depends on; `PlanioService.php` is the REST client, tests substitute a fake
```

- [ ] **Step 8: Final full run**

```bash
./dev test
git status
```

Expected: whole suite green; `git status` shows only `README.md` and `CLAUDE.md` modified (Step 3's temporary edit was reverted).

- [ ] **Step 9: Commit**

```bash
git add README.md CLAUDE.md
git commit -m "docs: document the test suite and the extracted backend modules

Also records why bootstrap.php guards on a _test database name: the integration
suite shares a MySQL server with the live board."
```

- [ ] **Step 10: Record the lesson**

`tasks/` is gitignored, so this is a working note, not a commit. Append to `tasks/lessons.md`:

```markdown
## 2026-08-06 — Untestable code is a design property, not a testing gap

**Context:** Four recorded bugs, all in the Plan.io sync write path, three in the same spot. The
reason that path kept breaking is that nothing could assert anything about it: the writers were free
functions declared inside a route closure, the Plan.io client was built inline from the settings
table, and the database came from a singleton reading env vars. Every bug was found in production
because that was the only place the code could run.

**Lesson:** "We should add tests" turned out to be three extractions and one interface. The tests
were the easy part. When a component has no seam for its dependencies, the absence of tests is a
consequence of the design, and no amount of test-writing discipline fixes it from the outside.

**How to apply:** When a bug lands in code you cannot write a failing test for, the first fix is the
seam, not the bug. Ask what the unit needs handed to it — a PDO, a client, a clock — and pass it in
rather than reaching for it. Then confirm the suite has teeth: break the property on purpose and
watch a test fail. A green suite over untested-by-construction code is worse than no suite, because
it reads as coverage.
```

---

## Self-Review

**Spec coverage:** every spec section maps to a task — decisions table → Global Constraints; coverage map → Tasks 2/3/4/5; the three extractions → Tasks 3/4/5; test database, safety guard, isolation → Task 1; layout → Tasks 1/4; all four test-case lists → Tasks 2/3/4/5; running → Task 1 Step 7; verification (live sync diff, guard abort) → Task 1 Step 9 and Task 6 Steps 1-3; out-of-scope → nothing added.

**Deviations from the spec, deliberate:**
- Spec §Refactoring keeps the `handed_to` empty-string coercion in the route while §Test Cases requires asserting it. The coercion moves into `sendForFeedback()` (Task 5, Step 3) so the assertion is reachable. Behaviour is identical.
- Spec §Verification orders extraction before tests; Tasks 3-5 write the failing test first, then extract, since the target signatures are known in advance. The live-sync verification the spec asks for still happens, in Task 6.
- `Integration/TestHarnessTest.php` and `Support/Issue.php` are additions to the spec's file list: the first is what proves the truncation and the `_test` guard work, the second keeps issue fixtures out of every test body.
