<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\Wallet\TransactionFilterOptionsTest;

use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\Database\Factories\BankFactory;
use Kern\TaxRomania\Subjects\Enums\MembershipRole;
use Kern\TaxRomania\Subjects\Models\SubjectMembership;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Tests\TestCase;

/**
 * What the filters above the ledger offer: the banks, the sources and the currencies.
 *
 * The register holds forty-six Romanian banks and a person's money sits at two or three, so a filter
 * offering the register is forty-odd choices that each return nothing. The account filter had the
 * same fault and an easier one to hit: it offered every account, including a cash holding, whose rows
 * this list never shows at all.
 *
 * The rule both answers follow is the one worth holding onto: **every filter in force narrows a list
 * except that list's own**. Filtering by a tag should leave the banks that tag appears at —
 * otherwise the filters disagree about which ledger they are describing. Filtering by a bank must
 * *not* leave only that bank, or changing banks means clearing the filter first and choosing again.
 */
beforeEach(function (): void {
    $this->app->instance(
        SubjectDekService::class,
        new SubjectDekService(new InMemoryKeyManagementService(), new InMemoryDekRepository()),
    );
});

/** @return array{0: User, 1: string, 2: string} the user, the subject, and an account to record into */
function bankFilterSubject(): array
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

    $account = FinancialAccount::create([
        'tax_subject_id' => $subject->id,
        'kind' => AccountKind::GENERAL,
        'display_name_ciphertext' => null,
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    return [$user, $subject->id, $account->id];
}

/** @param list<string> $tags */
function recordAt(TestCase $case, User $user, string $subjectId, string $accountId, ?string $bankId, int $amount, array $tags = [], string $currency = 'RON'): void
{
    $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions", [
        'account_id' => $accountId,
        'bank_id' => $bankId,
        'amount_minor' => $amount,
        'currency_code' => $currency,
        'booked_at' => '2026-03-05',
        'description' => 'Plată',
        'tags' => $tags,
    ])->assertCreated();
}

/**
 * @param  array<string, string>  $query
 * @return list<string>
 */
function offered(TestCase $case, User $user, string $subjectId, string $key, array $query = []): array
{
    $suffix = $query === [] ? '' : '?' . http_build_query($query);

    /** @var list<string> $ids */
    $ids = $case->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions{$suffix}")
        ->assertOk()
        ->json($key);

    sort($ids);

    return $ids;
}

/**
 * @param  array<string, string>  $query
 * @return list<string>
 */
function offeredBanks(TestCase $case, User $user, string $subjectId, array $query = []): array
{
    return offered($case, $user, $subjectId, 'bank_ids_in_use', $query);
}

/**
 * @param  array<string, string>  $query
 * @return list<string>
 */
function offeredAccounts(TestCase $case, User $user, string $subjectId, array $query = []): array
{
    return offered($case, $user, $subjectId, 'account_ids_in_use', $query);
}

it('offers the banks the ledger holds, and not the rest of the register', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $used = BankFactory::new()->createOne();
    // Registered, and no transaction anywhere near it. Before this list existed it was offered
    // anyway, alongside forty-five others.
    BankFactory::new()->createOne();

    recordAt($this, $user, $subjectId, $accountId, $used->id, -12_000);

    expect(offeredBanks($this, $user, $subjectId))->toBe([$used->id]);
});

it('leaves out a transaction recorded with no bank at all', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -9_000);

    expect(offeredBanks($this, $user, $subjectId))->toBe([]);
});

it('narrows the list by a tag, so the filters describe one ledger together', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $tagged = BankFactory::new()->createOne();
    $other = BankFactory::new()->createOne();

    recordAt($this, $user, $subjectId, $accountId, $tagged->id, -12_000, ['combustibil']);
    recordAt($this, $user, $subjectId, $accountId, $other->id, -20_000, ['alimente']);

    // Unfiltered, both banks are in use.
    expect(offeredBanks($this, $user, $subjectId))->toHaveCount(2);

    /** @var list<array{id: string, name: string}> $tags */
    $tags = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/tags")->json('tags');
    $tagId = '';

    foreach ($tags as $tag) {
        $tagId = $tag['name'] === 'combustibil' ? $tag['id'] : $tagId;
    }

    // And under one tag, only the bank that tag's spending went through.
    expect($tagId)->not->toBe('')
        ->and(offeredBanks($this, $user, $subjectId, ['tag_id' => $tagId]))->toBe([$tagged->id]);
});

