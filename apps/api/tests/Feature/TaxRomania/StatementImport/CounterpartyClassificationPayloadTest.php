<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\StatementImport\CounterpartyClassificationPayloadTest;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Kern\Documents\Consent\DocumentAiConsentGate;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Tenancy\TenantContext;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\StatementImport\Enums\RowProposalSource;
use Kern\TaxRomania\StatementImport\Enums\StatementImportStatus;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\StatementImport\Models\StatementImportRow;
use Kern\TaxRomania\StatementImport\Services\ClassifyCounterparties;
use Kern\TaxRomania\Subjects\Enums\MembershipRole;
use Kern\TaxRomania\Subjects\Models\SubjectMembership;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\MoneyDirection;
use Kern\TaxRomania\Wallet\Enums\ProposalSource;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;
use Kern\TaxRomania\Wallet\Services\CounterpartyDirectory;

/**
 * What actually leaves this application when a statement's counterparties are put to a model.
 *
 * Asserted against the request the HTTP client sends rather than against the arguments handed to
 * the client, because the request is the thing that leaves: a payload assembled correctly and then
 * dropped by the dialect would pass the other test and send nothing.
 */
beforeEach(function (): void {
    $this->app->instance(
        SubjectDekService::class,
        new SubjectDekService(new InMemoryKeyManagementService(), new InMemoryDekRepository()),
    );

    // A provider that exists, consents given, and nothing actually dialled.
    config([
        'ai.providers.defaults.enabled' => true,
        'ai.providers.defaults.provider' => 'openai',
        'ai.providers.defaults.base_url' => 'https://model.test',
        'ai.providers.defaults.model' => 'test-model',
        'ai.providers.defaults.api_key' => 'k',
    ]);

});

/**
 * The payload as it left, decoded back out of the request body.
 *
 * @return array<string, mixed>
 */
function sentPayload(): array
{
    /** @var array<string, mixed> $sent */
    $sent = [];

    Http::assertSent(function (Request $request) use (&$sent): bool {
        $body = $request->data();
        $text = json_encode($body);

        // The dialect decides where the question sits; find the JSON object we put in it.
        if (preg_match('/\{\\\\"categories_in\\\\".*?\\\\"rows\\\\":\s*\d+\}\]\}/', (string) $text, $m) === 1) {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode(str_replace('\"', '"', $m[0]), true, 512, JSON_THROW_ON_ERROR);
            $sent = $decoded;
        }

        return true;
    });

    return $sent;
}

/**
 * A taxpayer with somebody acting for them, bound.
 *
 * The classifier reads this person's tags and their remembered answers, both subject-scoped, so it
 * needs a tenant the way the queue job that calls it does.
 *
 * @return array{0: string, 1: TaxSubject}
 */
function boundSubject(?string $displayName): array
{
    $user = User::factory()->create();
    $subject = TaxSubject::factory()->create();

    // Assigned after creation rather than through the factory, which names every subject it makes
    // and would otherwise win.
    $subject->display_name_ciphertext = $displayName;
    $subject->save();

    SubjectMembership::create([
        'subject_id' => $subject->id,
        'user_id' => $user->id,
        'role' => MembershipRole::OWNER,
        'permissions_json' => [],
        'valid_from' => now('UTC'),
    ]);

    app(TenantContext::class)->authorizeAndActivate($user->id, $subject->id);

    // Sending a person's counterparties to a model is consented, per subject, and the client checks
    // before anything leaves. Granted rather than faked away: this suite is about what a consented
    // request carries.
    app(DocumentAiConsentGate::class)->grant($subject->id);

    return [$subject->id, $subject];
}

/**
 * @param  list<array{name: string, description: string, amount: int, category?: string, source?: RowProposalSource}>  $lines
 * @return list<StatementImportRow>
 */
