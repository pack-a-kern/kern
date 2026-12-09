<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Workspaces\ActiveWorkspace;
use App\Workspaces\Workspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `workspace:{name}`, on each workspace's page group: its pages open only in it (ADR 0034 §5).
 *
 * A workspace this person may not enter does not exist for them — 404, as `conceal-without` answers, so the
 * refusal does not say there is something to be refused. One they may enter but are not in is answered with the
 * active workspace's home and a note naming the other: a bookmark or the browser's history does not carry
 * anyone across without the switch, so what the menu, the notifications and the taxpayer selector show is always
 * the workspace the page belongs to. An API call has no page to be sent to: it is refused with 409, naming the
 * workspace it belongs to.
 */
final readonly class StayInActiveWorkspace
{
    public function __construct(private ActiveWorkspace $active)
    {
    }

    public function handle(Request $request, Closure $next, string $name): Response
    {
        $workspace = Workspace::from($name);

        abort_unless($this->active->mayEnter($request->user(), $workspace), 404);

        if ($this->active->of($request) !== $workspace) {
            if ($request->expectsJson()) {
                return new JsonResponse([
                    'message' => "This belongs to the {$workspace->value} workspace: switch to it first.",
                    'workspace' => $workspace->value,
                ], 409);
            }

            $request->session()->flash(ActiveWorkspace::CROSSED_KEY, $workspace->value);

            return redirect($this->active->home($request));
        }

        return $next($request);
    }
}
