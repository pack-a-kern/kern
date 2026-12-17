<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\TaxEngine\AssessmentIncomeSourcesTest;

use Illuminate\Support\Facades\Artisan;
use Kern\Platform\Identity\Models\User;
use Kern\TaxRomania\Database\Factories\FinancialAccountFactory;
use Kern\TaxRomania\TaxEngine\Actions\AssessFiscalYear;
use Kern\TaxRomania\TaxEngine\Models\TaxAssessmentLine;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;
use Kern\TaxRomania\Wallet\Queries\IncomeSources;

/**
 * What a year's assessed income is made of (`ShowAssessmentIncomeSourcesController`): each kind by payer and
 * account, exactly the amounts the lines' rules counted, each payment once.
 */
beforeEach(function (): void {
    seedRuleParameters();
    Artisan::call('kern:tax:register-rules');
});

function receive(FinancialAccount $account, string $payer, string $category, int $amountMinor, string $bookedAt = '2026-03-10'): TransactionSplit
{
    $transaction = FinancialTransaction::query()->create([
        'tax_subject_id' => $account->tax_subject_id,
        'account_id' => $account->id,
        'booked_at' => $bookedAt,
        'amount_minor' => $amountMinor,
        'currency_code' => 'RON',
        'description_ciphertext' => 'payment',
        'counterparty_ciphertext' => $payer,
        'classification_status' => TransactionClassificationStatus::CLASSIFIED,
        'source' => RecordSource::MANUAL,
    ]);

    return TransactionSplit::query()->create([
        'tax_subject_id' => $account->tax_subject_id,
        'transaction_id' => $transaction->id,
        'amount_minor' => $amountMinor,
        'category_code' => $category,
    ]);
}

function sourcesUrl(string $subjectId): string
{
    return "/api/v1/subjects/{$subjectId}/tax/assessments/sources?fiscal_year=2026";
}

it('names each kind of income by payer and account, each payment once however many lines counted it', function (): void {
    $subject = assessableSubject();
    $broker = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id, 'display_name_ciphertext' => 'Broker']);
    $bank = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id, 'display_name_ciphertext' => 'Current']);

    receive($broker, 'Exemplu SA', 'DIVIDENDS', 2_000_000);
    // The same payer typed differently on another statement line is still one row.
    receive($broker, 'EXEMPLU SA', 'DIVIDENDS', 1_000_000, '2026-09-10');
    receive($bank, 'Banca Exemplu', 'DIVIDENDS_INTEREST', 300_000);
    // Rent is taxed on its own line and counted again for the health contribution: still one payment here.
    receive($bank, 'Chiriaș Exemplu', 'RENT', 900_000);

    app(AssessFiscalYear::class)($subject->id, 2026);

    /** @var array{sources: list<array<string, mixed>>} $answer */
    $answer = $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertOk()->json();

    expect($answer['sources'])->toHaveCount(3)
        ->and($answer['sources'][0])->toMatchArray([
            'category_code' => 'DIVIDENDS',
            'payer' => 'Exemplu SA',
            'account_name' => 'Broker',
            'count' => 2,
            'ron_minor' => 3_000_000,
        ])
        ->and($answer['sources'][1])->toMatchArray([
            'category_code' => 'DIVIDENDS_INTEREST',
            'payer' => 'Banca Exemplu',
            'account_name' => 'Current',
            'count' => 1,
            'ron_minor' => 300_000,
        ])
        ->and($answer['sources'][2])->toMatchArray([
            'category_code' => 'RENT',
            'payer' => 'Chiriaș Exemplu',
            'count' => 1,
            'ron_minor' => 900_000,
        ]);

    // The ids stay behind: the screen asks for them by name, here.
    /** @var list<array{trace: array<string, mixed>}> $lines */
    $lines = $this->actingAs(subjectOwner())
        ->getJson("/api/v1/subjects/{$subject->id}/tax/assessments?fiscal_year=2026")
        ->json('assessment.lines');

    foreach ($lines as $line) {
        expect($line['trace'])->not->toHaveKey('fact_ids');
    }
});

it('still counts an amount whose transaction has since been deleted, and says so', function (): void {
    $subject = assessableSubject();
    $account = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id]);
    $split = receive($account, 'Exemplu SA', 'DIVIDENDS', 400_000);

    app(AssessFiscalYear::class)($subject->id, 2026);
    $split->delete();

    /** @var array{sources: list<array<string, mixed>>} $answer */
    $answer = $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertOk()->json();

    expect($answer['sources'][0])->toMatchArray(['payer' => null, 'account_id' => null, 'ron_minor' => 400_000]);
});

it('counts every payment of a year larger than one batch of ids', function (): void {
    $subject = assessableSubject();
    $account = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id]);

    foreach (range(1, IncomeSources::BATCH + 1) as $ignored) {
        receive($account, 'Exemplu SA', 'DIVIDENDS', 100);
    }

    app(AssessFiscalYear::class)($subject->id, 2026);

    /** @var array{sources: list<array<string, mixed>>} $answer */
    $answer = $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertOk()->json();

    expect($answer['sources'])->toHaveCount(1)
        ->and($answer['sources'][0])->toMatchArray([
            'payer' => 'Exemplu SA',
            'count' => IncomeSources::BATCH + 1,
            'ron_minor' => (IncomeSources::BATCH + 1) * 100,
        ]);
});

it('answers null for a year computed before lines recorded what they counted', function (): void {
    $subject = assessableSubject();
    $account = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id]);
    receive($account, 'Exemplu SA', 'DIVIDENDS', 400_000);
    app(AssessFiscalYear::class)($subject->id, 2026);

    $line = TaxAssessmentLine::query()->where('category_code', 'OTHER_INCOME')->firstOrFail();
    $trace = $line->calculation_trace_json;
    unset($trace['fact_ids']);
    $line->forceFill(['calculation_trace_json' => $trace])->save();

    $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertOk()->assertExactJson(['sources' => null]);
});

it('finds nothing for a year never assessed', function (): void {
    $subject = assessableSubject();

    $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertNotFound();
});

it('shows one taxpayer\'s payers to nobody outside that taxpayer', function (): void {
    $subject = assessableSubject();
    $account = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id]);
    receive($account, 'Exemplu SA', 'DIVIDENDS', 400_000);
    app(AssessFiscalYear::class)($subject->id, 2026);

    $stranger = User::factory()->create();
    $response = $this->actingAs($stranger)->getJson(sourcesUrl($subject->id));

    expect($response->status())->toBeIn([403, 404])
        ->and($response->getContent())->not->toContain('Exemplu');
});
