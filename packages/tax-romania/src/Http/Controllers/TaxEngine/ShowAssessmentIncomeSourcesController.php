<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\TaxEngine;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\TaxRomania\TaxEngine\Actions\BuildTaxFactsFromLedger;
use Kern\TaxRomania\TaxEngine\Models\TaxAssessment;
use Kern\TaxRomania\TaxEngine\Models\TaxAssessmentLine;
use Kern\TaxRomania\TaxEngine\Models\TaxFact;
use Kern\TaxRomania\TaxEngine\Services\FiscalYears;
use Kern\TaxRomania\Wallet\Queries\IncomeSources;

/**
 * `GET .../tax/assessments/sources?fiscal_year=…` — what the year's assessed income is made of: each kind of
 * income by who paid it and into which account, with how many payments and their RON.
 *
 * Exactly the amounts the lines' rules counted, read from the ids their traces recorded rather than chosen
 * again here — a filter repeated in a second place is a second place for the law to change. A payment two
 * lines both counted (rent is taxed and also owes health contribution) is one payment here. A year whose
 * lines were computed before rules recorded them answers `sources: null`, and the screen offers to recompute.
 *
 * No step-up, like the assessment it explains: it reads figures already recorded. The payer and the account
 * are decrypted for the taxpayer the request is scoped to and no other.
 */
final class ShowAssessmentIncomeSourcesController
{
    public function __invoke(Request $request, string $subject, FiscalYears $years, IncomeSources $ledger): JsonResponse
    {
        $data = $request->validate(['fiscal_year' => $years->rule()]);

        $assessment = TaxAssessment::query()
            ->where('tax_subject_id', $subject)
            ->where('fiscal_year', (int) $data['fiscal_year'])
            ->firstOrFail();

        $factIds = [];

        foreach (TaxAssessmentLine::query()->where('assessment_id', $assessment->id)->get(['calculation_trace_json']) as $line) {
            $counted = $line->calculation_trace_json['fact_ids'] ?? null;

            if (! is_array($counted)) {
                return response()->json(['sources' => null]);
            }

            foreach (array_filter($counted, is_string(...)) as $id) {
                $factIds[$id] = true;
            }
        }

        // In batches, for the reason the ledger lookup below gives: a year can hold thousands of payments.
        $facts = collect(array_chunk(array_keys($factIds), IncomeSources::BATCH))->flatMap(
            static fn (array $batch) => TaxFact::query()
                ->where('tax_subject_id', $subject)
                ->whereKey($batch)
                ->get(['id', 'tax_subject_id', 'category_code', 'source_type', 'source_id', 'ron_amount_minor']),
        );

        /** @var list<string> $splitIds */
        $splitIds = $facts->where('source_type', BuildTaxFactsFromLedger::SOURCE_TYPE)->pluck('source_id')->values()->all();
        $origins = $ledger->of($splitIds);

        /** @var array<string, array{category_code: string, payer: string|null, instrument: string|null, account_id: string|null, account_name: string|null, account_kind: string|null, count: int, ron_minor: int}> $groups */
        $groups = [];

        /** @var TaxFact $fact */
        foreach ($facts as $fact) {
            $origin = $fact->source_type === BuildTaxFactsFromLedger::SOURCE_TYPE ? ($origins[$fact->source_id] ?? null) : null;

            // One payer however its name was typed on each statement line: the same company in capitals on
            // one and not on another is still one row. With no payer, each bond or share is a row of its own.
            $key = implode("\0", [
                $fact->category_code,
                mb_strtolower($origin['payer'] ?? ''),
                ($origin['payer'] ?? null) === null ? ($origin['instrument'] ?? '') : '',
                $origin['account_id'] ?? '',
            ]);

            $groups[$key] ??= [
                'category_code' => $fact->category_code,
                'payer' => $origin['payer'] ?? null,
                'instrument' => $origin['instrument'] ?? null,
                'account_id' => $origin['account_id'] ?? null,
                'account_name' => $origin['account_name'] ?? null,
                'account_kind' => $origin['account_kind'] ?? null,
                'count' => 0,
                'ron_minor' => 0,
            ];

            $groups[$key]['count']++;
            $groups[$key]['ron_minor'] += $fact->ron_amount_minor;
        }

        // By kind, then the largest first: the list is read for what most of the figure is.
        usort($groups, static fn (array $a, array $b): int => [$a['category_code'], $b['ron_minor']] <=> [$b['category_code'], $a['ron_minor']]);

        return response()->json(['sources' => $groups]);
    }
}
