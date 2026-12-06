<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Kern\Companies\CompaniesServiceProvider;
use Kern\Companies\Config\CompaniesConfig;

/*
 * Booting reads none of the package's configuration, so a process that never touches the record — the
 * image build, the WebSocket server, both run with no or few variables — still starts. It is validated at
 * first use, and still fails there by name.
 */
it('boots without the configuration only a source needs, and fails by name when a source asks', function (): void {
    config(['companies.http.user_agent' => null]);
    $this->app->forgetInstance(CompaniesConfig::class);

    (new CompaniesServiceProvider($this->app))->boot();

    expect(fn () => app(CompaniesConfig::class))
        ->toThrow(InvalidArgumentException::class, 'COMPANIES_HTTP_USER_AGENT');
});

it('registers the daily task when the schedule is built, at the configured time', function (): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'companies:run'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('30 5 * * *');
});

it('registers no task when the schedule is disabled', function (): void {
    config(['companies.schedule.enabled' => false]);
    $this->app->forgetInstance(Kern\Companies\Config\ScheduleConfig::class);
    $this->app->forgetInstance(CompaniesConfig::class);

    $schedule = new Schedule();
    $this->app->instance(Schedule::class, $schedule);
    (new CompaniesServiceProvider($this->app))->boot();

    $events = collect(app(Schedule::class)->events())
        ->filter(static fn (Event $event): bool => str_contains((string) $event->command, 'companies:run'));

    expect($events)->toHaveCount(0);
});
