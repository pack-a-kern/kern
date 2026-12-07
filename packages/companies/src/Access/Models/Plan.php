<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A named set of limits an account is held to — see the migration that creates `companies_plans`. Null is no
 * limit. The price is only shown; nothing here charges.
 *
 * @property string $id
 * @property string $name
 * @property int|null $monthly_price_bani
 * @property int|null $requests_per_minute
 * @property int|null $requests_per_day
 * @property int|null $keys_per_account
 * @property bool $is_default
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class Plan extends Model
{
    use HasUuids;

    protected $table = 'companies_plans';

    /** @var list<string> */
    protected $fillable = ['name', 'monthly_price_bani', 'requests_per_minute', 'requests_per_day', 'keys_per_account', 'is_default'];

    /** @return HasMany<Account, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    protected function casts(): array
    {
        return [
            'monthly_price_bani' => 'integer',
            'requests_per_minute' => 'integer',
            'requests_per_day' => 'integer',
            'keys_per_account' => 'integer',
            'is_default' => 'boolean',
        ];
    }
}
