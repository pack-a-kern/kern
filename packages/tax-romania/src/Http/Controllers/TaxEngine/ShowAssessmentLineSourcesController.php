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
 * `GET .../tax/assessments/sources?fiscal_year=…&tax_code=…&category_code=…` — what one line's income is
 * made of: each kind of income by who paid it and into which account, with how many payments and their RON.
 *
 * Exactly the amounts the line's rule counted, read from the ids its trace recorded rather than chosen again
 * here, so the rows always add up to the line's own "your income" — a filter repeated in a second place is a
 * second place for the law to change. A line computed before rules recorded them answers `sources: null`, and
 * the screen offers to recompute the year.
 *
 * No step-up, like the assessment it explains: it reads figures already recorded. The payer and the account
 * are decrypted for the taxpayer the request is scoped to and no other.
 */
final class ShowAssessmentLineSourcesController
{
    /** Longer than any tax or category code, short enough that a request cannot ask about a paragraph. */
    private const int CODE_LENGTH = 64;

    public function __invoke(Request $request, string $subject, FiscalYears $years, IncomeSources $ledger): JsonResponse
    {
        $data = $request->validate([
            'fiscal_year' => $years->rule(),
            'tax_code' => ['required', 'string', 'max:' . self::CODE_LENGTH],
            'category_code' => ['required', 'string', 'max:' . self::CODE_LENGTH],
        ]);

        $assessment = TaxAssessment::query()
            ->where('tax_subject_id', $subject)
            ->where('fiscal_year', (int) $data['fiscal_year'])
            ->firstOrFail();

        $line = TaxAssessmentLine::query()
            ->where('assessment_id', $assessment->id)
            ->where('tax_code', (string) $data['tax_code'])
            ->where('category_code', (string) $data['category_code'])
            ->firstOrFail();

        $factIds = $line->calculation_trace_json['fact_ids'] ?? null;

        if (! is_array($factIds)) {
            return response()->json(['sources' => null]);
        }

        $facts = TaxFact::query()
            ->where('tax_subject_id', $subject)
            ->whereKey(array_values(array_filter($factIds, is_string(...))))
            ->get(['id', 'tax_subject_id', 'category_code', 'source_type', 'source_id', 'ron_amount_minor']);

        /** @var list<string> $splitIds */
        $splitIds = $facts->where('source_type', BuildTaxFactsFromLedger::SOURCE_TYPE)->pluck('source_id')->values()->all();
        $origins = $ledger->of($splitIds);

        /** @var array<string, array{category_code: string, payer: string|null, account_id: string|null, account_name: string|null, account_kind: string|null, count: int, ron_minor: int}> $groups */
        $groups = [];

        /** @var TaxFact $fact */
        foreach ($facts as $fact) {
            $origin = $fact->source_type === BuildTaxFactsFromLedger::SOURCE_TYPE ? ($origins[$fact->source_id] ?? null) : null;

            // One payer however its name was typed on each statement line: the same company in capitals on
            // one and not on another is still one row.
            $key = implode("\0", [
                $fact->category_code,
                mb_strtolower($origin['payer'] ?? ''),
                $origin['account_id'] ?? '',
            ]);

            $groups[$key] ??= [
                'category_code' => $fact->category_code,
                'payer' => $origin['payer'] ?? null,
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
