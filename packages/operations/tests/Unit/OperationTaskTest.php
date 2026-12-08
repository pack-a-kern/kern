<?php

declare(strict_types=1);

use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskArgument;

/*
 * A declaration is the allowlist: what it names is executed by a queue worker. So it refuses anything that is
 * not plainly a task key and an artisan command's name — no option, no space, nothing a shell could read.
 */

it('accepts a key and an artisan command', function (): void {
    $task = new OperationTask(key: 'fx.import_daily', command: 'kern:fx:import-daily');

    expect($task->key)->toBe('fx.import_daily')
        ->and($task->isScheduled())->toBeFalse()
        ->and($task->arguments())->toBe([]);
});

it('refuses a key that is not <area>.<action> in lower case', function (string $key): void {
    expect(fn () => new OperationTask(key: $key, command: 'kern:x'))->toThrow(InvalidArgumentException::class);
})->with(['fx', 'FX.import', 'fx.import.daily', 'fx/import', '../fx.import', 'fx.import ', '']);

it('refuses a command that is not a bare artisan command name', function (string $command): void {
    expect(fn () => new OperationTask(key: 'x.y', command: $command))->toThrow(InvalidArgumentException::class);
})->with([
    'migrate:fresh --force',
    'kern:x; rm -rf /',
    'kern:x && id',
    'kern:x $(id)',
    '--env=production',
    'tinker',
    'Kern:X',
    '',
]);

it('describes its arguments only when asked, so a bound such as this year stays right', function (): void {
    $calls = 0;
    $task = new OperationTask(
        key: 'fx.backfill_year',
        command: 'kern:fx:backfill',
        arguments: static function () use (&$calls): array {
            $calls++;

            return [TaskArgument::integer('year', 'year', 2005, (int) date('Y'))];
        },
    );

    expect($calls)->toBe(0)
        ->and($task->arguments()[0]->max)->toBe((int) date('Y'))
        ->and($calls)->toBe(1);
});

it('is scheduled exactly when it names the config value holding its timing', function (): void {
    expect((new OperationTask(key: 'a.b', command: 'kern:a', schedule: 'pkg.schedule.a'))->isScheduled())->toBeTrue();
});

it('refuses a key longer than the columns that store it', function (): void {
    expect(fn () => new OperationTask(key: 'a.' . str_repeat('b', 63), command: 'kern:x'))->toThrow(InvalidArgumentException::class)
        ->and((new OperationTask(key: 'a.' . str_repeat('b', 62), command: 'kern:x'))->key)->toHaveLength(64);
});
