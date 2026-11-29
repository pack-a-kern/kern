<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\Wallet\WalletOverviewTest;

use Illuminate\Support\Facades\Cache;
use Kern\Platform\Identity\Models\User;
use Kern\Platform\KeyManagement\SubjectDekService;
use Kern\Platform\Testing\InMemoryDekRepository;
use Kern\Platform\Testing\InMemoryKeyManagementService;
use Kern\TaxRomania\Banks\Logos\BankLogos;
use Kern\TaxRomania\Database\Factories\BankFactory;
use Kern\TaxRomania\Subjects\Enums\MembershipRole;
use Kern\TaxRomania\Subjects\Models\SubjectMembership;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Tests\TestCase;

/**
 * What the wallet overview says a taxpayer has — starting from nothing, the way a person actually
 * starts using it.
 */
beforeEach(function (): void {
    $this->app->instance(
        SubjectDekService::class,
        new SubjectDekService(new InMemoryKeyManagementService(), new InMemoryDekRepository()),
    );
});

/** @return array{0: User, 1: string, 2: string} the user, the subject, and its General account */
function startingFromNothing(): array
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

    return [$user, $subject->id, $general->id];
}

function openDeposit(TestCase $case, User $user, string $subjectId, string $generalId, int $principal, ?string $bankId = null, string $currency = 'RON'): string
{
    $id = $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/accounts", [
        'bank_id' => $bankId ?? BankFactory::new()->createOne()->id,
        'kind' => 'TERM_DEPOSIT',
        'currency_code' => $currency,
        'starts_at' => now('UTC')->toDateString(),
        'principal_minor' => $principal,
        'term_months' => 6,
        'annual_rate' => '6.0000',
        'rate_type' => 'FIXED',
        'interest_method' => 'SIMPLE',
        'payment_frequency' => 'AT_MATURITY',
        'funding_account_id' => $generalId,
    ])->assertCreated()->json('id');

    return is_string($id) ? $id : '';
}

function recordInGeneral(TestCase $case, User $user, string $subjectId, string $generalId, int $amount, string $bookedAt, string $currency = 'RON'): void
{
    $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions", [
        'account_id' => $generalId,
        'amount_minor' => $amount,
        'currency_code' => $currency,
        'booked_at' => $bookedAt,
        'description' => 'Dividende',
    ])->assertCreated();
}

/** One published BNR rate (RON per unit), with the source-document version that carries its provenance. */
function publishBnrRate(string $currency, string $date, string $rate): void
{
    $source = \Kern\Legislation\Models\OfficialSource::query()->where('code', 'BNR')->first()
        ?? \Kern\Legislation\Database\Factories\OfficialSourceFactory::new()->createOne(['code' => 'BNR']);

    $version = \Kern\Legislation\Database\Factories\SourceDocumentVersionFactory::new()->createOne([
        'content_sha256' => hash('sha256', $date . $currency),
        'raw_object_path' => "sources/bnr/{$currency}-{$date}",
    ]);

    \Kern\TaxRomania\Fx\Models\FxRate::query()->updateOrCreate(
        ['official_source_id' => $source->id, 'rate_date' => $date, 'currency_code' => $currency],
        ['multiplier' => 1, 'rate_decimal' => $rate, 'source_document_version_id' => $version->id],
    );
}

/** Money leaving General as the taxpayer's own transfer, to an account this installation does not hold. */
function transferOut(TestCase $case, User $user, string $subjectId, string $generalId, int $amount, string $bookedAt, string $currency = 'RON'): void
{
    $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions", [
        'account_id' => $generalId,
        'amount_minor' => -$amount,
        'currency_code' => $currency,
        'booked_at' => $bookedAt,
        'description' => 'Transfer',
        'category_code' => 'TRANSFER',
    ])->assertCreated();
}

/** The matching in-leg of a transfer, landing in another account this installation also holds. */
function transferIn(TestCase $case, User $user, string $subjectId, string $accountId, int $amount, string $bookedAt): void
{
    $case->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions", [
        'account_id' => $accountId,
        'amount_minor' => $amount,
        'currency_code' => 'RON',
        'booked_at' => $bookedAt,
        'description' => 'Transfer',
        'category_code' => 'TRANSFER',
    ])->assertCreated();
}

