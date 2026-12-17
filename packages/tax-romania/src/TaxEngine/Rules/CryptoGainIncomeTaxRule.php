<?php

declare(strict_types=1);

namespace Kern\TaxRomania\TaxEngine\Rules;

use Kern\Platform\Money\CurrencyCode;
use Kern\TaxRomania\TaxEngine\Attributes\TaxRule as TaxRuleAttribute;
use Kern\TaxRomania\TaxEngine\Contracts\TaxRuleContract;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\CalculationStep;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\CalculationTrace;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxRuleInput;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxRuleOutcome;
use Kern\TaxRomania\TaxEngine\Enums\RoundingMode;
use Kern\TaxRomania\TaxEngine\ValueObjects\Money;

/**
 * Income tax on gains from transfers of virtual currency.
 *
 * Self-declared, like rent and unlike a bank's interest: no exchange withholds Romanian tax, so the
 * figure is computed here and owed by the taxpayer.
 *
 * ## What a fact must already contain
 *
 * The *gain*, not the proceeds. A disposal's gain is proceeds minus the acquisition cost of what was
 * disposed of, and which cost that is depends on an inventory method applied across every earlier
 * purchase — which is bookkeeping over a portfolio, not arithmetic over one year's facts, and cannot be
 * done inside a rule that may not query anything. So whatever produces the fact computes the gain and
 * this taxes it. A fact whose gross is proceeds would produce a figure far too large, which is why
 * `subtypeCode` exists to distinguish them and why the producer's test is the one that matters here.
 *
 * ## What this deliberately does not do
 *
 * The law exempts small gains — a per-disposal threshold, and a yearly total below which nothing is
 * owed. **No approved parameter holds either number**, and `docs/AGENTS.md` rule 3 forbids inventing a
 * fiscal mapping in code, so this applies the rate to what it is given and nothing else. Adding the
 * exemption is a parameter to approve and two lines here — not a literal somebody remembers.
 */
#[TaxRuleAttribute(
    code: 'RO.PF.INCOME_TAX.CRYPTO_GAIN',
    version: '1.0.0',
    categories: [CryptoGainIncomeTaxRule::CATEGORY],
    parameters: [CryptoGainIncomeTaxRule::RATE],
)]
final class CryptoGainIncomeTaxRule implements TaxRuleContract
{
    public const string CATEGORY = 'CRYPTO_GAIN';

    public const string RATE = 'RO.INCOME_TAX.RATE';


    public function evaluate(TaxRuleInput $input): TaxRuleOutcome
    {
        $rate = $input->parameters->get(self::RATE)->asDecimalRate();

        // Only crypto gains. The assessor hands every rule the whole year, for `CassOtherIncomeRule`'s
        // sake; a rule about one category has to pick its own out, or it taxes a dividend as a crypto gain.
        $gains = Money::zero(CurrencyCode::BASE);
        $counted = 0;

        $factIds = [];


        foreach ($input->facts as $fact) {
            if ($fact->categoryCode !== self::CATEGORY) {
                continue;
            }

            $gains = $gains->add($fact->grossAmountRon);
            $counted++;
            $factIds[] = $fact->id;
        }

        /*
         * A loss-making year is not a negative tax. Gains and losses offset within the year — which the
         * producer has already done by the time these facts exist — and a total at or below zero owes
         * nothing rather than generating a credit.
         */
        $base = $gains->isPositive() ? $gains : Money::zero(CurrencyCode::BASE);
        $tax = $base->multipliedByDecimal($rate, RoundingMode::HALF_UP);

        $trace = new CalculationTrace(
            ruleCode: $input->ruleVersion->ruleCode,
            ruleVersion: $input->ruleVersion->semanticVersion,
            inputs: [
                'net_gains' => $gains->toString(),
                'taxable_base' => $base->toString(),
                'rate' => $rate->toString(),
            ],
            steps: [
                new CalculationStep(
                    operation: 'sum_gains',
                    detail: ['fact_count' => (string) $counted],
                    result: $gains->toString(),
                ),
                new CalculationStep(
                    operation: 'floor_at_zero',
                    detail: ['was_negative' => $gains->isNegative() ? 'true' : 'false'],
                    result: $base->toString(),
                ),
                new CalculationStep(
                    operation: 'multiply_by_rate',
                    detail: ['rate' => $rate->toString()],
                    result: $tax->toString(),
                ),
            ],
            sourceRefs: $input->ruleVersion->sourceSectionIds,
            factIds: $factIds,
            result: $tax->toString(),
        );

        return new TaxRuleOutcome(
            taxCode: $input->ruleVersion->taxCode,
            categoryCode: self::CATEGORY,
            taxableBase: $base,
            rate: $rate,
            tax: $tax,
            explanationKey: 'tax.ro.pf.income_tax.crypto_gain',
            trace: $trace,
        );
    }
}
