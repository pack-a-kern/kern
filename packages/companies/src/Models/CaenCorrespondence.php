<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Enums\CaenRevision;

/**
 * One mapping between CAEN revisions — see the migration that creates `ext_caen_correspondence`.
 *
 * @property string $id
 * @property CaenRevision $from_revision
 * @property string $from_code
 * @property CaenRevision $to_revision
 * @property string $to_code
 * @property string|null $note
 */
final class CaenCorrespondence extends Model
{
    use HasUuids;

    protected $table = 'ext_caen_correspondence';

    /** @var list<string> */
    protected $fillable = ['from_revision', 'from_code', 'to_revision', 'to_code', 'note'];

    /** @var array<string, string> */
    protected $casts = [
        'from_revision' => CaenRevision::class,
        'to_revision' => CaenRevision::class,
    ];
}
