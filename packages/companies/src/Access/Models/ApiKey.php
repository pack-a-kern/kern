<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * One API key of an account: Sanctum's personal access token kept in the module's own table — see the migration
 * that creates `companies_api_keys`. The key is `<id>|<secret>`; only the SHA-256 of the secret is stored, and the
 * whole key is shown once, when it is made. A key does not expire: it works until it is revoked, or its account
 * is blocked or deleted.
 *
 * @property string $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property string $token
 * @property Carbon|null $last_used_at
 * @property Carbon $created_at
 */
final class ApiKey extends PersonalAccessToken
{
    use HasUuids;

    protected $table = 'companies_api_keys';

    /**
     * The key a request presents, or null. Only the `<id>|<secret>` form is accepted, and the id must be a UUID
     * before it reaches the database: Sanctum's own lookup would hand any text to a UUID column (an error on
     * Postgres) and also accepts a bare secret, which would mean a search by hash over every key.
     *
     * @param  string  $token
     */
    public static function findToken($token): ?self
    {
        $parts = explode('|', $token, 2);

        if (count($parts) !== 2 || ! Str::isUuid($parts[0]) || $parts[1] === '') {
            return null;
        }

        $key = self::query()->find($parts[0]);

        return $key !== null && hash_equals($key->token, hash('sha256', $parts[1])) ? $key : null;
    }
}
