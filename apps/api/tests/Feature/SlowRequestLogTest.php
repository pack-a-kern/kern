<?php

declare(strict_types=1);

namespace Tests\Feature\SlowRequestLogTest;

use App\Observability\RequestQueries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A slow request is logged with the database's share of its time, by its route's template — never its
 * address, which carries ids and a person's search words.
 */
uses(RefreshDatabase::class);

it('logs a request slower than the threshold by its route, with the queries it ran', function (): void {
    config(['logging.slow_requests.threshold_ms' => 1]);
    app(RequestQueries::class)->add(12.5);
    $log = Log::spy();

    $this->actingAs(ordinaryUser())->getJson('/api/v1/investments/instruments/' . Str::uuid7()->toString() . '/prices?days=1&q=private-words');

    $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $message === 'Slow request'
        && $context['route'] === 'api/v1/investments/instruments/{instrument}/prices'
        && $context['queries'] >= 1
        && $context['db_ms'] >= 12.5
        && ! str_contains((string) json_encode($context), 'private-words'));
});

it('logs nothing while the threshold is 0', function (): void {
    config(['logging.slow_requests.threshold_ms' => 0]);
    $log = Log::spy();

    $this->actingAs(ordinaryUser())->getJson('/api/v1/investments/instruments');

    $log->shouldNotHaveReceived('warning', static fn (string $message): bool => $message === 'Slow request');
});
