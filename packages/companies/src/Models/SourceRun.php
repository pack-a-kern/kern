<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\RunStatus;

/**
 * One ingestion run — see the migration that creates `ext_company_source_runs`.
 *
 * @property string $id
 * @property string $source
 * @property RunStatus $status
 * @property string|null $resource_id
 * @property string|null $resource_name
 * @property string|null $resource_url
 * @property Carbon|null $resource_modified_at
 * @property string|null $evidence_key
 * @property int $rows_written
 * @property int|null $bytes
 * @property string|null $message
 * @property Carbon $started_at
 * @property Carbon|null $finished_at
 */
final class SourceRun extends Model
{
    use HasUuids;

    protected $table = 'ext_company_source_runs';

    /** @var list<string> */
    protected $fillable = [
        'id', 'source', 'status', 'resource_id', 'resource_name', 'resource_url', 'resource_modified_at', 'evidence_key',
        'rows_written', 'bytes', 'message', 'started_at', 'finished_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => RunStatus::class,
        'resource_modified_at' => 'datetime',
        'rows_written' => 'integer',
        'bytes' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