it('counts a deposit funded from General as money already had, not as General going negative', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 15_000_000)
        ->assertJsonPath('totals.holdings.general.amounts.RON', 0);
});

it('moves recorded money into a deposit instead of counting it twice', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    // 100 000 lei recorded arriving, then a 150 000 lei deposit: 150 000 in total, not 250 000.
    recordInGeneral($this, $user, $subjectId, $generalId, 10_000_000, now('UTC')->subDay()->toDateString());
    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 0)
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 15_000_000);
});

it('counts money recorded after the deposit in full', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);
    recordInGeneral($this, $user, $subjectId, $generalId, 2_000_000, now('UTC')->addDay()->toDateString());

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 2_000_000)
        // Spendable today: General and cash, never the deposit.
        ->assertJsonPath('totals.holdings.available.amounts.RON', 2_000_000);
});

it('groups running deposits by the bank they are at, largest first', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    $bt = BankFactory::new()->createOne(['name' => 'Banca Transilvania', 'bic' => 'BTRLRO22XXX']);
    $cec = BankFactory::new()->createOne(['name' => 'CEC Bank', 'bic' => 'CECEROBUXXX']);

    openDeposit($this, $user, $subjectId, $generalId, 5_000_000, $bt->id);
    openDeposit($this, $user, $subjectId, $generalId, 7_000_000, $bt->id);
    openDeposit($this, $user, $subjectId, $generalId, 3_000_000, $cec->id);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonCount(2, 'banks')
        ->assertJsonPath('banks.0.name', 'Banca Transilvania')
        ->assertJsonPath('banks.0.code', 'BTRL')
        ->assertJsonPath('banks.0.deposit_count', 2)
        ->assertJsonPath('banks.0.principal.RON', 12_000_000)
        // Each bank's share of every running deposit, divided by the server, as a decimal.
        ->assertJsonPath('banks.0.share', '0.8000')
        ->assertJsonPath('banks.1.name', 'CEC Bank')
        ->assertJsonPath('banks.1.share', '0.2000');
});

it('gives each bank its logo’s address, where this installation has one', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    $bt = BankFactory::new()->createOne(['name' => 'Banca Transilvania', 'bic' => 'BTRLRO22XXX']);
    $cec = BankFactory::new()->createOne(['name' => 'CEC Bank', 'bic' => 'CECEROBUXXX']);
    openDeposit($this, $user, $subjectId, $generalId, 7_000_000, $bt->id);
    openDeposit($this, $user, $subjectId, $generalId, 3_000_000, $cec->id);

    $folder = sys_get_temp_dir() . '/kern-overview-logos-' . bin2hex(random_bytes(6));
    mkdir($folder . '/RO', 0o755, true);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>';
    file_put_contents($folder . '/RO/BTRLRO22.svg', $svg);
    config(['banks.logos.path' => $folder]);
    Cache::forget(BankLogos::CACHE_KEY);

    try {
        $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
            ->assertJsonPath('banks.0.logo_url', "/api/v1/banks/{$bt->id}/logo?v=" . substr(sha1($svg), 0, 12))
            ->assertJsonPath('banks.1.logo_url', null);
    } finally {
        unlink($folder . '/RO/BTRLRO22.svg');
        rmdir($folder . '/RO');
        rmdir($folder);
    }
});

it('lists neither a deposit’s funding nor a cash holding among transactions', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);
    $this->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/accounts", [
        'display_name' => 'Seif',
        'kind' => 'CASH',
        'currency_code' => 'EUR',
        'holding_amount_minor' => 5_000_000,
    ])->assertCreated();
    recordInGeneral($this, $user, $subjectId, $generalId, 1_000, now('UTC')->toDateString());

    // Only the one movement a person decides anything about.
    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/transactions")->assertOk()
        ->assertJsonCount(1, 'transactions')
        ->assertJsonPath('transactions.0.description', 'Dividende');
});

