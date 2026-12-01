<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Models\Company;
use Kern\Companies\Sources\Portal\FetchCompanyCases;
use Kern\Companies\Support\FiscalCode;
use Throwable;

/**
 * Fetch one company's court cases from the portal by hand — the same call a company page makes on demand.
 * The name is given with --name, or taken from the company's own record when it is known.
 */
final class FetchCompanyCasesCommand extends Command
{
    protected $signature = 'companies:fetch-cases {cui : the company CUI} {--name= : the name to search by; defaults to the company record}';

    protected $description = "Fetch a company's court cases (non-personal facts only) from the courts' portal.";

    public function handle(FetchCompanyCases $fetch): int
    {
        $cui = FiscalCode::normalize((string) $this->argument('cui'));

        if ($cui === null) {
            $this->error('The CUI must contain digits.');

            return self::FAILURE;
        }

        $name = $this->option('name') ?? Company::query()->where('cui', $cui)->value('name');

        if (! is_string($name) || $name === '') {
            $this->error('No name to search by: pass --name, or import the company first.');

            return self::FAILURE;
        }

        try {
            $count = $fetch->fetch($cui, $name);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("CUI {$cui}: {$count} case(s) kept.");

        return self::SUCCESS;
    }
}
