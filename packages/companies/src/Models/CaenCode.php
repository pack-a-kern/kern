<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Enums\CaenRevision;

/**
 * One class of the activity nomenclature in one revision — see the migration that creates
 * `ext_caen_codes`. The pair (revision, code) is the natural key.
 *
 * @property string $id
 * @property CaenRevision $revision
 * @property string $code
 * @property string $kind
 * @property string|null $parent_code
 * @property string $label
 */
final class CaenCode extends Model
{
    use HasUuids;

    protected $table = 'ext_caen_codes';

    /** @var list<string> */
    protected $fillable = ['revision', 'code', 'kind', 'parent_code', 'label'];

    /** @var array<string, string> */
    protected $casts = [
        'revision' => CaenRevision::class,
    ];
}
