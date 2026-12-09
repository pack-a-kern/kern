<?php

declare(strict_types=1);

namespace Kern\Platform\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kern\Audit\DataTransferObjects\AuditEventInput;
use Kern\Audit\Services\AuditChainService;
use Kern\Platform\Identity\Enums\MfaMethodType;

/**
 * `DELETE /api/v1/auth/mfa/totp` — removes the authenticator app from this account.
 *
 * Two properties this endpoint has to get right:
 *
 * **Re-authentication.** An authenticated session is not enough: stripping a second factor is precisely
 * what someone who has stolen a session wants to do. The route is behind `verify-recent`, so the session must
 * have proved a factor again lately — through the step-up prompt, which is throttled per user. (This once
 * asked for the password itself, with no limit on tries, which let a stolen session guess the password.)
 *
 * **Recovery codes go with it.** `Kern\Platform\Identity\Actions\CompleteMfaChallenge` matches a
 * submitted code against unused recovery codes *independently* of TOTP: leaving them behind would
 * leave working second factors on an account whose owner has just been told the second factor is
 * gone. They are deleted in the same transaction.
 */
final class DisableTotpController
{
    public function __invoke(Request $request, AuditChainService $audit): JsonResponse
    {
        $user = $request->user();

        abort_unless($user !== null, 401);

        $enrolled = $user->mfaMethods()
            ->where('type', MfaMethodType::TOTP)
            ->whereNotNull('confirmed_at')
            ->exists();

        if (! $enrolled) {
            throw ValidationException::withMessages([
                'totp' => [__('platform::auth.no_authenticator_enrolled')],
            ]);
        }

        DB::transaction(function () use ($user): void {
            $user->mfaMethods()->where('type', MfaMethodType::TOTP)->delete();
            $user->recoveryCodes()->whereNull('used_at')->delete();
        });

        $key = $user->getKey();
        $userId = is_scalar($key) ? (string) $key : '';

        $audit->record(AuditEventInput::occurringNow(
            subjectId: null,
            actorId: $userId,
            eventType: 'MFA_TOTP_DISABLED',
            resourceType: 'user',
            resourceId: $userId,
            payloadHash: $audit->hashPayload([]),
        ));

        return response()->json(['disabled' => true]);
    }
}
