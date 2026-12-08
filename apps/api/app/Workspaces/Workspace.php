<?php

declare(strict_types=1);

namespace App\Workspaces;

use Kern\Companies\CompaniesModule;
use Kern\Companies\CompaniesServiceProvider;
use Kern\Documents\DocumentsServiceProvider;
use Kern\Investments\InvestmentsServiceProvider;
use Kern\Legislation\LegislationServiceProvider;
use Kern\TaxRomania\TaxRomaniaServiceProvider;
use ReflectionClass;

/**
 * A workspace an installation may run (ADR 0034): a set of packages, the pages over them, and where they open.
 *
 * The core — platform, audit, notifications, operations — is not one: it is always installed. A workspace's
 * packages are registered only when it is listed in `KERN_WORKSPACES` (`InstalledWorkspaces`), so one that is
 * not loads no migration, route, command, schedule, task or permission: its classes exist, nothing runs them.
 */
enum Workspace: string
{
    case TaxOs = 'taxos';
    case Companies = 'companies';

    /**
     * Its packages' service providers, in the order they depend on one another.
     *
     * @return list<class-string<\Illuminate\Support\ServiceProvider>>
     */
    public function providers(): array
    {
        return match ($this) {
            self::TaxOs => [
                DocumentsServiceProvider::class,
                LegislationServiceProvider::class,
                InvestmentsServiceProvider::class,
                TaxRomaniaServiceProvider::class,
            ],
            self::Companies => [CompaniesServiceProvider::class],
        };
    }

    /**
     * Its packages' migration folders: what its purge resets, and only that.
     *
     * @return list<string>
     */
    public function migrationPaths(): array
    {
        return array_values(array_filter(
            array_map(static fn (string $root): string|false => realpath($root . '/database/migrations'), $this->packageRoots()),
            static fn (string|false $path): bool => is_string($path) && is_dir($path),
        ));
    }

    /** Whether a class is one of its packages' — by namespace: a package's classes live under its provider's. */
    public function owns(string $class): bool
    {
        foreach ($this->providers() as $provider) {
            if (str_starts_with($class, substr($provider, 0, (int) strrpos($provider, '\\') + 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a configuration value is read from one of its packages' files: `a.b.…` from `config/a/b.php` (merged
     * as `a.b`, the way `ai.documents` is) or else `config/a.php`. A setting that overrides it is the package's.
     */
    public function ownsConfig(string $path): bool
    {
        // Asked for every setting on every request, and the files never move while a process runs.
        static $known = [];

        return $known["{$this->value}|{$path}"] ??= $this->readsConfigFrom(explode('.', $path));
    }

    /** @param  list<string>  $segments */
    private function readsConfigFrom(array $segments): bool
    {
        foreach ($this->packageRoots() as $root) {
            if (count($segments) > 1 && is_file("{$root}/config/{$segments[0]}/{$segments[1]}.php")) {
                return true;
            }

            if (is_file("{$root}/config/{$segments[0]}.php")) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each package's folder: the one above its service provider's `src/`.
     *
     * @return list<string>
     */
    private function packageRoots(): array
    {
        $roots = [];

        foreach ($this->providers() as $provider) {
            $file = (new ReflectionClass($provider))->getFileName();

            if ($file !== false) {
                $roots[] = dirname($file, 2);
            }
        }

        return $roots;
    }

    /** The page it opens on. */
    public function home(): string
    {
        return match ($this) {
            self::TaxOs => '/dashboard',
            self::Companies => '/companies',
        };
    }

    /**
     * The permission needed to enter it, or null when every signed-in account may: TaxOS is where a person keeps
     * their own taxes, the company register is SUPER_ADMIN's alone (ADR 0033).
     */
    public function permission(): ?string
    {
        return match ($this) {
            self::TaxOs => null,
            self::Companies => CompaniesModule::PERMISSION_VIEW,
        };
    }
}
