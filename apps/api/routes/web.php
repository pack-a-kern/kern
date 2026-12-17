<?php

declare(strict_types=1);

use App\Http\Controllers\RecordCspViolationController;
use App\Http\Controllers\SwitchWorkspaceController;
use App\Workspaces\ActiveWorkspace;
use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Kern\Companies\CompaniesModule;
use Kern\Legislation\Http\Requests\ImportPortalActsRequest;
use Kern\Legislation\Legislatie\ImportableTypes;
use Kern\Platform\Identity\Services\RegistrationPolicy;

/*
 * Milestone 7 PWA frontend (`docs/handoff/030-pwa-frontend.md`). Every page here renders an
 * Inertia component that fetches its own data from `/api/v1/**` client-side — these routes carry
 * no props beyond a raw route parameter, and no domain model is imported (`docs/AGENTS.md` §6:
 * this module has no business logic of its own to protect by binding one).
 *
 * Every path is English, whatever language the screen is shown in: a URL is an identifier, and one
 * that changed with the interface language could not be bookmarked or linked to.
 *
 * `/dashboard` and everything under `/documents` are behind Laravel's default `auth` middleware
 * alias (guard `web`, `config/auth.php` — `docs/handoff/017-authentication.md`), which is
 * registered by the framework itself and needs no alias of its own in `bootstrap/app.php`. This
 * route file names the `login` route so `Illuminate\Auth\Middleware\Authenticate`'s default
 * `redirectTo()` has somewhere real to send an unauthenticated visit.
 */
/*
 * The front page says what TaxOS is, so it is TaxOS's: an installation without it opens on the sign-in form. A
 * signed-in person is past it, and goes on to their workspace.
 */
Route::get('/', fn (Request $request, InstalledWorkspaces $workspaces) => match (true) {
    $request->user() !== null => redirect()->route('workspace'),
    ! $workspaces->has(Workspace::TaxOs) => redirect()->route('login'),
    default => Inertia::render('home'),
})->name('home');

// The Content-Security-Policy's report address. Unauthenticated because a browser sends these on its
// own, from the login page as much as any other; throttled because anyone can.
Route::post('/csp-report', RecordCspViolationController::class)
    ->middleware('throttle:60,1')
    ->name('csp-report');

/*
 * `registrationOpen` is passed here rather than shared globally: only this screen asks the
 * question, and a shared prop would put a `settings` query on every Inertia response in the
 * application — including the ones rendered before any of it is needed.
 */
// `guest` (Illuminate\Auth\Middleware\RedirectIfAuthenticated) sends an already-signed-in visitor
// on to their workspace rather than showing the sign-in form (`redirectUsersTo`, bootstrap/app.php). Registration is a mode of this same page, so this guards it
// too; a guest still reaches both.
Route::get('/login', fn (RegistrationPolicy $registration) => Inertia::render('auth/login', [
    'registrationOpen' => $registration->isOpen(),
]))->middleware('guest')->name('login');

/*
 * The verification screen is on `RequireVerifiedEmail`'s allowed list, which is the whole point: it is
 * where that middleware sends people, so being held there by it would be a loop. It draws itself from
 * `GET /api/v1/auth/email/verification` rather than from a prop, so opening it costs nothing and
 * refreshing it does not send a second code.
 */
Route::middleware('auth')->group(function (): void {
    Route::get('/verify-email', fn () => Inertia::render('auth/verify-email'))->name('verify-email');
});

$workspaces = app(InstalledWorkspaces::class);

/*
 * The pages every installation has, whatever it runs (ADR 0034 §4): the account, the administration, the audit
 * trail, the jobs and the tasks.
 */
