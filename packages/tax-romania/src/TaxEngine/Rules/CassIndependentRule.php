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
use Kern\TaxRomania\TaxEngine\Exceptions\InvalidParameterValueShapeException;
use Kern\TaxRomania\TaxEngine\ValueObjects\Money;
use Kern\TaxRomania\TaxEngine\ValueObjects\WageThresholds;

/**
 * Health contribution on income from independent activity.
 *
 * ## Not a step — a floor and a cap
 *
 * `RO.CASS.INDEPENDENT_BASE_WAGES` is `{"floor": 6, "cap": 72}`, and that is a different mechanism from the one
 * {@see CassOtherIncomeRule} implements. There the contribution is a percentage of whichever threshold the
 * income *reached*, so seven minimum wages and eleven pay the same. Here the income itself is the base, held
 * between a minimum and a maximum: earn less than the floor and you pay on the floor, earn more than the cap and
 * you pay on the cap, and in between you pay on what you earned.
 *
 * Conflating the two is not an approximation, it is a different answer — which is what happened while freelance
 * income was being summed into the other-income thresholds, and why that rule now excludes it.
 *
 * The cap moves: 60 wages in 2025, 72 in 2026. Which is the point of it being a parameter.
 *
 * ## 2023 was a step
 *
 * For 2023 the law set this base the other way — the level the income reached, 6, 12 or 24 minimum wages — and
 * the parameter holds that year as `{"wages": [6, 12, 24]}`. The shape stored for the year decides which
 * mechanism reads it; refusing 2023 for not being a floor and a cap was refusing the law of that year.
 *
 * ## The floor applies to income, not to its absence
 *
 * No independent income at all owes nothing — the floor is a minimum base for somebody who had income, not a
 * charge for having none. A person with no such activity is not a person who earned under the floor.
 */
#[TaxRuleAttribute(
    code: 'RO.PF.CASS.INDEPENDENT',
    version: '1.0.0',
    categories: [CassIndependentRule::CATEGORY],
    parameters: [
        CassIndependentRule::MINIMUM_WAGE,
        CassIndependentRule::RATE,
        CassIndependentRule::BOUNDS,
    ],
)]
final class CassIndependentRule implements TaxRuleContract
{
    public const string CATEGORY = 'FREELANCE';

    public const string MINIMUM_WAGE = 'RO.MIN_WAGE';

    public const string RATE = 'RO.CASS.RATE';

    public const string BOUNDS = 'RO.CASS.INDEPENDENT_BASE_WAGES';

    public function evaluate(TaxRuleInput $input): TaxRuleOutcome
    {
        $minimumWage = $input->parameters->get(self::MINIMUM_WAGE)->asMoney(CurrencyCode::BASE);
        $rate = $input->parameters->get(self::RATE)->asDecimalRate();
        $bounds = $input->parameters->get(self::BOUNDS)->asJson();

        $income = Money::zero(CurrencyCode::BASE);
        $counted = 0;
        $factIds = [];

        foreach ($input->facts as $fact) {
            if ($fact->categoryCode !== self::CATEGORY) {
                continue;
            }

            $income = $income->add($fact->grossAmountRon);
            $counted++;
            $factIds[] = $fact->id;
        }

        // The year's shape decides the mechanism: a list of levels is 2023's steps, a floor and a cap every
        // year since.
        [$base, $inputs, $holdStep, $explanation] = array_key_exists('wages', $bounds)
            ? $this->stepped($income, $minimumWage, $bounds)
            : $this->held($income, $minimumWage, $bounds);

        $contribution = $base->multipliedByDecimal($rate, RoundingMode::HALF_UP);

        $trace = new CalculationTrace(
            ruleCode: $input->ruleVersion->ruleCode,
            ruleVersion: $input->ruleVersion->semanticVersion,
            inputs: [
                'independent_income' => $income->toString(),
                'minimum_wage' => $minimumWage->toString(),
                'rate' => $rate->toString(),
                ...$inputs,
            ],
            steps: [
                new CalculationStep(
                    operation: 'sum_independent_income',
                    detail: ['fact_count' => (string) $counted],
                    result: $income->toString(),
                ),
                $holdStep,
                new CalculationStep(
                    operation: 'multiply_base_by_rate',
                    detail: ['rate' => $rate->toString()],
                    result: $contribution->toString(),
                ),
            ],
            sourceRefs: $input->ruleVersion->sourceSectionIds,
            factIds: $factIds,
            result: $contribution->toString(),
        );

        return new TaxRuleOutcome(
            taxCode: $input->ruleVersion->taxCode,
            categoryCode: self::CATEGORY,
            taxableBase: $base,
            rate: $rate,
            tax: $contribution,
            explanationKey: $explanation,
            trace: $trace,
        );
    }

