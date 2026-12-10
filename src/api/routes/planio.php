<?php
declare(strict_types=1);

use App\db\Database;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

require_once __DIR__ . '/../planio_sync.php';

$app->get('/api/planio/status', function (Request $request, Response $response): Response {
    try {
        $user = planioService()->status();
        return json($response, $user);
    } catch (\Throwable $e) {
        return json($response, null, false, $e->getMessage(), 400);
    }
});

$app->post('/api/planio/import', function (Request $request, Response $response): Response {
    try {
        $body     = (array)$request->getParsedBody();
        $planioId = (int)($body['rm_id'] ?? 0);
        if ($planioId <= 0) {
            return json($response, null, false, 'Invalid RM ID', 400);
        }

        $db    = Database::get();
        $issue = planioService()->fetchIssue($planioId);

        $existing = $db->prepare('SELECT ' . PLANIO_TASK_COLUMNS . ' FROM tasks WHERE planio_issue_id = ?');
        $existing->execute([$planioId]);
        $row = $existing->fetch(\PDO::FETCH_ASSOC);

        $created = !$row;
        if ($row) {
            // A manual import is an explicit ask to bring this RM back onto the
            // board, so it always re-enables tracking — even if nothing else
            // about the RM changed.
            updateTaskFromIssue($db, $row, $issue, forceTracking: true);
        } else {
            insertTaskFromIssue($db, $issue);
        }

        $task = $db->prepare('SELECT * FROM tasks WHERE planio_issue_id = ?');
        $task->execute([$planioId]);
        return json($response, ['task' => $task->fetch(\PDO::FETCH_ASSOC), 'created' => $created]);
    } catch (\Throwable $e) {
        return json($response, null, false, $e->getMessage(), 400);
    }
});

$app->get('/api/planio/sync', function (Request $request, Response $response): Response {
    try {
        return json($response, runPlanioSync(Database::get(), planioService()));
    } catch (\Throwable $e) {
        return json($response, null, false, $e->getMessage(), 400);
    }
});