Route::middleware('auth')->group(function () use ($workspaces): void {
    // The active workspace's home (ADR 0034 §5): where signing in, `/` and the `guest` gate lead.
    Route::get('/workspace', fn (Request $request, ActiveWorkspace $active) => redirect($active->home($request)))
        ->name('workspace');
    Route::post('/workspace/{workspace}', SwitchWorkspaceController::class)
        ->whereIn('workspace', $workspaces->names())->name('workspace.switch');

    /*
     * Two screens where there were four. Profile, security, taxpayers and privacy were four routes
     * for what a person thinks of as two things: "my account" and "the taxpayers I act for". The
     * old paths are gone rather than redirected — nothing outside this file linked to them, and a
     * redirect kept for nobody is a route to maintain forever.
     */
    Route::get('/account', fn () => Inertia::render('account/index'))->name('account');

    // The same permission as the data each page asks for: someone who may not read it is refused the
    // page itself, rather than shown an empty one.
    Route::get('/admin/settings', fn () => Inertia::render('admin/settings'))
        ->middleware('permission:system.settings.view')->name('admin.settings');
    /*
     * The audit trail, at the root rather than under `/admin`.
     *
     * "What happened" is a question asked far more often than anything on the administration
     * screens, and it is answered by reading rather than by changing configuration. The queue and
     * the task ledger shared this screen until both turned out to answer it by acting — retrying a
     * job, running a task — which is administration whatever the question that led there.
     *
     * Each page behind the permission its data is behind, so a refused account gets the access page
     * before the screen loads (`bootstrap/app.php`); the navigation hides the row as a courtesy.
     */
    Route::get('/audit', fn () => Inertia::render('audit'))->middleware('permission:audit.view')->name('audit');
    Route::get('/admin/jobs', fn () => Inertia::render('admin/jobs'))
        ->middleware('permission:operations.view')->name('admin.jobs');
    Route::get('/admin/tasks', fn () => Inertia::render('admin/tasks'))
        ->middleware('permission:operations.view')->name('admin.tasks');
});

/*
 * TaxOS — a person's own taxes — only where it is installed: elsewhere none of these addresses exists.
 */
if ($workspaces->has(Workspace::TaxOs)) {
    Route::middleware(['auth', 'workspace:' . Workspace::TaxOs->value])->group(function (): void {
        /*
         * The install's readiness checklist (ADR 0027 step 6). `RequireBootstrapped` sends an
         * authenticated person here until the legislation its required features rest on is in force,
         * so this route must stay reachable from inside that gate — it is on the gate's allowed set.
         * The screen draws itself from `GET /api/v1/setup/requirements`; no prop, no domain model.
         */
        Route::get('/setup', fn () => Inertia::render('setup/index'))->name('setup');

        // The people who work in TaxOS: theirs to administer, not the register's (routes/api.php says why).
        Route::get('/admin/users', fn () => Inertia::render('admin/users'))
            ->middleware('permission:users.view')->name('admin.users');

        Route::get('/dashboard', fn () => Inertia::render('dashboard'))->name('dashboard');

        Route::get('/documents', fn () => Inertia::render('documents/inbox'))->name('documents.inbox');
        Route::get('/documents/{document}/review', fn (string $document) => Inertia::render('documents/review', [
            'documentId' => $document,
        ]))->name('documents.review');

        /*
         * Full-navigation UI-foundation pass (`docs/handoff/040-ui-foundation.md` "Routes"). Every item
         * in `resources/js/components/AppShell.tsx`'s sidebar needs a real route so the product owner
         * can click through the whole planned product, not just the six screens with a working backend
         * — a link with nowhere to go is worse than an honestly-labelled placeholder. Every route below
         * renders either a real screen (the account and taxpayer screens, which
         * carry real behaviour) or `pages/**` components that render the shared
         * `PlaceholderPage` — no controller, no domain model, same "no business logic here" shape the
         * six routes above already have.
         */
        // Wallet has no page of its own: its summary is the dashboard, and in the menu it only opens these.
        Route::get('/wallet/accounts', fn () => Inertia::render('wallet/accounts'))->name('wallet.accounts');
        Route::get('/wallet/counterparties', fn () => Inertia::render('wallet/counterparties'))
            ->name('wallet.counterparties');
        // `countries` is a page prop rather than a shared one, for the same reason `counties` is:
        // only the classification dialog offers the list, and sharing it would put it on every Inertia
        // response in the application.
        Route::get('/wallet/transactions', fn () => Inertia::render('wallet/transactions', [
            'countries' => config('reference.countries.all'),
        ]))->name('wallet.transactions');

        /*
         * Importing a bank statement. Two screens rather than a dialog: reviewing a statement is several
         * hundred rows, which needs a page, and the wizard has to be returnable-to — a person who closes
         * the tab halfway comes back through `/wallet/imports`.
         */
        Route::get('/wallet/imports', fn () => Inertia::render('wallet/imports'))->name('wallet.imports');
        Route::get('/wallet/imports/new', fn () => Inertia::render('wallet/import', [
            'countries' => config('reference.countries.all'),
        ]))->name('wallet.imports.new');

        Route::get('/wallet/reports', fn () => Inertia::render('wallet/reports'))->name('wallet.reports');
        // Who the taxpayer banks with, read off their own transactions. A page of the analysis group, like
        // the reports beside it; the figures come from `wallet/banks/activity`.
        Route::get('/wallet/banks', fn () => Inertia::render('wallet/banks'))->name('wallet.banks');
        // Bonds and shares held, and the market they are chosen from (ADR 0025 §11). Public market data: the
        // pages ask the API, which needs a sign-in. Holdings were under the wallet once.
        Route::redirect('/wallet/holdings', '/investments/holdings');
        Route::get('/investments', fn () => Inertia::render('investments/market'))->name('investments.market');
        Route::get('/investments/holdings', fn () => Inertia::render('investments/holdings'))->name('investments.holdings');
        Route::get('/investments/{instrument}', fn (string $instrument) => Inertia::render('investments/instrument', [
            'instrumentId' => $instrument,
        ]))->whereUuid('instrument')->name('investments.instrument');

        Route::get('/rentals', fn () => Inertia::render('rentals'))->name('rentals');

        Route::get('/taxes', fn () => Inertia::render('taxes/overview'))->name('taxes.overview');
        // The values every tax is computed from; the page asks the API, which checks the permission.
        Route::get('/taxes/rules', fn () => Inertia::render('taxes/rules'))
            ->middleware('permission:fiscal.parameters.view')->name('taxes.rules');

        // The act types a law can be read as and the years one is looked for in, for "Add a law".
        Route::get('/legislation', fn (ImportableTypes $types) => Inertia::render('legislation', [
            'documentTypes' => $types->types(),
            'years' => ['min' => config()->integer('legislation.form.min_year'), 'max' => (int) date('Y')],
            // The most acts one "Import selected" takes.
            'importMax' => ImportPortalActsRequest::maxActs(),
            // Whether the laws are searched by meaning as well as by their words, which the screen says.
            'byMeaning' => config()->boolean('ai.embeddings.enabled'),
        ]))->name('legislation');
        Route::get('/legislation/{law}', fn (string $law) => Inertia::render('legislation/law', [
            'lawId' => $law,
        ]))->whereUuid('law')->name('legislation.law');
        Route::get('/spv', fn () => Inertia::render('spv'))->name('spv');

        // `counties` is a page prop rather than a shared one: only this screen's two dialogs offer the
        // list, and sharing it would put 42 rows on every Inertia response in the application.
        Route::get('/taxpayers', fn () => Inertia::render('subjects/index', [
            'counties' => config('reference.counties.ro'),
        ]))->name('subjects');
    });
}

