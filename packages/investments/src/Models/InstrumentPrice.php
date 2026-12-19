<?php

declare(strict_types=1);

namespace Kern\Investments\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Kern\Investments\Casts\Decimal;
use Kern\Platform\Crypto\Concerns\HasUuidPrimaryKey;

/**
 * A security's price on one trading day, or one hour of it where its source prices by the hour — see the
 * migrations that create `ext_instrument_prices` and keep it by the hour.
 *
 * @property string $id
 * @property string $instrument_id
 * @property Carbon $trading_date
 * @property int $trading_hour
 * @property string $price
 * @property string|null $change_percent
 * @property Carbon $priced_at
 * @property string $evidence_id
 */
final class InstrumentPrice extends Model
{
    use HasUuidPrimaryKey;

    /** What makes a price one of its own: an instrument's, on a day, at an hour — what an import upserts by. */
    public const array KEY = ['instrument_id', 'trading_date', 'trading_hour'];

    /** What an import writes again over a price it had: the newer reading and where it came from. */
    public const array REFRESHED = ['price', 'change_percent', 'priced_at', 'evidence_id', 'updated_at'];

    protected $table = 'ext_instrument_prices';

    /** @var list<string> */
    protected $fillable = ['instrument_id', 'trading_date', 'trading_hour', 'price', 'change_percent', 'priced_at', 'evidence_id'];

    /** @var array<string, string> */
    protected $casts = [
        'trading_date' => 'date',
        'trading_hour' => 'integer',
        'price' => Decimal::class,
        'change_percent' => Decimal::class,
        'priced_at' => 'datetime',
    ];

    /**
     * Newest first: by day, then by hour within it.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNewestFirst(Builder $query): void
    {
        $query->orderByDesc($query->qualifyColumn('trading_date'))->orderByDesc($query->qualifyColumn('trading_hour'));
    }

    /**
     * Each day's last price only — its close: a day priced by the hour has no later hour.
     *
     * `$since`, the first day the outer query reads, bounds the later hours looked for to the same days:
     * the planner does not carry the outer bound inside, and would otherwise read the whole history.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDailyCloses(Builder $query, ?string $since = null): void
    {
        $table = $query->getModel()->getTable();

        $query->whereNotExists(static fn (QueryBuilder $later): QueryBuilder => $later
            ->from("{$table} as later")
            ->whereColumn('later.instrument_id', "{$table}.instrument_id")
            ->whereColumn('later.trading_date', "{$table}.trading_date")
            ->whereColumn('later.trading_hour', '>', "{$table}.trading_hour")
            ->when($since !== null, static fn (QueryBuilder $q): QueryBuilder => $q->where('later.trading_date', '>=', $since)));
    }

    /**
     * The one newest price of the instrument whose id is in `$instrumentColumn` — a subquery, one backward
     * step along the unique key per instrument, whatever the length of its history.
     *
     * @param  Builder<self>  $query
     */
    public function scopeNewestOf(Builder $query, string $instrumentColumn): void
    {
        $query->whereColumn($query->qualifyColumn('instrument_id'), $instrumentColumn)->newestFirst()->limit(1);
    }
}
