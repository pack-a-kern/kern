<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A company's live tax standing at ANAF — see the migration that creates `ext_company_tax_status`. Keyed
 * by CUI, so this model does not generate an id.
 *
 * @property string $cui
 * @property bool $vat_payer
 * @property Carbon|null $vat_since
 * @property bool $cash_vat
 * @property bool $split_vat
 * @property bool $inactive
 * @property Carbon|null $inactive_since
 * @property Carbon|null $reactivated_at
 * @property bool $efactura
 * @property Carbon $checked_at
 * @property string $source
 * @property string|null $raw_object_key
 */
final class CompanyTaxStatus extends Model
{
    protected $table = 'ext_company_tax_status';

    protected $primaryKey = 'cui';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'cui', 'vat_payer', 'vat_since', 'cash_vat', 'split_vat', 'inactive',
        'inactive_since', 'reactivated_at', 'efactura', 'checked_at', 'source', 'raw_object_key',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'vat_payer' => 'boolean',
        'vat_since' => 'date',
        'cash_vat' => 'boolean',
        'split_vat' => 'boolean',
        'inactive' => 'boolean',
        'inactive_since' => 'date',
        'reactivated_at' => 'date',
        'efactura' => 'boolean',
        'checked_at' => 'datetime',
    ];
}
