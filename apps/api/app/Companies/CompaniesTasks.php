<?php

declare(strict_types=1);

namespace App\Companies;

use Kern\Companies\CompaniesModule;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskArgument;

/**
 * The company register's imports, run as this application's background tasks.
 *
 * Declared here rather than by `kern/companies`, which requires no other kern package (ADR 0032): this
 * application is what puts the two together. Every one belongs to the module, so it exists only while the
 * module is switched on and is seen only by someone holding its view permission
 * ({@see \Kern\Operations\Services\TaskModules}). Most read a national open-data export — ONRC's ~650 MB firm
 * register, the Ministry's yearly accounts, the ~870 MB taxpayer register, SEAP's quarterly reports — too much
 * for the sixty-second default queue, so they run on the long-task one.
 */
final class CompaniesTasks
{
    /** @return list<OperationTask> */
    public static function all(): array
    {
        $module = CompaniesModule::NAME;

        return [
            // The ONRC base record: the states, then the firms (~650 MB). Each step compares its published file's
            // metadata first and re-reads the export only when it has changed.
            new OperationTask(
                key: 'companies.import_onrc',
                command: 'companies:import-onrc',
                schedule: 'companies.tasks.import_onrc',
                module: $module,
                arguments: static fn (): array => [
                    // Left empty, the configured guard holds. Set only after checking that an ONRC edition
                    // really changes that much — a re-coding of the states — since a broken file looks the same.
                    TaskArgument::integer('max_removed_percent', '--max-removed-percent', 0, 100, required: false),
                ],
                long: true,
            ),
            // The firms' authorised activities (~440 MB, ~15M rows): a task of its own, scheduled after the firms, so
            // each has a whole time limit and a failure names which. The long queue has one worker, so it runs once
            // the firms are done.
            new OperationTask(
                key: 'companies.import_onrc_activities',
                command: 'companies:import-onrc-activities',
                schedule: 'companies.tasks.import_onrc_activities',
                module: $module,
                long: true,
            ),
            // The reference data every other import needs: SIRUTA with its GeoNames coordinates, the CAEN
            // nomenclature and the Ministry of Finance taxpayer register. Until it has loaded the others refuse.
            new OperationTask(key: 'companies.import_references', command: 'companies:import-references', schedule: 'companies.tasks.import_references', module: $module, long: true),
            // The Ministry of Finance yearly company accounts — bilanț. It takes the latest published year.
            new OperationTask(key: 'companies.import_financials', command: 'companies:import-financials', schedule: 'companies.tasks.import_financials', module: $module, long: true),
            // Company accounts from a past year to the latest, oldest first; a year already read is skipped.
            new OperationTask(
                key: 'companies.backfill_financials',
                command: 'companies:import-financials',
                module: $module,
                arguments: static fn (): array => [TaskArgument::integer('year', '--from', 2000, (int) date('Y'))],
                long: true,
            ),
            // SEAP procurement from ADR's quarterly open-data reports — procedures, contracts, changes, direct
            // acquisitions — then the totals and rankings the public pages show, worked out again every run.
            new OperationTask(key: 'companies.import_procurement_reports', command: 'companies:import-procurement-reports', schedule: 'companies.tasks.import_procurement_reports', module: $module, long: true),
            // One past year of SEAP procurement reports: a backfill, run once per older year.
            new OperationTask(
                key: 'companies.backfill_procurement_reports',
                command: 'companies:import-procurement-reports',
                module: $module,
                arguments: static fn (): array => [TaskArgument::integer('year', '--year', 2000, (int) date('Y'))],
                long: true,
            ),
            // A slice of the companies whose ANAF standing is due. A round is 50 requests, the configured
            // interval apart: minutes, past the default queue's limit.
            new OperationTask(key: 'companies.refresh_tax_statuses', command: 'companies:refresh-tax-statuses', schedule: 'companies.tasks.refresh_tax_statuses', module: $module, long: true),
            // What e-licitatie shows and the procurement reports lack — a direct acquisition's articles, a notice's lots,
            // the states — for a slice of the records due, the newest first.
            new OperationTask(key: 'companies.fetch_procurement_details', command: 'companies:fetch-procurement-details', schedule: 'companies.tasks.fetch_procurement_details', module: $module, long: true),
        ];
    }
}
