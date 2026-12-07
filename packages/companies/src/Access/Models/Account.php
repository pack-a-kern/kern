<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kern\Companies\Access\Enums\AccountKind;
use Laravel\Sanctum\HasApiTokens;

/**
 * Who reads the company data through its API, with keys of its own — see the migration that creates
 * `companies_accounts`. A blocked account's keys are refused until it is unblocked.
 *
 * @property string $id
 * @property AccountKind $kind
 * @property string $name
 * @property string $plan_id
 * @property Carbon|null $blocked_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Plan $plan
 */
final class Account extends Model
{
    /** @use HasApiTokens<ApiKey> */
    use HasApiTokens;
    use HasUuids;

    protected $table = 'companies_accounts';

    /** @var list<string> */
    protected $fillable = ['kind', 'name', 'plan_id', 'blocked_at'];

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    protected function casts(): array
    {
        return [
            'kind' => AccountKind::class,
            'blocked_at' => 'datetime',
        ];
    }
}
