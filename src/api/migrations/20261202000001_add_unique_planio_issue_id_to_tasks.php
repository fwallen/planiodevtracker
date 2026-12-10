<?php
declare(strict_types=1);

use Phoenix\Migration\AbstractMigration;

final class AddUniquePlanioIssueIdToTasks extends AbstractMigration
{
    protected function up(): void
    {
        // One task per Plan.io issue. Sync and import both check-then-insert, so
        // with a background scheduler alongside the Sync/Import buttons two
        // writers can each see an issue as new. runPlanioSync() serialises syncs
        // with an advisory lock; this index is the guarantee that also covers
        // import. NULL (local-only tasks) stays unlimited under a UNIQUE index.
        $this->execute(
            'ALTER TABLE tasks ADD UNIQUE INDEX tasks_planio_issue_id_unique (planio_issue_id)'
        );
    }

    protected function down(): void
    {
        $this->execute('ALTER TABLE tasks DROP INDEX tasks_planio_issue_id_unique');
    }
}
