<?php

declare(strict_types=1);

/*
 * The 3 migrations merged on 2026-12-07 into one per table in its final state (`migrations/`). A database
 * where they all ran keeps its tables as they are and forgets these names (`Kern\Platform\Database\MergedMigrations`).
 */
return [
    '2026_09_09_500000_create_job_runs_table',
    '2026_09_09_500001_create_scheduled_tasks_table',
    '2026_09_13_100000_rename_job_runs_to_task_runs',
];
