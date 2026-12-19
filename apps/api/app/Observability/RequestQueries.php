<?php

declare(strict_types=1);

namespace App\Observability;

/**
 * The queries one request has run so far, and the time they took — what {@see \App\Http\Middleware\LogSlowRequests}
 * says beside a slow request's own time, so the log tells the database's share from everything else's.
 *
 * Scoped: one per request, or per job, never carried from one to the next.
 */
final class RequestQueries
{
    private int $count = 0;

    private float $milliseconds = 0.0;

    public function add(float $milliseconds): void
    {
        $this->count++;
        $this->milliseconds += $milliseconds;
    }

    public function count(): int
    {
        return $this->count;
    }

    public function milliseconds(): float
    {
        return $this->milliseconds;
    }
}