it('narrows the list by a date range as well', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $march = BankFactory::new()->createOne();
    recordAt($this, $user, $subjectId, $accountId, $march->id, -12_000);

    expect(offeredBanks($this, $user, $subjectId, ['from' => '2026-04-01']))->toBe([])
        ->and(offeredBanks($this, $user, $subjectId, ['from' => '2026-03-01']))->toBe([$march->id]);
});

it('does not narrow the list by the bank already chosen', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $first = BankFactory::new()->createOne();
    $second = BankFactory::new()->createOne();

    recordAt($this, $user, $subjectId, $accountId, $first->id, -12_000);
    recordAt($this, $user, $subjectId, $accountId, $second->id, -20_000);

    // This is the whole point of taking the filters apart instead of passing them through: with the
    // bank filter on, the dropdown still offers the other bank, so switching is one click and not
    // clear-then-choose.
    expect(offeredBanks($this, $user, $subjectId, ['bank_id' => $first->id]))
        ->toBe(offeredBanks($this, $user, $subjectId));
});

it('offers nothing for a row the ledger itself does not show', function (): void {
    [$user, $subjectId] = bankFilterSubject();

    // A cash holding's declared value is not a payment anybody made, and the list leaves it out. No
    // route can currently attach a bank to one — `RecordFinancialTransaction` refuses a holding
    // source outright, and the two places that write these rows directly set no `bank_id` — so this
    // is written by hand, exactly as they write it.
    //
    // Which is the point: the filter and the list read the same base query, so a row the list hides
    // cannot put a bank in the filter. Were they two queries, that would hold only by coincidence,
    // and the coincidence would end the first time one of these rows gained a bank.
    $cashBank = BankFactory::new()->createOne();

    $cash = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::CASH,
        'display_name_ciphertext' => 'Numerar',
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);

    FinancialTransaction::create([
        'tax_subject_id' => $subjectId,
        'account_id' => $cash->id,
        'bank_id' => $cashBank->id,
        'booked_at' => '2026-03-05',
        'amount_minor' => 5_000_00,
        'currency_code' => 'RON',
        'description_ciphertext' => 'Numerar',
        'counterparty_ciphertext' => '',
        'classification_status' => TransactionClassificationStatus::UNCLASSIFIED,
        'source' => RecordSource::MANUAL,
    ]);

    $response = $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")
        ->assertOk();

    expect($response->json('total'))->toBe(0)
        ->and($response->json('bank_ids_in_use'))->toBe([]);
});

it('offers the sources with rows, and not a cash holding that can never have one', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -12_000);

    // Opened through the action, so this is the cash holding the application actually writes: one
    // declared value, on an account whose rows the list excludes entirely. Offering it as a filter
    // was offering a choice that answered "no transactions" every time.
    $cash = $this->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/accounts", [
        'kind' => AccountKind::CASH->value,
        'display_name' => 'Numerar',
        'currency_code' => 'RON',
        'holding_amount_minor' => 5_000_00,
    ])->assertCreated()->json('id');

    expect($cash)->toBeString()
        ->and(offeredAccounts($this, $user, $subjectId))->toBe([$accountId]);
});

it('narrows the sources by a bank, and not by the source already chosen', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $bank = BankFactory::new()->createOne();

    recordAt($this, $user, $subjectId, $accountId, $bank->id, -12_000);

    expect(offeredAccounts($this, $user, $subjectId, ['bank_id' => $bank->id]))->toBe([$accountId])
        ->and(offeredAccounts($this, $user, $subjectId, ['account_id' => $accountId]))
        ->toBe(offeredAccounts($this, $user, $subjectId));
});

/**
 * The tax filter names a category, not a state.
 *
 * It used to offer "classified", which named something nobody acts on: a person looking at what is
 * answered is looking for rent, or for dividends. The category is a property of a *split* rather
 * than of the transaction — one payment can be half rent and half spending — so this is the filter
 * that can silently match everything, and it did exactly that once before this test existed.
 */
it('narrows the ledger to one tax category', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -4_000);
    recordAt($this, $user, $subjectId, $accountId, null, 9_000);

    /** @var list<string> $ids */
    $ids = $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")
        ->assertOk()
        ->json('transactions.*.id');

    $this->actingAs($user)
        ->putJson("/api/v1/subjects/{$subjectId}/wallet/transactions/{$ids[0]}/splits", [
            'splits' => [['amount_minor' => 9_000, 'category_code' => 'RENT']],
        ])->assertNoContent();

    $rent = $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?category_code=RENT")
        ->assertOk();

    expect($rent->json('total'))->toBe(1)
        ->and($rent->json('transactions.0.id'))->toBe($ids[0]);

    // And a category nobody used returns nothing rather than everything.
    $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?category_code=SALARY_PENSION")
        ->assertOk()
        ->assertJsonPath('total', 0);
});