    /**
     * The income itself, held between a floor and a cap.
     *
     * @param  array<string, mixed>  $bounds
     * @return array{0: Money, 1: array<string, string>, 2: CalculationStep, 3: string}
     */
    private function held(Money $income, Money $minimumWage, array $bounds): array
    {
        $floorWages = $bounds['floor'] ?? null;
        $capWages = $bounds['cap'] ?? null;

        if (! is_int($floorWages) || ! is_int($capWages) || $floorWages > $capWages) {
            // Refused rather than guessed: a cap below its floor describes no regime, and picking one of them
            // would invent the taxpayer's base.
            throw InvalidParameterValueShapeException::forParameter(
                self::BOUNDS,
                'value_json must hold integer "floor" and "cap" wage multiples with floor <= cap, or a "wages" list of steps',
            );
        }

        $floor = WageThresholds::wagesToMoney($minimumWage, $floorWages);
        $cap = WageThresholds::wagesToMoney($minimumWage, $capWages);

        // No independent income is not income below the floor. The floor raises a base; it does not create one.
        $base = $income->isPositive() ? $income->max($floor)->min($cap) : Money::zero(CurrencyCode::BASE);

        return [
            $base,
            [
                'floor_wages' => (string) $floorWages,
                'cap_wages' => (string) $capWages,
                'floor' => $floor->toString(),
                'cap' => $cap->toString(),
            ],
            new CalculationStep(
                operation: 'hold_between_floor_and_cap',
                detail: [
                    'floor' => $floor->toString(),
                    'cap' => $cap->toString(),
                    'held_at' => $this->describeHold($income, $floor, $cap),
                ],
                result: $base->toString(),
            ),
            $this->explanationFor($income, $floor, $cap),
        ];
    }

    /**
     * The level the income reached, as 2023 set it: 6, 12 or 24 minimum wages, nothing below the first — the
     * mechanism {@see CassOtherIncomeRule} applies to the other income, read through the same thresholds.
     *
     * @param  array<string, mixed>  $bounds
     * @return array{0: Money, 1: array<string, string>, 2: CalculationStep, 3: string}
     */
    private function stepped(Money $income, Money $minimumWage, array $bounds): array
    {
        $multiples = WageThresholds::ascendingFrom($bounds);

        if ($multiples === []) {
            throw InvalidParameterValueShapeException::forParameter(
                self::BOUNDS,
                'value_json "wages" must list positive integer wage multiples',
            );
        }

        [$base, $reached, $thresholds] = WageThresholds::reach($income, $minimumWage, $multiples);

        return [
            $base,
            $thresholds,
            new CalculationStep(
                operation: 'reach_threshold',
                detail: [
                    'threshold_in_wages' => $reached === null ? 'none' : (string) $reached,
                    ...$thresholds,
                ],
                result: $base->toString(),
            ),
            match (true) {
                ! $income->isPositive() => 'tax.ro.pf.cass.independent.no_income',
                $reached === null => 'tax.ro.pf.cass.independent.below_threshold',
                default => 'tax.ro.pf.cass.independent.threshold_reached',
            },
        ];
    }

    /** Which of the three the base came from, so an explanation can say why it is not the income. */
    private function describeHold(Money $income, Money $floor, Money $cap): string
    {
        if (! $income->isPositive()) {
            return 'no_income';
        }

        if ($income->isLessThan($floor)) {
            return 'floor';
        }

        return $income->isGreaterThan($cap) ? 'cap' : 'income';
    }

    private function explanationFor(Money $income, Money $floor, Money $cap): string
    {
        return match ($this->describeHold($income, $floor, $cap)) {
            'no_income' => 'tax.ro.pf.cass.independent.no_income',
            'floor' => 'tax.ro.pf.cass.independent.at_floor',
            'cap' => 'tax.ro.pf.cass.independent.at_cap',
            default => 'tax.ro.pf.cass.independent.on_income',
        };
    }
}
