<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Illuminate\Support\Facades\Route;
use Kern\Companies\Access\Http\Controllers\AccountController;
use Kern\Companies\Access\Http\Controllers\PlanController;
use Kern\Companies\Access\Http\Middleware\AuthenticateApiKey;
use Kern\Companies\Access\Http\Middleware\MeterApiUsage;
use Kern\Companies\Http\Controllers\CompanyController;
use Kern\Companies\Http\Controllers\CourtCaseController;
use Kern\Companies\Http\Controllers\PlaceController;
use Kern\Companies\Http\Controllers\ProcurementController;
use Kern\Companies\Http\Controllers\SameAddressController;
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
 * Three audiences: the lookups and the summary are the public record — for a program, mounted behind
 * {@see self::API_KEY_MIDDLEWARE}; the status names evidence storage keys and run messages, an operator's to
 * read; and {@see self::access()} with {@see self::accessChanges()} is who may read the API, an
 * administrator's to manage. A CUI is digits, optionally behind "RO",
 * so neither group's paths (`status`, `procurement`, `places`) can be taken for one, whichever is mounted first.
 */
final class CompaniesRoutes
{
    /**
     * A company by CUI and a search by name or CAEN; public procurement — records, totals, the most and one
     * record in full, filtered any way {@see ProcurementController} allows; a place's SIRUTA codes by its names;
     * a company's court cases, and a fresh look at the courts' portal for them (at most once in the configured
     * hours per company, however often it is asked); the other companies at a company's address.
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
        Route::get('{cui}/same-address', [SameAddressController::class, 'index'])->where('cui', '(?:[Rr][Oo])?[0-9]+');
        Route::get('{cui}', [CompanyController::class, 'show'])->where('cui', '(?:[Rr][Oo])?[0-9]+');
        Route::get('/', [CompanyController::class, 'index']);
    }

    /**
     * For the lookups read with an API key, in this order: the key and its account, then the account's plan
     * limits and usage count. Stateless — no session, no cookie, no CSRF token — so mount them outside the
     * application's web group.
     */
    public const array API_KEY_MIDDLEWARE = [AuthenticateApiKey::class, MeterApiUsage::class];

    /** How much the record holds — the size of each table, nothing an operator alone should read. */
    public static function summary(): void
    {
        Route::get('summary', SummaryController::class);
    }

    /**
     * Each source with its latest runs and the table sizes, every file a source keeps (a page at a time), and the
     * copy kept of the file a run read.
     */
    public static function status(): void
    {
        Route::get('status', [StatusController::class, 'index']);
        Route::get('status/sources/{source}/files', [StatusController::class, 'files'])->where('source', '[a-z_]+');
        Route::get('status/runs/{run}/evidence', [StatusController::class, 'evidence'])->whereUuid('run');
    }

    /** Who may read the API (ADR 0033 §6): plans and their limits, accounts, their keys (never a secret) and usage. */
    public static function access(): void
    {
        Route::get('access', [AccountController::class, 'index']);
        Route::get('access/accounts/{account}', [AccountController::class, 'show'])->whereUuid('account');
    }

    /**
     * Changing who may read the API: plans, accounts, keys. Each is recorded against the signed-in person, so
     * mount it behind a sign-in, the module's manage permission and — a key being a credential — the
     * installation's recent re-verification.
     */
    public static function accessChanges(): void
    {
        Route::post('access/plans', [PlanController::class, 'store']);
        Route::put('access/plans/{plan}', [PlanController::class, 'update'])->whereUuid('plan');
        Route::post('access/plans/{plan}/default', [PlanController::class, 'makeDefault'])->whereUuid('plan');
        Route::delete('access/plans/{plan}', [PlanController::class, 'destroy'])->whereUuid('plan');
        Route::post('access/accounts', [AccountController::class, 'store']);
        Route::put('access/accounts/{account}', [AccountController::class, 'update'])->whereUuid('account');
        Route::post('access/accounts/{account}/block', [AccountController::class, 'block'])->whereUuid('account');
        Route::delete('access/accounts/{account}/block', [AccountController::class, 'unblock'])->whereUuid('account');
        Route::delete('access/accounts/{account}', [AccountController::class, 'destroy'])->whereUuid('account');
        Route::post('access/accounts/{account}/keys', [AccountController::class, 'issueKey'])->whereUuid('account');
        Route::delete('access/accounts/{account}/keys/{key}', [AccountController::class, 'revokeKey'])->whereUuid(['account', 'key']);
    }
}
