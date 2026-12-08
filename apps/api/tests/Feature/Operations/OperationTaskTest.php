<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Kern\Operations\Tasks\TaskArgument;
use Kern\Operations\Tasks\TaskRegistry;

it('names only commands this application actually registers', function (): void {
    // The declared tasks are the allowlist. One naming a command that does not exist would fail at run
    // time, on a queue worker, minutes after the operator clicked — with the failure surfacing as
    // a red row rather than as a refused request.
    $registered = array_keys(Artisan::all());

    foreach (app(TaskRegistry::class)->all() as $task) {
        expect($registered)->toContain($task->command);
    }
});

it('constrains every task argument — no free text reaches a command', function (): void {
    // The invariant is not "integers only" (an ingest needs a document type) but that every
    // argument is *bounded*: a numeric range, a closed set of values, or a calendar date.
    foreach (app(TaskRegistry::class)->all() as $task) {
        foreach ($task->arguments() as $argument) {
            expect([TaskArgument::TYPE_INTEGER, TaskArgument::TYPE_CHOICE, TaskArgument::TYPE_DATE])
                ->toContain($argument->type);

            if ($argument->type === TaskArgument::TYPE_INTEGER) {
                expect($argument->min)->toBeInt()
                    ->and($argument->max)->toBeInt()
                    ->and($argument->min ?? 0)->toBeLessThanOrEqual($argument->max ?? 0);
            }

            if ($argument->type === TaskArgument::TYPE_CHOICE) {
                expect($argument->options)->not->toBeEmpty();
            }
        }
    }
});

it('marks exactly the tasks that write nothing as read-only', function (): void {
    expect(declaredTask('audit.verify_chains')->readOnly)->toBeTrue()
        ->and(declaredTask('fx.import_daily')->readOnly)->toBeFalse()
        ->and(declaredTask('legislation.ingest')->readOnly)->toBeFalse()
        ->and(declaredTask('fx.backfill_year')->readOnly)->toBeFalse();
});