function classifiedRows(string $subjectId, array $lines): array
{
    $account = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::GENERAL,
        'display_name_ciphertext' => null,
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    $import = StatementImport::create([
        'tax_subject_id' => $subjectId,
        'account_id' => $account->id,
        'status' => StatementImportStatus::REVIEW,
    ]);

    /** @var list<StatementImportRow> $rows */
    $rows = [];

    foreach ($lines as $index => $line) {
        $rows[] = StatementImportRow::create([
            'import_id' => $import->id,
            'tax_subject_id' => $subjectId,
            'row_number' => $index + 1,
            'booked_at' => '2026-03-05',
            'amount_minor' => $line['amount'],
            'currency_code' => 'RON',
            'description_ciphertext' => $line['description'],
            'counterparty_ciphertext' => $line['name'],
            'counterparty_blind_index' => app(CounterpartyDirectory::class)->indexFor($line['name']),
            'category_code' => $line['category'] ?? null,
            'proposal_source' => $line['source'] ?? null,
            'included' => true,
        ]);
    }

    return $rows;
}

it('sends every distinct description for a counterparty, not one sample', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);

    [$subjectId] = boundSubject('ion popescu');

    // One counterparty, four different things happening under it — the case a single sample cannot
    // represent, because it has to pick one of the four to speak for all of them.
    $rows = classifiedRows($subjectId, [
        ['name' => 'ION POPESCU', 'description' => 'Fixed Saver - Matured', 'amount' => 10_000],
        ['name' => 'ION POPESCU', 'description' => 'transfer bancar', 'amount' => 20_000],
        ['name' => 'ION POPESCU', 'description' => 'schimb personal', 'amount' => 30_000],
        ['name' => 'ION POPESCU', 'description' => 'Fixed Saver - Matured', 'amount' => 40_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    $payload = sentPayload();
    /** @var array<string, mixed> $counterparty */
    $counterparty = data_get($payload, 'counterparties.0', []);

    expect($counterparty)->toHaveKey('descriptions')
        ->and($counterparty)->not->toHaveKey('description')
        // Three, not four: the repeat is folded, which is what "distinct" means.
        ->and($counterparty['descriptions'])->toBe(['Fixed Saver - Matured', 'transfer bancar', 'schimb personal'])
        ->and($counterparty['rows'])->toBe(4);
});

it('caps how many descriptions one counterparty may send', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);
    config(['ai.statements.classification.max_descriptions' => 2]);

    [$subjectId] = boundSubject('ion popescu');

    // A supermarket printing its branch: many lines, all the same merchant, nothing gained past the
    // first few.
    $rows = classifiedRows($subjectId, [
        ['name' => 'Mega Image', 'description' => 'MEGAIMAGE 0129 DOMNEST', 'amount' => -1_000],
        ['name' => 'Mega Image', 'description' => 'MEGAIMAGE 0388 G.OBOR1', 'amount' => -2_000],
        ['name' => 'Mega Image', 'description' => 'MEGAIMAGE 0124 VOILA O', 'amount' => -3_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    expect(data_get(sentPayload(), 'counterparties.0.descriptions'))->toHaveCount(2);
});

it('puts the taxpayer into the prompt, because two of its rules name them', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);

    [$subjectId] = boundSubject('ion popescu');
    $rows = classifiedRows($subjectId, [
        ['name' => 'Mega Image', 'description' => 'MEGAIMAGE 0129', 'amount' => -1_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    Http::assertSent(function (Request $request): bool {
        $body = (string) json_encode($request->data());

        // The rule is unusable while it names nobody, and a literal placeholder reaching a model is
        // worse than the rule being absent: it invites the model to reason about the braces.
        expect($body)->toContain('ion popescu')
            ->and($body)->not->toContain('{taxpayer}');

        return true;
    });
});

it('leaves the rule out rather than naming nobody, for a subject with no name', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);

    [$subjectId] = boundSubject(null);
    $rows = classifiedRows($subjectId, [
        ['name' => 'Mega Image', 'description' => 'MEGAIMAGE 0129', 'amount' => -1_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    Http::assertSent(function (Request $request): bool {
        $body = (string) json_encode($request->data());

        expect($body)->not->toContain('{taxpayer}')
            // The lines that named them are gone; everything else stands.
            ->and($body)->not->toContain('is money between their own accounts')
            ->and($body)->toContain('Money leaving the account is spending');

        return true;
    });
});

it('lets the schema refuse a second tag, rather than only asking for one', function (): void {
    /*
     * The prompt tells the model its output is constrained. That claim has to be true of the thing
     * the application depends on, and `apply()` capping tags after the fact is not the same as the
     * model never returning two.
     */
    $schema = ClassifyCounterparties::schema();

    /** @var array<string, mixed> $tags */
    $tags = data_get($schema, 'properties.results.items.properties.tags');

    expect($tags['maxItems'])->toBe(1);
});

it('splits a payee into a group per line when asking by transaction', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);

    [$subjectId] = boundSubject('acme sa');

    // One payee paying two different things in, and a repeat of the first line — the salary/dividend
    // case one answer per payee cannot tell apart.
    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 500_000],
        ['name' => 'ACME SA', 'description' => 'DIVIDENDE', 'amount' => 200_000],
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 500_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    /** @var list<array{descriptions: list<string>, rows: int}> $counterparties */
    $counterparties = data_get(sentPayload(), 'counterparties', []);

    // Two groups, not one — salary apart from dividends — while the repeated salary line folds in.
    expect($counterparties)->toHaveCount(2);

    $rowsByLine = collect($counterparties)
        ->mapWithKeys(fn (array $c): array => [$c['descriptions'][0] => $c['rows']])
        ->sortKeys()
        ->all();

    expect($rowsByLine)->toBe(['DIVIDENDE' => 1, 'SALARIU' => 2]);
});

it('keeps one group per payee the normal way, whatever the lines say', function (): void {
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => '{"results":[]}']]]])]);

    [$subjectId] = boundSubject('acme sa');

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 500_000],
        ['name' => 'ACME SA', 'description' => 'DIVIDENDE', 'amount' => 200_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    expect(data_get(sentPayload(), 'counterparties'))->toHaveCount(1);
});

