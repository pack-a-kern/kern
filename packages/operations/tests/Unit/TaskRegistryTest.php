<?php

declare(strict_types=1);

use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;

it('keeps the tasks in the order they were declared', function (): void {
    $registry = new TaskRegistry();
    $registry->register(new OperationTask(key: 'b.second', command: 'kern:b'), new OperationTask(key: 'a.first', command: 'kern:a'));

    expect(array_map(static fn (OperationTask $task): string => $task->key, $registry->all()))->toBe(['b.second', 'a.first'])
        ->and($registry->find('a.first')?->command)->toBe('kern:a')
        ->and($registry->find('c.unknown'))->toBeNull();
});

it('refuses a key declared twice, so one package cannot replace another\'s command', function (): void {
    $registry = new TaskRegistry();
    $registry->register(new OperationTask(key: 'audit.verify_chains', command: 'kern:audit:verify'));

    expect(fn () => $registry->register(new OperationTask(key: 'audit.verify_chains', command: 'kern:evil')))
        ->toThrow(LogicException::class)
        ->and($registry->find('audit.verify_chains')?->command)->toBe('kern:audit:verify');
});

it('refuses every declaration once sealed', function (): void {
    $registry = new TaskRegistry();
    $registry->seal();

    expect(fn () => $registry->register(new OperationTask(key: 'late.task', command: 'kern:late')))->toThrow(LogicException::class)
        ->and($registry->all())->toBe([]);
});
