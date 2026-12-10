<?php
declare(strict_types=1);

// Scheduled Plan.io sync. Run by the devtracker_scheduler container on a loop
// (see docker-compose.yml), or by hand: ./dev sync
//
// Does exactly what the board's Sync button does — both call runPlanioSync().
// Prints one log line per run; exits non-zero on failure.

use App\db\Database;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/../../..')->safeLoad();

require __DIR__ . '/../planio_sync.php';

$stamp = fn(): string => date('Y-m-d H:i:s');

try {
    $result = runPlanioSync(Database::get(), planioService());
    printf(
        "[%s] Plan.io sync: %d new, %d updated, %d open issues\n",
        $stamp(), $result['imported'], $result['updated'], $result['total']
    );
    exit(0);
} catch (\Throwable $e) {
    fprintf(STDERR, "[%s] Plan.io sync failed: %s\n", $stamp(), $e->getMessage());
    exit(1);
}