/**
 * A code outside the catalogue is refused rather than answered with an empty list.
 *
 * Silently returning nothing reads as "you have no such transactions", which is a different and
 * wrong answer to a filter that names a category that does not exist.
 */
it('refuses a tax category the catalogue does not have', function (): void {
    [$user, $subjectId] = bankFilterSubject();

    $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?category_code=ROYALTIES")
        ->assertStatus(422);
});

/**
 * The second page is the second page.
 *
 * `page` and `per_page` arrive as query strings, and the controller read them with `is_int`, which
 * is false for `'2'` — so every page returned the first one and the per-page default hid half of it.
 * Asserted over HTTP rather than against the query, because the query was never wrong: the defect
 * lived entirely in reading the request.
 */
it('pages the ledger', function (): void {
    withPageSizes('1,2,25', 25);

    [$user, $subjectId, $accountId] = bankFilterSubject();

    for ($amount = 1; $amount <= 5; $amount++) {
        recordAt($this, $user, $subjectId, $accountId, null, $amount * -1_000);
    }

    $pageOf = function (int $page) use ($user, $subjectId): array {
        /** @var list<string> $ids */
        $ids = $this->actingAs($user)
            ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?page={$page}&per_page=2")
            ->assertOk()
            ->assertJsonPath('total', 5)
            ->json('transactions.*.id');

        return $ids;
    };

    $first = $pageOf(1);
    $second = $pageOf(2);
    $third = $pageOf(3);

    expect($first)->toHaveCount(2)
        ->and($second)->toHaveCount(2)
        ->and($third)->toHaveCount(1)
        // No row appears twice across the three pages, and together they are the whole ledger.
        ->and(array_unique([...$first, ...$second, ...$third]))->toHaveCount(5);
});

/**
 * @param  array<string, string>  $query
 * @return list<int>
 */
function amountsListed(TestCase $case, User $user, string $subjectId, array $query): array
{
    /** @var list<int> $amounts */
    $amounts = $case->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?" . http_build_query($query))
        ->assertOk()
        ->json('transactions.*.amount_minor');

    sort($amounts);

    return $amounts;
}

it('narrows the ledger to one currency, and offers the currencies the others leave', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -12_000);
    recordAt($this, $user, $subjectId, $accountId, null, -3_000, [], 'EUR');

    expect(amountsListed($this, $user, $subjectId, ['currency_code' => 'EUR']))->toBe([-3_000])
        ->and(offered($this, $user, $subjectId, 'currencies_in_use'))->toBe(['EUR', 'RON'])
        // Not narrowed by itself, so switching currency is one choice rather than clear-then-choose.
        ->and(offered($this, $user, $subjectId, 'currencies_in_use', ['currency_code' => 'EUR']))->toBe(['EUR', 'RON'])
        // And narrowed by the others, so it never offers a currency with nothing under it.
        ->and(offered($this, $user, $subjectId, 'currencies_in_use', ['direction' => 'IN']))->toBe([]);
});

/**
 * The size of the amount, whichever way it went.
 *
 * The sign is the direction, which has a filter of its own. Comparing signed values would make
 * "between 100 and 500" miss every payment out, which is most of a ledger.
 */
it('narrows the ledger to an amount range, money in and out alike', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    foreach ([-50_00, -150_00, 300_00, -500_00, 900_00] as $amount) {
        recordAt($this, $user, $subjectId, $accountId, null, $amount);
    }

    expect(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '10000', 'amount_max_minor' => '50000']))
        ->toBe([-500_00, -150_00, 300_00])
        // Each bound on its own, and both inclusive.
        ->and(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '50000']))->toBe([-500_00, 900_00])
        ->and(amountsListed($this, $user, $subjectId, ['amount_max_minor' => '15000']))->toBe([-150_00, -50_00])
        // Beside the direction, it is the range of that direction alone.
        ->and(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '10000', 'direction' => 'OUT']))
        ->toBe([-500_00, -150_00]);
});

it('refuses a range it cannot read, rather than answering with an empty list', function (array $query): void {
    [$user, $subjectId] = bankFilterSubject();

    $this->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions?" . http_build_query($query))
        ->assertStatus(422);
})->with([
    'upside down' => [['amount_min_minor' => '500', 'amount_max_minor' => '100']],
    'negative' => [['amount_min_minor' => '-100']],
    'a fraction' => [['amount_max_minor' => '10.5']],
    'past the column' => [['amount_max_minor' => '99999999999999999999']],
    'not a currency' => [['currency_code' => 'eur']],
]);