/** A transaction already in the ledger under this payee, given one category. */
function earlierTransaction(string $subjectId, string $name, string $description, int $amount, string $category): void
{
    $account = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::GENERAL,
        'display_name_ciphertext' => null,
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    $transaction = FinancialTransaction::create([
        'tax_subject_id' => $subjectId,
        'account_id' => $account->id,
        'booked_at' => '2025-11-05',
        'amount_minor' => $amount,
        'currency_code' => 'RON',
        'description_ciphertext' => $description,
        'counterparty_ciphertext' => $name,
        'counterparty_blind_index' => app(CounterpartyDirectory::class)->indexFor($name),
        'classification_status' => TransactionClassificationStatus::CLASSIFIED,
        'source' => RecordSource::IMPORT,
    ]);

    TransactionSplit::create([
        'tax_subject_id' => $subjectId,
        'transaction_id' => $transaction->id,
        'amount_minor' => $amount,
        'category_code' => $category,
    ]);
}

function modelSays(string $category): void
{
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => json_encode(
        ['results' => [['id' => 'c1', 'category' => $category, 'tags' => []]]],
    )]]]])]);
}

it('answers per transaction a line the payee\'s earlier transactions carried, with no call', function (): void {
    modelSays('OTHER_INCOME');

    [$subjectId] = boundSubject('ion popescu');
    earlierTransaction($subjectId, 'ACME SA', 'SALARIU', 500_000, 'SALARY_PENSION');

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 510_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    $row = $rows[0]->fresh();

    Http::assertNothingSent();
    expect($row?->category_code)->toBe('SALARY_PENSION')
        ->and($row?->proposal_source)->toBe(RowProposalSource::RULE);
});

