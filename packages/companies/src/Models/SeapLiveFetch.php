<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One SEAP number's reading of e-licitatie — see the migration that creates `ext_seap_live_fetches`.
 *
 * @property int $id
 * @property string $kind
 * @property string $number
 * @property int|null $external_id
 * @property string $status
 * @property bool $final
 * @property int $attempts
 * @property int $failures
 * @property int|null $last_http_status
 * @property Carbon|null $fetched_at
 * @property Carbon|null $retry_after
 */
final class SeapLiveFetch extends Model
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const FAILED = 'failed';

    protected $table = 'ext_seap_live_fetches';

    /** @var list<string> */
    protected $fillable = ['kind', 'number', 'external_id', 'status', 'final', 'attempts', 'failures', 'last_http_status', 'fetched_at', 'retry_after'];

    /** @var array<string, string> */
    protected $casts = [
        'external_id' => 'integer',
        'final' => 'boolean',
        'attempts' => 'integer',
        'failures' => 'integer',
        'last_http_status' => 'integer',
        'fetched_at' => 'datetime',
        'retry_after' => 'datetime',
    ];
}
