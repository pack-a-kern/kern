<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Illuminate\Support\Facades\Route;
use Kern\Companies\Http\Controllers\CompanyController;
use Kern\Companies\Http\Controllers\CourtCaseController;
use Kern\Companies\Http\Controllers\PlaceController;
use Kern\Companies\Http\Controllers\ProcurementController;
use Kern\Companies\Http\Controllers\StatusController;
use Kern\Companies\Http\Controllers\SummaryController;
use Kern\Companies\Queries\ProcurementRecord;
use Kern\Companies\Queries\ProcurementRecords;

/**
 * The package's HTTP endpoints, for the installing application to mount in its own routes — the package
 * registers none by itself. Whether they exist, under what prefix, and behind which authentication, rate
 * limit and permission is the application's to decide, in its own routes file:
 *
 *     Route::prefix('v1/companies')->middleware(['auth', 'throttle:…'])->group(fn () => CompaniesRoutes::lookups());
 *     Route::prefix('v1/companies')->middleware(['auth', 'can:…'])->group(fn () => CompaniesRoutes::status());
 *
 * Two audiences: the lookups and the summary are the public record, while the status names evidence storage
 * keys and run messages, an operator's to read. A CUI is digits, optionally behind "RO",
 * so neither group's paths (`status`, `procurement`, `places`) can be taken for one, whichever is mounted first.
 */
final class CompaniesRoutes
{
    /**
     * A company by CUI and a search by name or CAEN; public procurement — records, totals, the most and one
     * record in full, filtered any way {@see ProcurementController} allows; a place's SIRUTA codes by its names;
     * a company's court cases, and a fresh look at the courts' portal for them (at most once in the configured
     * hours per company, however often it is asked).
     */
    public static function lookups(): void
    {
        Route::get('procurement', [ProcurementController::class, 'index']);
        Route::get('procurement/summary', [ProcurementController::class, 'summary']);
        Route::get('procurement/top/{by}', [ProcurementController::class, 'top'])
            ->whereIn('by', [ProcurementRecords::BY_AUTHORITY, ProcurementRecords::BY_SUPPLIER, ProcurementRecords::BY_CPV, ProcurementRecords::BY_LOCALITY]);
        Route::get('procurement/{kind}/{id}', [ProcurementController::class, 'show'])
            ->whereIn('kind', [ProcurementRecord::CONTRACT, ProcurementRecord::DIRECT_ACQUISITION])->whereNumber('id');
        Route::get('places', [PlaceController::class, 'resolve']);
        Route::get('{cui}/cases', [CourtCaseController::class, 'index'])->where('cui', '(?:[Rr][Oo])?[0-9]+');
        Route::post('{cui}/cases', [CourtCaseController::class, 'refresh'])->where('cui', '(?:[Rr][Oo])?[0-9]+');
        Route::get('{cui}', [CompanyController::class, 'show'])->where('cui', '(?:[Rr][Oo])?[0-9]+');
        Route::get('/', [CompanyController::class, 'index']);
    }

    /** How much the record holds — the size of each table, nothing an operator alone should read. */
    public static function summary(): void
    {
        Route::get('summary', SummaryController::class);
    }

    /** Each source with its latest runs and the table sizes, and the copy kept of the file a run read. */
    public static function status(): void
    {
        Route::get('status', [StatusController::class, 'index']);
        Route::get('status/runs/{run}/evidence', [StatusController::class, 'evidence'])->whereUuid('run');
    }
}
