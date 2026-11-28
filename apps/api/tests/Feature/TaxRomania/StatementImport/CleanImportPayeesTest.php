<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\StatementImport\CleanImportPayeesTest;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Tenancy\TenantContext;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\StatementImport\Actions\SkipPayeeClean;
use Kern\TaxRomania\StatementImport\Actions\StartPayeeClean;
use Kern\TaxRomania\StatementImport\DataTransferObjects\CleanedPayee;
use Kern\TaxRomania\StatementImport\Enums\StatementImportStatus;
use Kern\TaxRomania\StatementImport\Exceptions\PayeeCleanUnavailableException;
use Kern\TaxRomania\StatementImport\Gateways\PayeeGateway;
use Kern\TaxRomania\StatementImport\Jobs\CleanImportPayeesJob;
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

/**
 * A taxpayer with somebody acting for them, bound — the clean step runs under a tenant as its job
 * does.
 *
 * @return array{0: string, 1: string} subject id, acting user id
 */
function payeeBoundSubject(): array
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

    return [$subject->id, $user->id];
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
    return new class ($map) implements PayeeGateway {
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
    [$subjectId] = payeeBoundSubject();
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
    [$subjectId] = payeeBoundSubject();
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

it('starts a clean, shows it cleaning, and will not start a second while one runs', function (): void {
    [$subjectId, $userId] = payeeBoundSubject();
    $import = payeeImport($subjectId);
    payeeRow($import, $subjectId, 1, 'Auchan');
    $import->openPayeeGate();

    Queue::fake();

    app(StartPayeeClean::class)($import, $userId);
    // A second click, with the gate now cleaning, must not queue a second pass. The first call has
    // already moved $import to cleaning in memory, so it stands in for the fresh model a second
    // request would load.
    app(StartPayeeClean::class)($import, $userId);

    Queue::assertPushed(CleanImportPayeesJob::class, 1);
    $import->refresh();
    expect($import->preview()['payees'])->toMatchArray(['state' => 'cleaning']);
});

it('cleans the names and then begins the round, with the model switched off', function (): void {
    config(['ai.statements.classification.enabled' => false]);

    [$subjectId, $userId] = payeeBoundSubject();
    $import = payeeImport($subjectId);
    $row = payeeRow($import, $subjectId, 1, 'AUCHAN 0033  RO  CITY');
    $import->openPayeeGate();

    app()->instance(PayeeGateway::class, fakePayeeGateway(['AUCHAN 0033  RO  CITY' => ['Auchan', 'merchant']]));

    CleanImportPayeesJob::dispatchSync($import->id, $subjectId, $userId);

    $import->refresh();

    expect(StatementImportRow::findOrFail($row->id)->counterparty_ciphertext)->toBe('Auchan')
        ->and($import->preview()['payees'])->toMatchArray(['state' => 'done'])
        ->and($import->preview()['classification'])->toMatchArray(['failure' => 'TURNED_OFF']);
});

it('goes on without cleaning and begins the round', function (): void {
    config(['ai.statements.classification.enabled' => false]);

    [$subjectId, $userId] = payeeBoundSubject();
    $import = payeeImport($subjectId);
    payeeRow($import, $subjectId, 1, 'Auchan');
    $import->openPayeeGate();

    app(SkipPayeeClean::class)($import, $userId);

    $import->refresh();

    expect($import->preview()['payees'])->toMatchArray(['state' => 'skipped'])
        ->and($import->preview()['classification'])->toMatchArray(['failure' => 'TURNED_OFF']);
});

it('marks the gate failed and begins no round when the cleaner cannot be reached', function (): void {
    [$subjectId, $userId] = payeeBoundSubject();
    $import = payeeImport($subjectId);
    payeeRow($import, $subjectId, 1, 'Auchan');
    $import->openPayeeGate();

    app()->instance(PayeeGateway::class, new class () implements PayeeGateway {
        public function clean(array $names): array
        {
            throw PayeeCleanUnavailableException::authenticationNotConfigured();
        }
    });

    CleanImportPayeesJob::dispatchSync($import->id, $subjectId, $userId);

    $import->refresh();

    expect($import->preview()['payees'])->toMatchArray(['state' => 'failed'])
        ->and($import->preview()['classification'])->toBeNull();
});
