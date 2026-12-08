<?php

declare(strict_types=1);

namespace Kern\Platform\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Kern\Audit\DataTransferObjects\AuditEventInput;
use Kern\Audit\Services\AuditChainService;
use Kern\Platform\Access\Services\AccessCatalogue;
use Kern\Platform\Access\SuperAdministratorRole;
use Kern\Platform\Identity\Enums\UserStatus;
use Kern\Platform\Identity\Models\User;

/**
 * `PUT /api/v1/admin/users/{user}/roles` — replaces a user's platform roles.
 *
 * Three guards that are not optional here:
 *
 *  - **Only a super administrator changes who is one** (`SuperAdministratorRole`) — granting it,
 *    to anyone including themselves, and removing it. `users.manage` alone changes the other roles.
 *  - **You cannot remove your own last administrative role.** Locking yourself out of the only
 *    screen that can grant roles back is a one-click, irreversible mistake, and break-glass is an
 *    environment edit plus a container restart — not a recovery an operator should need.
 *  - **The last SUPER_ADMIN cannot be demoted.** Same reason, one level up: an installation with
 *    no super administrator can only be repaired from the shell.
 *
 * Recorded in the audit chain with the before and after sets, because "who granted this" is the
 * first question asked after an access incident.
 */
final class UpdateUserRolesController
{
    public function __invoke(
        Request $request,
        User $user,
        AccessCatalogue $catalogue,
        AuditChainService $audit,
    ): JsonResponse {
        // Nothing to grant: an erased account cannot sign in, so a role on it is a permission
        // nobody can exercise — and a row that reads like a live administrator.
        abort_if(
            $user->status === UserStatus::DELETED,
            422,
            __('platform::admin.erased_account'),
        );

        $validated = $request->validate([
            'roles' => ['present', 'array'],
            'roles.*' => ['string', Rule::in($catalogue->shownRoles())],
        ]);

        $before = array_values(array_filter($user->getRoleNames()->all(), is_string(...)));
        // The roles shown where the administrator is are the ones they set; a role from another workspace the
        // person holds is not listed here, so it is kept rather than taken away unseen (ADR 0034 §5).
        $kept = array_values(array_diff($before, $catalogue->shownRoles()));

        /** @var list<string> $roles */
        $roles = array_values(array_unique([...$validated['roles'], ...$kept]));

        $actor = $request->user();
        abort_unless($actor !== null, 401);

        if (! SuperAdministratorRole::allowsChange($actor, $before, $roles)) {
            return SuperAdministratorRole::refusal();
        }

        // On what they chose here, not on the hidden roles kept for them: someone left with only another workspace's
        // role has still taken away every role this screen gives.
        if ($actor->getKey() === $user->getKey() && array_intersect($roles, $catalogue->shownRoles()) === []) {
            abort(422, __('platform::admin.roles.own_last_role'));
        }

        if (in_array(SuperAdministratorRole::NAME, $before, true) && ! in_array(SuperAdministratorRole::NAME, $roles, true)) {
            $remaining = SuperAdministratorRole::activeHoldersOtherThan($user);

            abort_if($remaining === 0, 422, __('platform::admin.roles.last_super_administrator'));
        }

        $user->syncRoles($roles);

        $actorKey = $actor->getKey();
        $actorId = is_scalar($actorKey) ? (string) $actorKey : null;
        $userKey = $user->getKey();
        $userId = is_scalar($userKey) ? (string) $userKey : '';

        $audit->record(AuditEventInput::occurringNow(
            subjectId: null,
            actorId: $actorId,
            eventType: 'ROLE_CHANGED',
            resourceType: 'user',
            resourceId: $userId,
            payloadHash: $audit->hashPayload(['before' => $before, 'after' => $roles]),
        ));

        return response()->json(['roles' => $roles]);
    }
}
