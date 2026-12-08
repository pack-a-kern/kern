<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Workspaces\ActiveWorkspace;
use App\Workspaces\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /workspace/{workspace}` — into another workspace, and on to its home (ADR 0034 §5).
 *
 * Only an installed workspace has an address here (the route's `whereIn`), and one this person may not enter
 * answers 404 like its pages do. A POST, under the CSRF token every form carries: a link could not switch
 * anyone, and a page elsewhere cannot either.
 */
final readonly class SwitchWorkspaceController
{
    public function __invoke(Request $request, ActiveWorkspace $active, string $workspace): RedirectResponse
    {
        $into = Workspace::from($workspace);

        abort_unless($active->mayEnter($request->user(), $into), 404);

        $active->enter($request, $into);

        return redirect($into->home());
    }
}