it('keeps another taxpayer\'s rows out of the range and the currencies', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();
    [$stranger, $strangerSubjectId, $strangerAccountId] = bankFilterSubject();

    recordAt($this, $stranger, $strangerSubjectId, $strangerAccountId, null, -200_00, [], 'EUR');
    recordAt($this, $user, $subjectId, $accountId, null, -200_00);

    expect(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '100']))->toBe([-200_00])
        ->and(offered($this, $user, $subjectId, 'currencies_in_use'))->toBe(['RON']);
});

it('narrows by currency, amount and bank together, as one view of the ledger', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    $bank = BankFactory::new()->createOne();

    recordAt($this, $user, $subjectId, $accountId, $bank->id, -200_00, [], 'EUR');
    recordAt($this, $user, $subjectId, $accountId, $bank->id, -200_00);
    recordAt($this, $user, $subjectId, $accountId, null, -250_00, [], 'EUR');
    recordAt($this, $user, $subjectId, $accountId, $bank->id, -900_00, [], 'EUR');

    $query = ['currency_code' => 'EUR', 'bank_id' => $bank->id, 'amount_min_minor' => '10000', 'amount_max_minor' => '30000'];

    expect(amountsListed($this, $user, $subjectId, $query))->toBe([-200_00])
        // And the currencies on offer under a range and a bank, not by the currency itself.
        ->and(offered($this, $user, $subjectId, 'currencies_in_use', $query))->toBe(['EUR', 'RON']);
});

it('reads a lower bound of nothing as a bound, and an empty one as none', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -1);

    expect(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '0']))->toBe([-1])
        ->and(amountsListed($this, $user, $subjectId, ['amount_min_minor' => '', 'amount_max_minor' => '']))->toBe([-1])
        ->and(amountsListed($this, $user, $subjectId, ['amount_max_minor' => '0']))->toBe([]);
});

/**
 * How the amounts are spread, for the amount filter's histogram and slider.
 *
 * Buckets on the 1-2-5 scale, from the largest figure under the smallest amount to the first above the
 * largest, each counting the sizes from its lower edge up to its upper one — money in and out alike.
 */
it('counts the ledger\'s amounts into buckets a person could have typed', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    foreach ([-12_00, 15_00, -30_00, -150_00, 199_99] as $amount) {
        recordAt($this, $user, $subjectId, $accountId, null, $amount);
    }

    expect(histogramOf($this, $user, $subjectId))->toBe([
        ['from' => 10_00, 'to' => 20_00, 'count' => 2],
        ['from' => 20_00, 'to' => 50_00, 'count' => 1],
        ['from' => 50_00, 'to' => 100_00, 'count' => 0],
        ['from' => 100_00, 'to' => 200_00, 'count' => 2],
    ])
        // Not reshaped by a range already chosen, so the picture stays put while one is in force.
        ->and(histogramOf($this, $user, $subjectId, ['amount_min_minor' => '10000']))
        ->toBe(histogramOf($this, $user, $subjectId));
});

it('draws an amount near the top of the column without stepping past it', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -9_000_000_000_000_000_000);

    expect(histogramOf($this, $user, $subjectId))->toBe([
        ['from' => 5_000_000_000_000_000_000, 'to' => PHP_INT_MAX, 'count' => 1],
    ]);
});

it('draws nothing for a ledger with nothing in it, under the filters in force', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -12_00);

    expect(histogramOf($this, $user, $subjectId, ['currency_code' => 'EUR']))->toBe([]);
});

it('draws this taxpayer\'s amounts alone', function (): void {
    [$user, $subjectId, $accountId] = bankFilterSubject();
    [$stranger, $strangerSubjectId, $strangerAccountId] = bankFilterSubject();

    recordAt($this, $user, $subjectId, $accountId, null, -12_00);
    recordAt($this, $stranger, $strangerSubjectId, $strangerAccountId, null, -9_000_00);

    expect(histogramOf($this, $user, $subjectId))->toBe([['from' => 10_00, 'to' => 20_00, 'count' => 1]]);
});

/**
 * @param  array<string, string>  $query
 * @return list<array{from: int, to: int, count: int}>
 */
function histogramOf(TestCase $case, User $user, string $subjectId, array $query = []): array
{
    $suffix = $query === [] ? '' : '?' . http_build_query($query);

    /** @var list<array{from: int, to: int, count: int}> $histogram */
    $histogram = $case->actingAs($user)
        ->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions{$suffix}")
        ->assertOk()
        ->json('amount_histogram');

    return $histogram;
}
