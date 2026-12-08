<?php

declare(strict_types=1);

namespace App\Workspaces;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Http\Request;

/**
 * The workspace a signed-in person is in — session state, not the address (ADR 0034 §5).
 *
 * Read again on every request, never trusted as stored: a workspace switched off since, or a permission taken
 * away since, is not one the person is in any more. Where the stored one fails either test the person is in the
 * first installed workspace they may enter, and where they may enter none — the register alone installed, for
 * someone who is not its administrator — in none: they have the shared pages, their account first.
 */
final readonly class ActiveWorkspace
{
    public const string SESSION_KEY = 'workspace';

    /** The workspace whose address was just answered with the active one's home — for the note that says so. */
    public const string CROSSED_KEY = 'workspace_crossed';

    /** Where someone who may enter no workspace opens: their own account, which is theirs whatever is installed. */
    public const string NO_WORKSPACE_HOME = '/account';

    public function __construct(private InstalledWorkspaces $installed)
    {
    }

    public function mayEnter(mixed $user, Workspace $workspace): bool
    {
        if (! $this->installed->has($workspace) || ! $user instanceof Authorizable) {
            return false;
        }

        $permission = $workspace->permission();

        return $permission === null || $user->can($permission);
    }

    /** @return list<Workspace> the installed workspaces this person may enter, in the installation's order */
    public function enterable(mixed $user): array
    {
        return array_values(array_filter(
            $this->installed->workspaces,
            fn (Workspace $workspace): bool => $this->mayEnter($user, $workspace),
        ));
    }

    public function of(Request $request): ?Workspace
    {
        $user = $request->user();
        $stored = $request->session()->get(self::SESSION_KEY);
        $workspace = is_string($stored) ? Workspace::tryFrom($stored) : null;

        if ($workspace !== null && $this->mayEnter($user, $workspace)) {
            return $workspace;
        }

        return $this->enterable($user)[0] ?? null;
    }

    public function enter(Request $request, Workspace $workspace): void
    {
        $request->session()->put(self::SESSION_KEY, $workspace->value);
    }

    public function home(Request $request): string
    {
        return $this->of($request)?->home() ?? self::NO_WORKSPACE_HOME;
    }
}
