<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Enums\SeapTermKind;

/**
 * One label of one of SEAP's short lists — a procedure type, a currency, … — see the migration that creates
 * `ext_seap_terms`.
 *
 * @property int $id
 * @property SeapTermKind $kind
 * @property string $label
 */
final class SeapTerm extends Model
{
    protected $table = 'ext_seap_terms';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['kind', 'label'];

    /** @var array<string, string> */
    protected $casts = ['kind' => SeapTermKind::class];
}
