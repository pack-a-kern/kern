<?php

declare(strict_types=1);

namespace Kern\Companies;

use Illuminate\Support\ServiceProvider;

/**
 * The public record of a Romanian company (ADR 0032): its tables, and — as the package grows — its
 * sources, its one scheduled task, its on-demand services and its read endpoints.
 *
 * The package depends on no concrete service: what it fetches with, stores raw responses in, dispatches
 * runners through and reads live standing by are interfaces, bound by whichever binding the installation
 * runs — the embedded one over `kern/legislation` and `kern/platform`, or the standalone one. This
 * provider wires only what the schema needs; the bindings register themselves.
 */
final class CompaniesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
    }
}