it('lists deposits first, then cash, then other accounts by name, and General last', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    foreach (['Zeta broker', 'Alpha broker'] as $name) {
        $this->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/accounts", [
            'display_name' => $name,
            'kind' => 'OTHER',
            'currency_code' => 'RON',
        ])->assertCreated();
    }

    $this->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/accounts", [
        'display_name' => 'Seif',
        'kind' => 'CASH',
        'currency_code' => 'EUR',
        'holding_amount_minor' => 5_000_000,
    ])->assertCreated();
    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);

    /** @var list<array{kind: string, display_name: string}> $accounts */
    $accounts = $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/accounts")->assertOk()->json('accounts');

    // By decrypted name — the order used to follow the ciphertext, which is no order at all.
    expect(array_column($accounts, 'kind'))->toBe(['TERM_DEPOSIT', 'CASH', 'OTHER', 'OTHER', 'GENERAL'])
        ->and([$accounts[2]['display_name'], $accounts[3]['display_name']])->toBe(['Alpha broker', 'Zeta broker']);
});

it('counts money lent as owed until it is paid back, and never as money had', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    $record = function (int $amount, string $category) use ($user, $subjectId, $generalId): void {
        $this->actingAs($user)->postJson("/api/v1/subjects/{$subjectId}/wallet/transactions", [
            'account_id' => $generalId,
            'amount_minor' => $amount,
            'currency_code' => 'RON',
            'booked_at' => now('UTC')->toDateString(),
            'description' => 'Împrumut',
            'category_code' => $category,
        ])->assertCreated();
    };

    $record(-5_000_000, 'LOAN');
    $record(2_000_000, 'LOAN_REPAYMENT');
    // Borrowed, not lent: money this taxpayer owes, not money owed to them.
    $record(1_000_000, 'LOAN');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.owed_to_me.amounts.RON', 3_000_000)
        // Lent out of money never recorded arriving: General is what was recorded, below zero.
        ->assertJsonPath('totals.holdings.general.amounts.RON', -2_000_000);
});

it('keeps money transferred to an account it does not hold', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    recordInGeneral($this, $user, $subjectId, $generalId, 30_000_000, '2026-01-10');
    transferOut($this, $user, $subjectId, $generalId, 20_000_000, '2026-01-20');

    // The money left General and landed nowhere this records, which is not the same as being spent.
    // Counting only the end that is written down lost it: "what you have" fell by twenty million
    // that the taxpayer still has, in an account at another bank.
    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 10_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts.RON', 20_000_000)
        // Reachable, unlike a deposit: it is in an account, just not one described here.
        ->assertJsonPath('totals.holdings.available.amounts.RON', 30_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 30_000_000)
        // On the dashboard the money held elsewhere is General's: one part, all of the whole.
        ->assertJsonPath('totals.breakdown.1.group', 'general')
        ->assertJsonPath('totals.breakdown.1.amounts.RON', 30_000_000)
        ->assertJsonPath('totals.breakdown.1.share', '1.0000')
        ->assertJsonPath('totals.breakdown.0.group', 'deposits')
        ->assertJsonPath('totals.breakdown.0.share', '0.0000');
});

it('nets transfers back in against transfers out, holding only what stayed away', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    // 300 000 in, 200 000 moved out to an untracked account, 120 000 of it moved back — so 80 000 is
    // still away. Both legs are plain transfers on the same account, as an imported statement writes
    // them; the in-leg already lifted the balance, so only the net 80 000 is "out of reach".
    recordInGeneral($this, $user, $subjectId, $generalId, 30_000_000, '2026-01-10');
    transferOut($this, $user, $subjectId, $generalId, 20_000_000, '2026-01-20');
    transferIn($this, $user, $subjectId, $generalId, 12_000_000, '2026-02-05');

    // Balance is 220 000 (300 − 200 + 120); 80 000 sits elsewhere; the whole is still 300 000, never
    // 420 000 as counting the gross out-leg on top of the returned money would make it.
    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 22_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts.RON', 8_000_000)
        ->assertJsonPath('totals.holdings.available.amounts.RON', 30_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 30_000_000);
});

