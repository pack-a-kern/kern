<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Workspaces\ActiveWorkspace;
use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\Workspace;
use Closure;
use Illuminate\Http\Request;
use Kern\Notifications\Services\NoticeTypes;
use Kern\Platform\Access\Services\AccessCatalogue;
use Kern\Platform\Settings\Enums\SettingKey;
use Kern\Platform\Settings\Services\InstalledSettings;
use Symfony\Component\HttpFoundation\Response;

/**
 * What belongs to another workspace is not shown in this one (ADR 0034 §5): in the register, a person's notice
 * switches, the settings screen and the users screen list nothing of TaxOS's — no deposit maturity, no FX, no
 * Accountant — and refuse a change to it. Someone in no workspace sees only the core's.
 *
 * Only what is shown and chosen here: every installed setting still applies, a notice of another workspace's kind
 * still arrives, and a role from another workspace that a person holds stays theirs. The core's own — the AI
 * provider, security, the administrator roles — belong to every workspace, so they are shown in each.
 *
 * Set on every request, so nothing one request decided outlives it in a process that serves the next.
 */
final readonly class ShowTheActiveWorkspace
{
    public function __construct(
        private ActiveWorkspace $active,
        private InstalledWorkspaces $installed,
        private NoticeTypes $notices,
        private InstalledSettings $settings,
        private AccessCatalogue $access,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $active = $this->active->of($request);
        $others = array_values(array_filter($this->installed->workspaces, static fn (Workspace $workspace): bool => $workspace !== $active));

        $ownedElsewhere = static fn (Closure $owns): bool => array_filter($others, $owns) !== [];
        $shownClass = static fn (string $class): bool => ! $ownedElsewhere(static fn (Workspace $other): bool => $other->owns($class));

        $this->notices->showOnly($shownClass);
        $this->access->showOnly($shownClass);
        $this->settings->showOnly(
            static fn (SettingKey $key): bool => ! $ownedElsewhere(static fn (Workspace $other): bool => $other->ownsConfig($key->configPath())),
            $shownClass,
        );

        return $next($request);
    }
}
