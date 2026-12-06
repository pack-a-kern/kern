<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\CompanyStatus;

/**
 * A company's live tax standing at ANAF — see the migration that creates `ext_company_tax_status`. Keyed
 * by CUI, so this model does not generate an id. A CUI ANAF does not know is a row too, `found` false with no
 * tax facts, so that it counts as checked; the facts are set exactly when `found` is true.
 *
 * @property string $cui
 * @property bool $found
 * @property bool|null $vat_payer
 * @property Carbon|null $vat_since
 * @property bool|null $cash_vat
 * @property bool|null $split_vat
 * @property bool|null $inactive
 * @property Carbon|null $inactive_since
 * @property Carbon|null $reactivated_at
 * @property bool|null $efactura
 * @property Carbon|null $efactura_since
 * @property CompanyStatus|null $registration_status ANAF's word on the company's standing, when found
 * @property Carbon $checked_at
 * @property string $source
 */
final class CompanyTaxStatus extends Model
{
    protected $table = 'ext_company_tax_status';

    protected $primaryKey = 'cui';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'cui', 'found', 'vat_payer', 'vat_since', 'cash_vat', 'split_vat', 'inactive',
        'inactive_since', 'reactivated_at', 'efactura', 'efactura_since', 'registration_status', 'checked_at', 'source',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'found' => 'boolean',
        'vat_payer' => 'boolean',
        'vat_since' => 'date',
        'cash_vat' => 'boolean',
        'split_vat' => 'boolean',
        'inactive' => 'boolean',
        'inactive_since' => 'date',
        'reactivated_at' => 'date',
        'efactura' => 'boolean',
        'efactura_since' => 'date',
        'registration_status' => CompanyStatus::class,
        'checked_at' => 'datetime',
    ];
}
