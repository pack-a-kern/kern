<?php

declare(strict_types=1);

namespace Kern\TaxRomania\TaxEngine\Services;

use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxAssessmentLineResult;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxAssessmentResult;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxFactSnapshot;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxObligation;
use Kern\TaxRomania\TaxEngine\DataTransferObjects\TaxRuleInput;
use Kern\TaxRomania\TaxEngine\Enums\AssessmentStatus;
use Kern\TaxRomania\TaxEngine\Exceptions\InvalidParameterValueShapeException;
use Kern\TaxRomania\TaxEngine\Exceptions\NoFiscalParameterVersionInForceException;
use Kern\TaxRomania\TaxEngine\TaxContext;
use Kern\TaxRomania\TaxEngine\ValueObjects\Money;

/**
 * `BLUEPRINT.md` §11.1 — `$taxEngine->assess($context)`. The orchestration layer ADR 0004 describes:
 * it is the one place in this module allowed to query the database (via
 * `Kern\TaxRomania\TaxEngine\Services\RuleResolver`/`ParameterResolver`), assembling a fully-resolved
 * `TaxRuleInput` *before* handing control to a pure `TaxRuleContract::evaluate()` call
 * (`Kern\TaxRomania\TaxEngine\Services\RuleInvoker`). Every rule in `$context->ruleCodes` is resolved
 * and invoked independently; one rule's `TaxRuleOutcome` never influences another's inputs within
 * the same assessment (each receives the full, identical fact list and decides for itself what it
 * needs — see `TaxContext`'s own docblock for why `forRules()` exists).
 */
