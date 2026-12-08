<?php

declare(strict_types=1);

namespace Kern\Operations\Tasks;

use LogicException;

/**
 * Every task this installation has: what each installed package declared while the application booted.
 *
 * A package that is not installed declares nothing, so its tasks do not exist here — not listed, not
 * scheduled, not runnable. Once the application has booted the registry is sealed
 * ({@see \Kern\Operations\OperationsServiceProvider}): from then on nothing — a request, a job, a
 * listener — can add a task, so the set an administrator chooses from is the set the code declared.
 */
final class TaskRegistry
{
    /** @var array<string, OperationTask> */
    private array $tasks = [];

    private bool $sealed = false;

    public function register(OperationTask ...$tasks): void
    {
        if ($this->sealed) {
            throw new LogicException('Tasks are declared while the application boots, from a service provider.');
        }

        foreach ($tasks as $task) {
            if (isset($this->tasks[$task->key])) {
                throw new LogicException("Task {$task->key} is declared twice.");
            }

            $this->tasks[$task->key] = $task;
        }
    }

    public function seal(): void
    {
        $this->sealed = true;
    }

    /**
     * In the order they were declared, which is the order the Tasks tab lists them in.
     *
     * @return list<OperationTask>
     */
    public function all(): array
    {
        return array_values($this->tasks);
    }

    public function find(string $key): ?OperationTask
    {
        return $this->tasks[$key] ?? null;
    }
}