it('asks per transaction about a known payee\'s new line with what is known of it, and lets a different answer replace the remembered one', function (): void {
    modelSays('DIVIDENDS');

    [$subjectId] = boundSubject('ion popescu');
    $directory = app(CounterpartyDirectory::class);
    $directory->remember($directory->indexFor('ACME SA'), 'ACME SA', MoneyDirection::IN, 'SALARY_PENSION', null, [], ProposalSource::PERSON);
    earlierTransaction($subjectId, 'ACME SA', 'SALARIU', 500_000, 'SALARY_PENSION');

    // As the import stages them: pre-filled with the payee's remembered answer — and one a person already changed.
    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'DIVIDENDE 2025', 'amount' => 200_000, 'category' => 'SALARY_PENSION', 'source' => RowProposalSource::RULE],
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 500_000, 'category' => 'SALARY_PENSION', 'source' => RowProposalSource::RULE],
        ['name' => 'ACME SA', 'description' => 'DIVIDENDE 2025', 'amount' => 300_000, 'category' => 'OTHER_INCOME', 'source' => RowProposalSource::PERSON],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    /** @var list<array<string, mixed>> $asked */
    $asked = data_get(sentPayload(), 'counterparties', []);

    // The salary line was settled by its earlier answer; only the dividend was asked about, with the payee's past.
    expect($asked)->toHaveCount(1)
        ->and($asked[0]['descriptions'])->toBe(['DIVIDENDE 2025'])
        ->and($asked[0]['known'])->toBe(['category' => 'SALARY_PENSION', 'tags' => []])
        ->and($asked[0]['history'])->toBe([['line' => 'SALARIU', 'category' => 'SALARY_PENSION', 'tags' => []]])
        ->and($rows[0]->fresh()?->category_code)->toBe('DIVIDENDS')
        ->and($rows[0]->fresh()?->proposal_source)->toBe(RowProposalSource::AI)
        ->and($rows[1]->fresh()?->proposal_source)->toBe(RowProposalSource::RULE)
        // A person's own answer is never the model's to change.
        ->and($rows[2]->fresh()?->category_code)->toBe('OTHER_INCOME')
        ->and($rows[2]->fresh()?->proposal_source)->toBe(RowProposalSource::PERSON);
});

it('keeps a remembered answer the model agrees with, marked as remembered', function (): void {
    modelSays('SALARY_PENSION');

    [$subjectId] = boundSubject('ion popescu');
    $directory = app(CounterpartyDirectory::class);
    $directory->remember($directory->indexFor('ACME SA'), 'ACME SA', MoneyDirection::IN, 'SALARY_PENSION', null, [], ProposalSource::PERSON);

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'PRIMA ANUALA', 'amount' => 100_000, 'category' => 'SALARY_PENSION', 'source' => RowProposalSource::RULE],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    expect($rows[0]->fresh()?->category_code)->toBe('SALARY_PENSION')
        ->and($rows[0]->fresh()?->proposal_source)->toBe(RowProposalSource::RULE);
});

it('leaves a pre-filled row alone the payee way, as before', function (): void {
    modelSays('DIVIDENDS');

    [$subjectId] = boundSubject('ion popescu');

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'DIVIDENDE 2025', 'amount' => 200_000, 'category' => 'SALARY_PENSION', 'source' => RowProposalSource::RULE],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows);

    expect($rows[0]->fresh()?->category_code)->toBe('SALARY_PENSION')
        ->and($rows[0]->fresh()?->proposal_source)->toBe(RowProposalSource::RULE);
});

it('asks about a line its earlier transactions answered two ways, rather than picking one', function (): void {
    modelSays('DIVIDENDS');

    [$subjectId] = boundSubject('ion popescu');
    earlierTransaction($subjectId, 'ACME SA', 'PLATA', 500_000, 'SALARY_PENSION');
    earlierTransaction($subjectId, 'ACME SA', 'PLATA', 200_000, 'DIVIDENDS');

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'PLATA', 'amount' => 300_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    expect(data_get(sentPayload(), 'counterparties'))->toHaveCount(1)
        ->and(data_get(sentPayload(), 'counterparties.0'))->not->toHaveKey('history')
        ->and($rows[0]->fresh()?->category_code)->toBe('DIVIDENDS')
        ->and($rows[0]->fresh()?->proposal_source)->toBe(RowProposalSource::AI);
});

it('leaves a person\'s row alone when an earlier answer settles its line', function (): void {
    modelSays('OTHER_INCOME');

    [$subjectId] = boundSubject('ion popescu');
    earlierTransaction($subjectId, 'ACME SA', 'SALARIU', 500_000, 'SALARY_PENSION');

    $rows = classifiedRows($subjectId, [
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 510_000, 'category' => 'OTHER_INCOME', 'source' => RowProposalSource::PERSON],
        ['name' => 'ACME SA', 'description' => 'SALARIU', 'amount' => 520_000],
    ]);

    app(ClassifyCounterparties::class)->classify($subjectId, $rows, byLine: true);

    Http::assertNothingSent();
    expect($rows[0]->fresh()?->category_code)->toBe('OTHER_INCOME')
        ->and($rows[0]->fresh()?->proposal_source)->toBe(RowProposalSource::PERSON)
        ->and($rows[1]->fresh()?->category_code)->toBe('SALARY_PENSION');
});