/*
 * The company register (ADR 0033) — a menu of its own, with no taxpayer in it. Only where it is installed, and only
 * for `companies.view`: to anyone else these addresses do not exist. A CUI is digits, so `/companies/{cui}` cannot
 * be taken for the named pages beside it.
 */
if ($workspaces->has(Workspace::Companies)) {
    Route::middleware(['auth', 'workspace:' . Workspace::Companies->value])->group(function (): void {
        Route::prefix('companies')->middleware('conceal-without:' . CompaniesModule::PERMISSION_VIEW)->group(function (): void {
            Route::get('/', fn () => Inertia::render('companies/overview'))->name('companies.overview');
            Route::get('search', fn () => Inertia::render('companies/search'))->name('companies.search');
            Route::get('procurement', fn () => Inertia::render('companies/procurement'))->name('companies.procurement');
            // The register's API accounts and keys, and the reference for whoever calls it. Its imports are on the
            // shared Tasks screen, which shows the register's tasks in this workspace.
            Route::prefix('api-access')->middleware('conceal-without:' . CompaniesModule::PERMISSION_MANAGE)->group(function (): void {
                Route::get('/', fn () => Inertia::render('companies/api-access/index'))->name('companies.api-access');
                Route::get('reference', fn () => Inertia::render('companies/api-access/reference'))->name('companies.api-access.reference');
                Route::get('{account}', fn (string $account) => Inertia::render('companies/api-access/account', ['accountId' => $account]))
                    ->whereUuid('account')->name('companies.api-access.account');
            });
            Route::get('{cui}', fn (string $cui) => Inertia::render('companies/company', ['cui' => $cui]))
                ->where('cui', '[0-9]{1,10}')->name('companies.company');
        });
    });
}
