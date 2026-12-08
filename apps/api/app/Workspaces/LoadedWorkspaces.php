<?php

declare(strict_types=1);

namespace App\Workspaces;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

/**
 * The workspaces whose packages this process registers: the installed ones, and — in the purge command's own
 * process only — a switched-off one being purged.
 *
 * Deleting a workspace's data needs its packages: their migrations to reset, their configuration to find the
 * files, their models. So `make workspace-purge` runs `kern:workspace:purge` in a one-off container whose
 * `KERN_PURGE_WORKSPACE` names it, while every web, queue and scheduler process runs without it. Refused in
 * any other process — web, a queue worker, the scheduler, even if the variable is left in `.env` — and for a
 * workspace that is installed: a running one is never purged under its users.
 */
final readonly class LoadedWorkspaces
{
    public const string PURGE_VARIABLE = 'KERN_PURGE_WORKSPACE';

    public const string PURGE_COMMAND = 'kern:workspace:purge';

    private function __construct(public InstalledWorkspaces $installed, public ?Workspace $purging)
    {
    }

    public static function read(ConfigRepository $config, bool $inPurgeCommand): self
    {
        $installed = InstalledWorkspaces::parse($config->get('workspaces.installed'));
        $purge = $config->get('workspaces.purging');

        if ($purge === null || $purge === '') {
            return new self($installed, null);
        }

        $purging = is_string($purge) ? Workspace::tryFrom($purge) : null;

        if ($purging === null) {
            throw new InvalidArgumentException(self::PURGE_VARIABLE . ' must name one workspace: taxos or companies.');
        }

        if (! $inPurgeCommand) {
            throw new InvalidArgumentException(self::PURGE_VARIABLE . ' is for the purge command alone (' . self::PURGE_COMMAND . '): no other process loads a workspace to delete it. Remove it from .env.');
        }

        if ($installed->has($purging)) {
            throw new InvalidArgumentException("{$purging->value} is installed: switch it off (make workspace-off NAME={$purging->value}) before purging it.");
        }

        return new self($installed, $purging);
    }

    public function isLoaded(Workspace $workspace): bool
    {
        return $this->installed->has($workspace) || $this->purging === $workspace;
    }

    /** @return list<class-string<\Illuminate\Support\ServiceProvider>> */
    public function providers(): array
    {
        $providers = [];

        foreach (Workspace::cases() as $workspace) {
            if ($this->isLoaded($workspace)) {
                $providers = [...$providers, ...$workspace->providers()];
            }
        }

        return $providers;
    }
}
