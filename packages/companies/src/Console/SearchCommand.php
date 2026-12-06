<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Support\FiscalCode;

/**
 * Find a company from the command line — by CUI when the term is all digits, otherwise by name.
 */
final class SearchCommand extends Command
{
    protected $signature = 'companies:search {term : a CUI or a name} {--limit= : how many name matches to show}';

    protected $description = 'Find a company by CUI or by name.';

    public function handle(CompanySearch $search): int
    {
        $term = (string) $this->argument('term');
        $limit = $this->option('limit');

        // A term with no letters is a CUI (digits, maybe an "RO" the normaliser drops); otherwise a name.
        if (preg_match('/\p{L}/u', str_ireplace('RO', '', $term)) !== 1 && FiscalCode::normalize($term) !== null) {
            $company = $search->byCui($term);

            if ($company === null) {
                $this->warn('No company with that CUI.');

                return self::SUCCESS;
            }

            $this->line("{$company->cui}  {$company->name}  [{$company->status?->value}]");

            return self::SUCCESS;
        }

        $matches = $search->byName($term, $limit === null ? null : (int) $limit);

        if ($matches->isEmpty()) {
            $this->warn('No company matched that name.');

            return self::SUCCESS;
        }

        foreach ($matches as $company) {
            $this->line("{$company->cui}  {$company->name}  [{$company->status?->value}]");
        }

        return self::SUCCESS;
    }
}