it('holds nothing out of reach when every transfer out comes back', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    // Money moved out and fully returned — churn, not a change in what is held.
    recordInGeneral($this, $user, $subjectId, $generalId, 30_000_000, '2026-01-10');
    transferOut($this, $user, $subjectId, $generalId, 20_000_000, '2026-01-20');
    transferIn($this, $user, $subjectId, $generalId, 20_000_000, '2026-02-05');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 30_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts', [])
        ->assertJsonPath('totals.net_worth.amount_minor', 30_000_000);
});

it('does not count a deposit’s own funding as money held elsewhere', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    recordInGeneral($this, $user, $subjectId, $generalId, 30_000_000, '2026-01-10');
    openDeposit($this, $user, $subjectId, $generalId, 20_000_000);

    // A funding transfer and a transfer to another bank are written identically — same category,
    // same direction — and only the link the deposit keeps tells them apart. Without it this would
    // hold the same twenty million twice: once as the deposit, once as money moved away.
    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 20_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts', [])
        ->assertJsonPath('totals.net_worth.amount_minor', 30_000_000);
});

it('counts a transfer out as money still kept, even with no income recorded before it', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    // Nothing recorded first. An account can't send money it never had, so the transfer is itself proof
    // the money was there — it landed in the taxpayer's other bank, not nowhere. Lift General back up by
    // what the transfer took, and hold the money out of reach, instead of letting the two cancel to
    // nothing and losing it (the same reasoning as a deposit funded from an empty account).
    transferOut($this, $user, $subjectId, $generalId, 20_000_000, '2026-01-20');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 0)
        ->assertJsonPath('totals.holdings.internal.amounts.RON', 20_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 20_000_000)
        // The money is accounted for now, so it is no longer flagged as records starting short.
        ->assertJsonPath('totals.records_short_from', null);
});

it('does not count money moved to another bank twice when a deposit is later funded from nothing recorded', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    // 10M comes in and is moved to the taxpayer's other bank — that 10M is "out of reach". Later two
    // 10M deposits are funded though the records show nothing arriving to fund them, so each is lifted as
    // money that must have been there. But the records can't show the out-of-reach money coming back to
    // fund a deposit, so the same 10M could be both "in the other bank" and "a deposit's principal".
    // The funding lift draws the out-of-reach pile down so it is never counted on both sides.
    recordInGeneral($this, $user, $subjectId, $generalId, 10_000_000, '2026-01-10');
    transferOut($this, $user, $subjectId, $generalId, 10_000_000, '2026-01-20');
    openDeposit($this, $user, $subjectId, $generalId, 10_000_000);
    openDeposit($this, $user, $subjectId, $generalId, 10_000_000);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 20_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts.RON', 0)
        ->assertJsonPath('totals.net_worth.amount_minor', 20_000_000);
});

it('counts deposits funded through another bank without doubling, even with no income at all', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    // No income ever: money is moved out to another bank twice (building the out-of-reach pile) and two
    // deposits are funded from money the records never show arriving. Transfers and fundings alike are
    // lifted as money that was there, and the funding lift draws the out-of-reach pile down — so the
    // whole is the two deposits, not the deposits plus a phantom copy of the transferred money.
    transferOut($this, $user, $subjectId, $generalId, 10_000_000, '2026-01-10');
    openDeposit($this, $user, $subjectId, $generalId, 10_000_000);
    transferOut($this, $user, $subjectId, $generalId, 10_000_000, '2026-03-10');
    openDeposit($this, $user, $subjectId, $generalId, 10_000_000);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 20_000_000)
        ->assertJsonPath('totals.holdings.internal.amounts.RON', 0)
        ->assertJsonPath('totals.net_worth.amount_minor', 20_000_000);
});

it('leaves an account below zero when its records start after money was already there', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    // A statement that spends more than it brings in: nothing proves what paid for the difference,
    // so it is not guessed — the account says where its records start instead.
    recordInGeneral($this, $user, $subjectId, $generalId, -10_000_000, '2026-01-10');
    recordInGeneral($this, $user, $subjectId, $generalId, 3_000_000, '2026-01-20');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', -7_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', -7_000_000)
        ->assertJsonPath('totals.records_short_from', '2026-01-10');
});

