<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\StatementImport\CleanImportPayeesTest;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Tenancy\TenantContext;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\StatementImport\DataTransferObjects\CleanedPayee;
use Kern\TaxRomania\StatementImport\Enums\StatementImportStatus;
use Kern\TaxRomania\StatementImport\Gateways\PayeeGateway;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\StatementImport\Models\StatementImportRow;
use Kern\TaxRomania\StatementImport\Services\CleanImportPayees;
use Kern\TaxRomania\Subjects\Enums\MembershipRole;
use Kern\TaxRomania\Subjects\Models\SubjectMembership;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Services\CounterpartyDirectory;

/**
 * Cleaning a staged import's payee names: the rows are rewritten and re-indexed, and only names ever
 * leave for the cleaner.
 */
beforeEach(function (): void {
    $this->app->instance(
        SubjectDekService::class,
        new SubjectDekService(new InMemoryKeyManagementService(), new InMemoryDekRepository()),
    );
});

/** A taxpayer with somebody acting for them, bound — the clean step runs under a tenant as its job does. */
function payeeBoundSubject(): string
{
    $user = User::factory()->create();
    $subject = TaxSubject::factory()->create();

    SubjectMembership::create([
        'subject_id' => $subject->id,
        'user_id' => $user->id,
        'role' => MembershipRole::OWNER,
        'permissions_json' => [],
        'valid_from' => now('UTC'),
    ]);

    app(TenantContext::class)->authorizeAndActivate($user->id, $subject->id);

    return $subject->id;
}

function payeeImport(string $subjectId): StatementImport
{
    $account = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::GENERAL,
        'display_name_ciphertext' => null,
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    return StatementImport::create([
        'tax_subject_id' => $subjectId,
        'account_id' => $account->id,
        'status' => StatementImportStatus::REVIEW,
    ]);
}

function payeeRow(StatementImport $import, string $subjectId, int $number, string $name): StatementImportRow
{
    return StatementImportRow::create([
        'import_id' => $import->id,
        'tax_subject_id' => $subjectId,
        'row_number' => $number,
        'booked_at' => '2026-03-05',
        'amount_minor' => -1_000 * $number,
        'currency_code' => 'RON',
        'counterparty_ciphertext' => $name,
        'included' => true,
    ]);
}

/**
 * A cleaner that answers from a fixed table; a name not in it comes back unchanged.
 *
 * @param  array<string, array{0: string, 1: string}>  $map  raw name => [clean, type]
 */
function fakePayeeGateway(array $map): PayeeGateway
{
    return new class($map) implements PayeeGateway
    {
        /** @param array<string, array{0: string, 1: string}> $map */
        public function __construct(private array $map)
        {
        }

        public function clean(array $names): array
        {
            $out = [];

            foreach (array_keys($names) as $raw) {
                [$clean, $type] = $this->map[$raw] ?? [$raw, 'other'];
                $out[$raw] = new CleanedPayee($clean, $type);
            }

            return $out;
        }
    };
}

it('rewrites a row to the cleaned name and re-indexes it with the cleaned name', function (): void {
    $subjectId = payeeBoundSubject();
    $import = payeeImport($subjectId);
    $merchant = payeeRow($import, $subjectId, 1, 'AUCHAN 0033 VITAN  RO  CITY');
    $person = payeeRow($import, $subjectId, 2, 'Popescu Ion');

    app()->instance(PayeeGateway::class, fakePayeeGateway([
        'AUCHAN 0033 VITAN  RO  CITY' => ['Auchan', 'merchant'],
        'Popescu Ion' => ['Popescu Ion', 'person'],
    ]));

    $summary = app(CleanImportPayees::class)->clean($import);

    $cleaned = StatementImportRow::findOrFail($merchant->id);
    $untouched = StatementImportRow::findOrFail($person->id);
    $expectedIndex = app(CounterpartyDirectory::class)->indexesFor(['Auchan'])[0];

    expect($cleaned->counterparty_ciphertext)->toBe('Auchan')
        ->and($cleaned->counterparty_blind_index)->toBe($expectedIndex)
        ->and($untouched->counterparty_ciphertext)->toBe('Popescu Ion')
        ->and($summary)->toBe(['names' => 2, 'changed' => 1]);
});

it('changes nothing on a second run, the names already being canonical', function (): void {
    $subjectId = payeeBoundSubject();
    $import = payeeImport($subjectId);
    payeeRow($import, $subjectId, 1, 'Auchan');

    app()->instance(PayeeGateway::class, fakePayeeGateway(['Auchan' => ['Auchan', 'merchant']]));

    expect(app(CleanImportPayees::class)->clean($import)['changed'])->toBe(0);
});

it('sends the cleaner names and counts, and nothing else', function (): void {
    Http::fake([
        '*' => Http::response([
            'results' => [['raw' => 'AUCHAN  RO  CITY', 'clean' => 'Auchan', 'type' => 'merchant']],
        ]),
    ]);
    config([
        'services.processing.base_url' => 'https://processing.test',
        'services.processing.auth_token' => 'secret',
    ]);

    $cleaned = app(PayeeGateway::class)->clean(['AUCHAN  RO  CITY' => 3]);

    expect($cleaned['AUCHAN  RO  CITY']->clean)->toBe('Auchan')
        ->and($cleaned['AUCHAN  RO  CITY']->type)->toBe('merchant');

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://processing.test/v1/payees/clean'
        && $request->data() === ['names' => [['name' => 'AUCHAN  RO  CITY', 'count' => 3]]]);
});
