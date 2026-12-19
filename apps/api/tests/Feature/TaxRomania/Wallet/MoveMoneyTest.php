<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\Wallet\MoveMoneyTest;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\Subjects\Enums\MembershipRole;
use Kern\TaxRomania\Subjects\Models\SubjectMembership;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\HeldAt;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;
use Kern\TaxRomania\Wallet\Services\DuplicateSurvivor;
use Tests\TestCase;

/**
 * Money taken out of an investments account into another of the taxpayer's — dividends withdrawn from the
 * broker to the bank. Two rows, each naming the other: the two balances change by the amount, the total
 * does not, and neither half is changed or deleted without the other.
 */
beforeEach(function (): void {
    $this->app->instance(
        SubjectDekService::class,
        new SubjectDekService(new InMemoryKeyManagementService(), new InMemoryDekRepository()),
    );
});

/** @return array{0: User, 1: string, 2: string, 3: string} the user, the subject, its General and its Broker · RON */
function withDividends(int ...$amounts): array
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

    $general = FinancialAccount::create([
        'tax_subject_id' => $subject->id,
        'kind' => AccountKind::GENERAL,
        'display_name_ciphertext' => null,
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    $broker = investmentsAccount($subject->id, 'RON');

    foreach (array_values($amounts) as $index => $amount) {
        credit($subject->id, $broker, $amount, sprintf('2026-03-%02d', $index + 1));
    }

    return [$user, $subject->id, $general->id, $broker];
}

function investmentsAccount(string $subjectId, string $currency): string
{
    return FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::INVESTMENTS,
        'display_name_ciphertext' => "Broker · {$currency}",
        'currency_code' => $currency,
        'held_at' => HeldAt::BROKER,
        'source' => RecordSource::MANUAL,
    ])->id;
}

/** A dividend as the nightly run credits one: the system's row, classified. */
function credit(string $subjectId, string $accountId, int $amount, string $bookedAt): void
{
    $row = FinancialTransaction::create([
        'tax_subject_id' => $subjectId,
        'account_id' => $accountId,
        'booked_at' => $bookedAt,
        'amount_minor' => $amount,
        'currency_code' => 'RON',
        'description_ciphertext' => 'Exemplu SA',
        'counterparty_ciphertext' => '',
        'classification_status' => TransactionClassificationStatus::CLASSIFIED,
        'source' => RecordSource::SYSTEM,
    ]);

    TransactionSplit::create([
        'tax_subject_id' => $subjectId,
        'transaction_id' => $row->id,
        'amount_minor' => $amount,
        'category_code' => 'DIVIDENDS_INTEREST',
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return TestResponse<\Illuminate\Http\JsonResponse>
 */
function move(TestCase $case, User $user, string $subjectId, string $from, string $to, int $amount, string $bookedAt = '2026-04-01', array $overrides = []): TestResponse
{
    return $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions/moves", [
        'from_account_id' => $from,
        'to_account_id' => $to,
        'amount_minor' => $amount,
        'booked_at' => $bookedAt,
        ...$overrides,
    ]);
}

/**
 * The two halves a move made.
 *
 * @param  TestResponse<\Illuminate\Http\JsonResponse>  $response
 * @return array{out_id: string, in_id: string}
 */
function halves(TestResponse $response): array
{
    $out = $response->assertCreated()->json('out_id');
    $in = $response->json('in_id');

    expect($out)->toBeString()->and($in)->toBeString();

    return ['out_id' => is_string($out) ? $out : '', 'in_id' => is_string($in) ? $in : ''];
}

/** One row by id, whoever's it is — the tests look past the tenant scope at what was written. */
function row(string $id): FinancialTransaction
{
    return FinancialTransaction::query()->withoutGlobalScopes()->whereKey($id)->firstOrFail();
}

/** @return array<string, int> RON balance, by account id */
function balances(TestCase $case, User $user, string $subjectId): array
{
    /** @var list<array{id: string, balances: list<array{currency_code: string, amount_minor: int}>}> $accounts */
    $accounts = $case->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/accounts")->assertOk()->json('accounts');
    $byId = [];

    foreach ($accounts as $account) {
        foreach ($account['balances'] as $balance) {
            if ($balance['currency_code'] === 'RON') {
                $byId[$account['id']] = $balance['amount_minor'];
            }
        }
    }

    return $byId;
}

function netWorth(TestCase $case, User $user, string $subjectId): mixed
{
    return $case->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()->json('totals.net_worth.amount_minor');
}

it('moves money out of the investments account, the two balances changing and the total not', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(84_00, 16_00);
    $before = netWorth($this, $user, $subjectId);

    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 84_00));

    $balances = balances($this, $user, $subjectId);

    expect($balances[$brokerId])->toBe(16_00)
        ->and($balances[$generalId])->toBe(84_00)
        ->and(netWorth($this, $user, $subjectId))->toBe($before);

    // Two rows, each naming the other, both a transfer — neither income nor spending.
    $out = row($ids['out_id']);
    $in = row($ids['in_id']);

    expect([$out->amount_minor, $out->account_id, $out->paired_transaction_id])->toBe([-84_00, $brokerId, $in->id])
        ->and([$in->amount_minor, $in->account_id, $in->paired_transaction_id])->toBe([84_00, $generalId, $out->id])
        ->and(DB::table('transaction_splits')->whereIn('transaction_id', [$out->id, $in->id])->pluck('category_code')->unique()->all())
        ->toBe(['TRANSFER'])
        ->and(DB::table('audit_events')->where('event_type', 'WalletMoneyMoved')->where('resource_id', $out->id)->count())->toBe(1);

    // Listed, each half naming the account of the other.
    /** @var list<array{id: string, moved_with_account_id: ?string}> $listed */
    $listed = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")->assertOk()->json('transactions');
    $movedWith = array_column($listed, 'moved_with_account_id', 'id');

    expect($movedWith[$out->id])->toBe($generalId)
        ->and($movedWith[$in->id])->toBe($brokerId);
});