final readonly class TaxAssessor
{
    public function __construct(
        private RuleResolver $ruleResolver,
        private ParameterResolver $parameterResolver,
        private RuleInvoker $ruleInvoker,
        private ConfigRepository $config,
    ) {
    }

    public function assess(TaxContext $context): TaxAssessmentResult
    {
        $context->assertComplete();

        /** @var string $taxSubjectId */
        $taxSubjectId = $context->taxSubjectId;
        /** @var int $fiscalYear */
        $fiscalYear = $context->fiscalYear;
        /** @var DateTimeImmutable $asOf */
        $asOf = $context->asOf;

        $lines = [];
        $resolvedVersionIds = [];
        $declarationDay = null;
        $wageCode = $this->config->string('fiscal_parameters.minimum_wage.parameter');

        foreach ($context->ruleCodes as $ruleCode) {
            $ruleVersion = $this->ruleResolver->resolve($ruleCode, $asOf, $context->status);
            $resolvedVersionIds[] = $ruleVersion->id;

            /** @var list<string> $parameterCodes */
            $parameterCodes = $ruleVersion->configJson['parameter_references'] ?? [];

            $parameters = $this->parameterResolver->resolve(
                array_values(array_diff($parameterCodes, [$wageCode])),
                $asOf,
                $context->status,
            );

            /*
             * The minimum wage is read on the day the year's declaration is due, not on the year's last day: the
             * law counts contributions in "salarii minime brute pe țară, în vigoare la termenul de depunere a
             * declarației prevăzute la art. 120" (art. 148, art. 170), and that declaration is due "până la data
             * de 25 mai, inclusiv a fiecărui an". A wage raised in July is not the one the year was counted in:
             * 2024 is 3.300 lei, not the 3.700 that held from 1 July.
             */
            if (in_array($wageCode, $parameterCodes, true)) {
                $declarationDay ??= $this->declarationDay($fiscalYear, $asOf, $context->status, $resolvedVersionIds);
                $parameters = $parameters->with($this->parameterResolver->resolve([$wageCode], $declarationDay, $context->status));
            }

            foreach ($parameters->all() as $parameter) {
                $resolvedVersionIds[] = $parameter->parameterVersionId;
            }

            $input = new TaxRuleInput(
                fiscalYear: $fiscalYear,
                asOf: $asOf,
                facts: $context->facts,
                parameters: $parameters,
                ruleVersion: $ruleVersion,
            );

            $outcome = $this->ruleInvoker->invoke($ruleVersion, $input);

            $lines[] = TaxAssessmentLineResult::fromOutcome($outcome, $ruleVersion->id);
        }

        [$totals, $obligations] = $this->summarize($lines);

        $factIds = array_map(static fn (TaxFactSnapshot $fact): string => $fact->id, $context->facts);

        $encodedContext = json_encode([
            'tax_subject_id' => $taxSubjectId,
            'fiscal_year' => $fiscalYear,
            'as_of' => $asOf->format('Y-m-d'),
            'ruleset_id' => $context->rulesetId,
            'rule_codes' => self::sorted($context->ruleCodes),
            'fact_ids' => self::sorted($factIds),
            'resolved_version_ids' => self::sorted($resolvedVersionIds),
        ], JSON_THROW_ON_ERROR);

        $inputSnapshotHash = hash('sha256', $encodedContext);

        return new TaxAssessmentResult(
            taxSubjectId: $taxSubjectId,
            fiscalYear: $fiscalYear,
            asOf: $asOf,
            rulesetId: $context->rulesetId,
            status: $context->status,
            inputSnapshotHash: $inputSnapshotHash,
            lines: $lines,
            obligations: $obligations,
            totals: $totals,
        );
    }

    /**
     * The day `$fiscalYear`'s declaration is due, as the year's approved deadline sets it (a day and a month) —
     * or `asOf`, when the assessment is asked as of an earlier day.
     *
     * The deadline value is the one the year's return is filed under; art. 120 and art. 122 name the same day of
     * the month, one for the year being estimated and one for the year after. Its version counts towards the
     * snapshot, since moving the day can move the wage.
     *
     * @param list<string> $resolvedVersionIds
     */
    private function declarationDay(int $fiscalYear, DateTimeImmutable $asOf, AssessmentStatus $status, array &$resolvedVersionIds): DateTimeImmutable
    {
        $code = $this->config->string('fiscal_parameters.filing_deadline');
        $resolved = $this->parameterResolver->resolve([$code], $asOf, $status);

        // A year read and found to state no deadline is still a year without one: the wage has no day to be read on.
        if (! $resolved->has($code)) {
            throw NoFiscalParameterVersionInForceException::forDate($code, $asOf);
        }

        $deadline = $resolved->get($code);
        $resolvedVersionIds[] = $deadline->parameterVersionId;

        $day = $deadline->asJson()['day'] ?? null;
        $month = $deadline->asJson()['month'] ?? null;

        if (! is_int($day) || ! is_int($month) || ! checkdate($month, $day, $fiscalYear)) {
            throw InvalidParameterValueShapeException::forParameter($code, 'value_json must hold an integer "day" and "month" that make a date');
        }

        $due = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $fiscalYear, $month, $day));

        // Asked as of a day before it was due, the wage is the one known that day — nothing later than `asOf`.
        return min($due, $asOf);
    }

    /**
     * @param list<TaxAssessmentLineResult> $lines
     *
     * @return array{0: array<string, Money>, 1: list<TaxObligation>}
     */
    private function summarize(array $lines): array
    {
        /** @var array<string, Money> $totals */
        $totals = [];
        /** @var array<string, list<int>> $indexesByTaxCode */
        $indexesByTaxCode = [];

        foreach ($lines as $index => $line) {
            $totals[$line->taxCode] = isset($totals[$line->taxCode])
                ? $totals[$line->taxCode]->add($line->tax)
                : $line->tax;

            $indexesByTaxCode[$line->taxCode][] = $index;
        }

        $obligations = [];
        foreach ($totals as $taxCode => $amount) {
            $obligations[] = new TaxObligation($taxCode, $amount, $indexesByTaxCode[$taxCode]);
        }

        return [$totals, $obligations];
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return $unique;
    }
}
