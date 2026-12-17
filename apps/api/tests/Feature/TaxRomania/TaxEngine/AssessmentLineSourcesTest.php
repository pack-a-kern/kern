<?php

declare(strict_types=1);

namespace Tests\Feature\TaxRomania\TaxEngine\AssessmentLineSourcesTest;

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

/**
 * What one assessment line's income is made of (`ShowAssessmentLineSourcesController`): each kind by payer and
 * account, exactly the amounts the line's rule counted.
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

function sourcesUrl(string $subjectId, string $taxCode = 'CASS', string $categoryCode = 'OTHER_INCOME'): string
{
    return "/api/v1/subjects/{$subjectId}/tax/assessments/sources?fiscal_year=2026&tax_code={$taxCode}&category_code={$categoryCode}";
}

it('names each kind of income by payer and account, adding up to the line it explains', function (): void {
    $subject = assessableSubject();
    $broker = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id, 'display_name_ciphertext' => 'Broker']);
    $bank = FinancialAccountFactory::new()->createOne(['tax_subject_id' => $subject->id, 'display_name_ciphertext' => 'Current']);

    receive($broker, 'Exemplu SA', 'DIVIDENDS', 2_000_000);
    // The same payer typed differently on another statement line is still one row.
    receive($broker, 'EXEMPLU SA', 'DIVIDENDS', 1_000_000, '2026-09-10');
    receive($bank, 'Banca Exemplu', 'DIVIDENDS_INTEREST', 300_000);
    // Independent income has its own contribution: not part of this line, so not in its table.
    receive($bank, 'Client Exemplu', 'FREELANCE', 500_000);

    app(AssessFiscalYear::class)($subject->id, 2026);

    /** @var array{sources: list<array{ron_minor: int}&array<string, mixed>>} $answer */
    $answer = $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertOk()->json();

    expect($answer['sources'])->toHaveCount(2)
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
        ]);

    // The very figure the screen shows as the line's income.
    /** @var list<array{category_code: string, income_minor: int, trace: array<string, mixed>}> $lines */
    $lines = $this->actingAs(subjectOwner())
        ->getJson("/api/v1/subjects/{$subject->id}/tax/assessments?fiscal_year=2026")
        ->json('assessment.lines');
    $line = collect($lines)->firstWhere('category_code', 'OTHER_INCOME');
    expect($line)->not->toBeNull();
    assert($line !== null);

    expect($line['income_minor'])->toBe(array_sum(array_column($answer['sources'], 'ron_minor')))
        // The ids stay behind: the screen asks for them by name, here.
        ->and($line['trace'])->not->toHaveKey('fact_ids');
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

it('answers null for a line computed before lines recorded what they counted', function (): void {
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

it('finds nothing for a year never assessed or a line it does not have', function (): void {
    $subject = assessableSubject();
    $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id))->assertNotFound();

    app(AssessFiscalYear::class)($subject->id, 2026);
    $this->actingAs(subjectOwner())->getJson(sourcesUrl($subject->id, 'CASS', 'NOT_A_CATEGORY'))->assertNotFound();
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
