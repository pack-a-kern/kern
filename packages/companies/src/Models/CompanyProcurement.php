<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\ProcurementKind;

/**
 * One public-procurement record — see the migration that creates `ext_company_procurement`.
 *
 * @property string $id
 * @property ProcurementKind $kind
 * @property string $external_id
 * @property string|null $public_code
 * @property string $object_name
 * @property string|null $cpv_code
 * @property string|null $cpv_label
 * @property string|null $supplier_cui
 * @property string|null $supplier_name
 * @property string|null $authority_cui
 * @property string|null $authority_name
 * @property string|null $state_label
 * @property int|null $estimated_value_bani
 * @property int|null $closing_value_bani
 * @property Carbon|null $published_at
 * @property Carbon|null $finalized_at
 * @property string $source
 * @property string|null $raw_object_key
 */
final class CompanyProcurement extends Model
{
    use HasUuids;

    protected $table = 'ext_company_procurement';

    /** @var list<string> */
    protected $fillable = [
        'kind', 'external_id', 'public_code', 'object_name', 'cpv_code', 'cpv_label',
        'supplier_cui', 'supplier_name', 'authority_cui', 'authority_name', 'state_label',
        'estimated_value_bani', 'closing_value_bani', 'published_at', 'finalized_at',
        'source', 'raw_object_key',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'kind' => ProcurementKind::class,
        'estimated_value_bani' => 'integer',
        'closing_value_bani' => 'integer',
        'published_at' => 'datetime',
        'finalized_at' => 'datetime',
    ];
}