it('never moves more than the account holds that day or any day after', function (): void {
    // 100 credited on 1 March, 80 of it moved out on 10 March: on 5 March the account held 100, but only
    // 20 of it was still there on the 10th, so a move dated the 5th can take 20 at most.
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    move($this, $user, $subjectId, $brokerId, $generalId, 80_00, '2026-03-10')->assertCreated();

    move($this, $user, $subjectId, $brokerId, $generalId, 20_01, '2026-03-05')
        ->assertStatus(409)
        ->assertJsonPath('reason', 'MOVE_EXCEEDS_BALANCE');

    // Before anything was credited there was nothing to move.
    move($this, $user, $subjectId, $brokerId, $generalId, 1, '2026-02-01')
        ->assertStatus(409)
        ->assertJsonPath('reason', 'MOVE_EXCEEDS_BALANCE');

    move($this, $user, $subjectId, $brokerId, $generalId, 20_00, '2026-03-05')->assertCreated();
    expect(balances($this, $user, $subjectId)[$brokerId])->toBe(0);
});

it('refuses a move that cannot be', function (string $case, string $field): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    $euros = investmentsAccount($subjectId, 'EUR');
    $eurAccount = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::OTHER,
        'display_name_ciphertext' => 'Cont EUR',
        'currency_code' => 'EUR',
        'source' => RecordSource::MANUAL,
    ])->id;

    [$from, $to, $amount, $overrides] = match ($case) {
        'out of a bank account' => [$generalId, $brokerId, 10_00, []],
        'into itself' => [$brokerId, $brokerId, 10_00, []],
        'into another investments account' => [$brokerId, $euros, 10_00, []],
        'into another currency' => [$brokerId, $eurAccount, 10_00, []],
        'nothing' => [$brokerId, $generalId, 0, []],
        'a day still to come' => [$brokerId, $generalId, 10_00, ['booked_at' => now()->addDay()->toDateString()]],
        'not an account id' => [$brokerId, 'not-an-id', 10_00, []],
        default => throw new \LogicException("No such case: {$case}"),
    };

    move($this, $user, $subjectId, $from, $to, $amount, overrides: $overrides)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(FinancialTransaction::query()->withoutGlobalScopes()->whereNotNull('paired_transaction_id')->count())->toBe(0);
})->with([
    ['out of a bank account', 'from_account_id'],
    ['into itself', 'to_account_id'],
    ['into another investments account', 'to_account_id'],
    ['into another currency', 'to_account_id'],
    ['nothing', 'amount_minor'],
    ['a day still to come', 'booked_at'],
    ['not an account id', 'to_account_id'],
]);

/** @return list<string> the payouts credited to an account, in the order they came */
function payouts(string $accountId): array
{
    /** @var list<string> */
    return FinancialTransaction::query()->withoutGlobalScopes()->where('account_id', $accountId)->where('amount_minor', '>', 0)
        ->whereNull('paired_transaction_id')->orderBy('booked_at')->pluck('id')->map(static fn (mixed $id): string => is_string($id) ? $id : '')->values()->all();
}