it('comes right by itself once the earlier records are imported', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    recordInGeneral($this, $user, $subjectId, $generalId, -10_000_000, '2026-01-10');
    // The year before, imported afterwards.
    recordInGeneral($this, $user, $subjectId, $generalId, 25_000_000, '2025-06-01');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', 15_000_000)
        ->assertJsonPath('totals.records_short_from', null);
});

it('lifts an account by what funded a deposit, never by other spending the same day', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    openDeposit($this, $user, $subjectId, $generalId, 15_000_000);
    recordInGeneral($this, $user, $subjectId, $generalId, -1_000_000, now('UTC')->toDateString());

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.RON', -1_000_000)
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 15_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 14_000_000);
});

it('funds a foreign-currency deposit from money held in another currency, not by inventing it', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    $today = now('UTC')->toDateString();
    $before = now('UTC')->subDay()->toDateString();
    publishBnrRate('USD', $today, '4.0000');
    publishBnrRate('EUR', $today, '5.0000');

    // 1 000 000.00 USD recorded, then a 500 000.00 EUR deposit opened from General. The EUR
    // (2 500 000 RON = 625 000 USD at the day's rate) comes out of the USD, never added on top: the
    // USD falls to 375 000 and the whole is still worth the 4 000 000 RON the USD alone was.
    recordInGeneral($this, $user, $subjectId, $generalId, 100_000_000, $before, 'USD');
    openDeposit($this, $user, $subjectId, $generalId, 50_000_000, null, 'EUR');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.USD', 37_500_000)
        ->assertJsonPath('totals.holdings.deposits.amounts.EUR', 50_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 400_000_000);
});

it('drains every currency pocket, held and out of reach, to fund a deposit larger than any one', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();
    $today = now('UTC')->toDateString();
    $before = now('UTC')->subDay()->toDateString();
    publishBnrRate('USD', $today, '4.0000');
    publishBnrRate('EUR', $today, '5.0000');

    // 100 000 USD kept and 100 000 USD moved to another bank — 200 000 USD (800 000 RON) in all — then a
    // 250 000 EUR deposit (1 250 000 RON) opened from it. More than either pocket, and more than both: so
    // both go to zero and the rest comes from outside the records, the total resting on the deposit.
    recordInGeneral($this, $user, $subjectId, $generalId, 20_000_000, $before, 'USD');
    transferOut($this, $user, $subjectId, $generalId, 10_000_000, $before, 'USD');
    openDeposit($this, $user, $subjectId, $generalId, 25_000_000, null, 'EUR');

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        ->assertJsonPath('totals.holdings.general.amounts.USD', 0)
        ->assertJsonPath('totals.holdings.internal.amounts.USD', 0)
        ->assertJsonPath('totals.holdings.deposits.amounts.EUR', 25_000_000)
        ->assertJsonPath('totals.net_worth.amount_minor', 125_000_000);
});

it('funds a deposit from a sibling account recorded the same day, whatever order the rows arrive in', function (): void {
    [$user, $subjectId, $generalId] = startingFromNothing();

    // A second stream account holding 10 000.00 RON, recorded the SAME day the deposit is opened, with
    // General empty. The funding must come out of the sibling's end-of-day balance — not be left lifted
    // because that row happened to be read after the funding — so the figure is the same on either
    // database and run to run.
    $other = FinancialAccount::create([
        'tax_subject_id' => $subjectId,
        'kind' => AccountKind::OTHER,
        'display_name_ciphertext' => 'Brokerul',
        'currency_code' => 'RON',
        'source' => RecordSource::MANUAL,
    ]);
    recordInGeneral($this, $user, $subjectId, $other->id, 1_000_000, now('UTC')->toDateString());
    openDeposit($this, $user, $subjectId, $generalId, 600_000);

    $this->actingAs($user)->getJson("/api/v1/subjects/{$subjectId}/wallet/overview")->assertOk()
        // 6 000.00 of the sibling's 10 000.00 went into the deposit; 4 000.00 is left.
        ->assertJsonPath('totals.holdings.other.amounts.RON', 400_000)
        ->assertJsonPath('totals.holdings.deposits.amounts.RON', 600_000)
        // Still 10 000.00 in all — the deposit did not conjure 6 000.00 out of nothing.
        ->assertJsonPath('totals.net_worth.amount_minor', 1_000_000);
});
