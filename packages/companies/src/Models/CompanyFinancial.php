<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A company's accounts for one financial year — see the migration that creates `ext_company_financials`.
 *
 * @property string $id
 * @property string $cui
 * @property int $fiscal_year
 * @property string|null $caen_code
 * @property int|null $fixed_assets_lei
 * @property int|null $current_assets_lei
 * @property int|null $liabilities_lei
 * @property int|null $equity_lei
 * @property int|null $turnover_lei
 * @property int|null $total_revenue_lei
 * @property int|null $total_expenses_lei
 * @property int|null $gross_profit_lei
 * @property int|null $net_profit_lei
 * @property int|null $net_loss_lei
 * @property int|null $employees
 */
final class CompanyFinancial extends Model
{
    use HasUuids;

    protected $table = 'ext_company_financials';

    /** @var list<string> */
    protected $fillable = [
        'cui', 'fiscal_year', 'caen_code',
        'fixed_assets_lei', 'current_assets_lei', 'liabilities_lei', 'equity_lei',
        'turnover_lei', 'total_revenue_lei', 'total_expenses_lei', 'gross_profit_lei',
        'net_profit_lei', 'net_loss_lei', 'employees',
        'source', 'raw_object_key',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'fiscal_year' => 'integer',
        'fixed_assets_lei' => 'integer',
        'current_assets_lei' => 'integer',
        'liabilities_lei' => 'integer',
        'equity_lei' => 'integer',
        'turnover_lei' => 'integer',
        'total_revenue_lei' => 'integer',
        'total_expenses_lei' => 'integer',
        'gross_profit_lei' => 'integer',
        'net_profit_lei' => 'integer',
        'net_loss_lei' => 'integer',
        'employees' => 'integer',
    ];
}
