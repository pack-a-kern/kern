<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One court case attributed to a company, non-personal facts only — see the migration that creates
 * `ext_company_cases`.
 *
 * @property string $id
 * @property string $cui
 * @property string $case_number
 * @property string|null $institution
 * @property string|null $object
 * @property string|null $stage
 * @property string|null $category
 * @property Carbon|null $case_date
 * @property Carbon|null $modified_at
 * @property int $party_count
 * @property string|null $company_role
 * @property string $source
 * @property string|null $raw_object_key
 */
final class CompanyCase extends Model
{
    use HasUuids;

    protected $table = 'ext_company_cases';

    /** @var list<string> */
    protected $fillable = [
        'cui', 'case_number', 'institution', 'object', 'stage', 'category',
        'case_date', 'modified_at', 'party_count', 'company_role', 'source', 'raw_object_key',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'case_date' => 'datetime',
        'modified_at' => 'datetime',
        'party_count' => 'integer',
    ];
}