it('marks the payouts it took as moved, to where, until the move is deleted', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(84_00, 16_00, 10_00);
    [$first, $second, $third] = payouts($brokerId);

    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 100_00, overrides: ['transaction_ids' => [$first, $second]]));

    expect(row($first)->moved_by_transaction_id)->toBe($ids['out_id'])
        ->and(row($second)->moved_by_transaction_id)->toBe($ids['out_id'])
        ->and(row($third)->moved_by_transaction_id)->toBeNull();

    $listed = function () use ($user, $subjectId): array {
        /** @var list<array{id: string, moved_by: ?array{transaction_id: string, account_id: string, booked_at: string}}> $rows */
        $rows = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")->assertOk()->json('transactions');

        return array_column($rows, 'moved_by', 'id');
    };
    $movedBy = ['transaction_id' => $ids['out_id'], 'account_id' => $generalId, 'booked_at' => '2026-04-01'];

    // Each payout says the move — so the move's outgoing half is not listed beside them; its incoming
    // half, the money arriving in General, is.
    expect($listed())->toMatchArray([$first => $movedBy, $second => $movedBy, $third => null])
        ->and($listed())->not->toHaveKey($ids['out_id'])
        ->and($listed())->toHaveKey($ids['in_id']);

    // A payout moved on is not moved a second time.
    move($this, $user, $subjectId, $brokerId, $generalId, 10_00, overrides: ['transaction_ids' => [$first]])
        ->assertUnprocessable()->assertJsonPath('reason', 'MOVE_NOT_POSSIBLE');

    // Undone — its outgoing half deleted, as the payout's undo does — the move leaves its payouts as they
    // were: there still, their money back.
    $this->actingAs($user)->deleteJson("/api/v1/subjects/{$subjectId}/wallet/transactions/{$ids['out_id']}")->assertNoContent();

    expect(row($first)->moved_by_transaction_id)->toBeNull()
        ->and($listed())->toMatchArray([$first => null, $second => null])
        ->and(balances($this, $user, $subjectId)[$brokerId])->toBe(110_00);
});

it('reads the moves its payouts say once a page, however many of the page’s queries leave them out', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(60_00, 40_00);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 100_00, overrides: ['transaction_ids' => payouts($brokerId)]));
    $asked = [];
    DB::listen(static function ($query) use (&$asked): void {
        $asked[] = $query->sql;
    });

    $page = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")->assertOk();
    /** @var list<array{id: string}> $listed */
    $listed = $page->json('transactions');

    expect(count(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'group by "moved_by_transaction_id"'))))->toBe(1)
        ->and(array_column($listed, 'id'))->not->toContain($ids['out_id'])
        ->and($page->json('account_ids_in_use'))->toEqualCanonicalizing([$generalId, $brokerId])
        ->and($page->json('currencies_in_use'))->toBe(['RON']);
});

it('keeps the move listed when it moved a sum other than what the payouts it took come to', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(1_00, 500_00);
    [$small] = payouts($brokerId);

    // One small coupon ticked, a round sum moved: hidden, the account would read 1 gone where 400 went.
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 400_00, overrides: ['transaction_ids' => [$small]]));

    /** @var list<array{id: string}> $listed */
    $listed = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")->assertOk()->json('transactions');

    expect(array_column($listed, 'id'))->toContain($ids['out_id'], $ids['in_id'], $small)
        ->and(row($small)->moved_by_transaction_id)->toBe($ids['out_id']);
});

it('takes no payout that came in after the day it is moved on', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00, 50_00);
    [, $second] = payouts($brokerId);

    // The second came on 2 March; a move dated the 1st cannot have taken it.
    move($this, $user, $subjectId, $brokerId, $generalId, 50_00, '2026-03-01', ['transaction_ids' => [$second]])
        ->assertUnprocessable()->assertJsonPath('reason', 'MOVE_NOT_POSSIBLE');

    expect(row($second)->moved_by_transaction_id)->toBeNull();
});

it('clears the marks however the move is deleted', function (string $which): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    [$payout] = payouts($brokerId);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 100_00, overrides: ['transaction_ids' => [$payout]]));

    $this->actingAs($user)->deleteJson("/api/v1/subjects/{$subjectId}/wallet/transactions/{$ids[$which]}")->assertNoContent();

    expect(row($payout)->moved_by_transaction_id)->toBeNull();
})->with(['out_id', 'in_id']);

it('takes no row that is not a payout of that account, and then moves nothing', function (string $case): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    [, , , $strangerBroker] = withDividends(50_00);
    $otherBroker = investmentsAccount($subjectId, 'EUR');
    credit($subjectId, $otherBroker, 20_00, '2026-03-01');
    $earlier = halves(move($this, $user, $subjectId, $brokerId, $generalId, 10_00));

    $rowId = match ($case) {
        'another account' => payouts($otherBroker)[0],
        'another taxpayer' => payouts($strangerBroker)[0],
        'money out' => $earlier['out_id'],
        'half of a move' => $earlier['in_id'],
        default => '',
    };

    move($this, $user, $subjectId, $brokerId, $generalId, 20_00, overrides: ['transaction_ids' => [$rowId]])
        ->assertUnprocessable()->assertJsonPath('reason', 'MOVE_NOT_POSSIBLE');

    expect(FinancialTransaction::query()->withoutGlobalScopes()->whereNotNull('paired_transaction_id')->count())->toBe(2)
        ->and(FinancialTransaction::query()->withoutGlobalScopes()->whereNotNull('moved_by_transaction_id')->count())->toBe(0);
})->with(['another account', 'another taxpayer', 'money out', 'half of a move']);

it('moves nothing to or from another taxpayer’s accounts', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    [, , $strangerGeneral, $strangerBroker] = withDividends(500_00);

    move($this, $user, $subjectId, $strangerBroker, $generalId, 10_00)->assertUnprocessable()->assertJsonValidationErrors('from_account_id');
    move($this, $user, $subjectId, $brokerId, $strangerGeneral, 10_00)->assertUnprocessable()->assertJsonValidationErrors('to_account_id');

    expect(FinancialTransaction::query()->withoutGlobalScopes()->whereNotNull('paired_transaction_id')->count())->toBe(0);
});

it('deletes both halves when either is deleted, each audited', function (string $which): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 60_00));

    $this->actingAs($user)->deleteJson("/api/v1/subjects/{$subjectId}/wallet/transactions/{$ids[$which]}")->assertNoContent();

    expect(FinancialTransaction::query()->withoutGlobalScopes()->whereKey([$ids['out_id'], $ids['in_id']])->count())->toBe(0)
        ->and(DB::table('audit_events')->where('event_type', 'WalletTransactionDeleted')->whereIn('resource_id', [$ids['out_id'], $ids['in_id']])->count())->toBe(2)
        ->and(balances($this, $user, $subjectId)[$brokerId])->toBe(100_00);
})->with(['out_id', 'in_id']);

it('takes the other half with it however a half goes', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 60_00));

    // Not through the action — as an account's removal or a reset deletes rows, by query.
    FinancialTransaction::query()->withoutGlobalScopes()->whereKey($ids['in_id'])->delete();

    expect(FinancialTransaction::query()->withoutGlobalScopes()->whereKey($ids['out_id'])->exists())->toBeFalse();
});

it('changes neither half on its own', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 60_00));
    $base = "/api/v1/subjects/{$subjectId}/wallet/transactions/{$ids['in_id']}";

    $this->actingAs($user)->patchJson($base, ['amount_minor' => 90_00])
        ->assertStatus(409)->assertJsonPath('reason', 'PART_OF_A_MOVE');
    $this->actingAs($user)->patchJson($base, ['tags_add' => ['vacanță']])
        ->assertStatus(409)->assertJsonPath('reason', 'PART_OF_A_MOVE');
    $this->actingAs($user)->putJson("{$base}/splits", ['splits' => [['amount_minor' => 60_00, 'category_code' => 'DIVIDENDS_INTEREST']]])
        ->assertStatus(409)->assertJsonPath('reason', 'PART_OF_A_MOVE');

    expect(row($ids['in_id'])->amount_minor)->toBe(60_00);
});

it('keeps the move’s half when the bank statement brings the same money again', function (): void {
    [$user, $subjectId, $generalId, $brokerId] = withDividends(100_00);
    $ids = halves(move($this, $user, $subjectId, $brokerId, $generalId, 60_00));

    $half = row($ids['in_id']);
    // The statement's row carries its document — which alone would make it the one kept.
    $statement = new FinancialTransaction();
    $statement->forceFill(['id' => '00000000-0000-7000-8000-000000000001', 'document_id' => '00000000-0000-7000-8000-000000000002']);

    expect(DuplicateSurvivor::pick([$statement, $half])->id)->toBe($half->id);
});
