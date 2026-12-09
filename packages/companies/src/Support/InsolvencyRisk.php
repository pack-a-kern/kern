<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

use Kern\Companies\Models\CompanyFinancial;

/**
 * An estimate of a company's insolvency risk from one year's balance sheet, after Altman's Z'' model (1995, for
 * companies outside manufacturing and in emerging markets):
 *
 *     Z'' = 6.56·X1 + 3.26·X2 + 6.72·X3 + 1.05·X4
 *
 * read from what the Ministry of Finance publishes, which is a summary, so each ratio is the nearest it allows:
 *
 * - X1, working capital over total assets: current assets less *all* debts (the summary does not split off the
 *   short-term ones — a stricter reading), over fixed plus current assets;
 * - X2, retained earnings over total assets: not published — taken as zero, which adds nothing in the company's
 *   favour rather than guess;
 * - X3, operating result over total assets: the result before tax (revenue less expenses), interest included;
 * - X4, equity over debts: as published; with no debts at all, held at {@see self::MAX_COVER}.
 *
 * Altman's zones — safe above 2.6, grey down to 1.1, distress below — are laid onto 0–100 (more is riskier),
 * linearly between the points in {@see self::SCALE}, so a gauge can show it. A year whose assets are too small to
 * divide by, or that lacks a figure the ratios need, has no estimate: a tiny or junk balance sheet would give a
 * number that means nothing.
 */
final readonly class InsolvencyRisk
{
    /** Below this, total assets are too small for ratios over them to mean anything. */
    private const MIN_ASSETS_LEI = 10000;

    /** Equity over debts, for a company with none: a cover far past any that changes the zone. */
    private const MAX_COVER = 10.0;

    public const SAFE_ABOVE = 2.6;

    public const DISTRESS_BELOW = 1.1;

    /** Z'' → risk, 0–100: the zones' bounds at a third and two thirds, the ends where the score no longer moves it. */
    private const SCALE = [[5.0, 0.0], [self::SAFE_ABOVE, 33.0], [self::DISTRESS_BELOW, 66.0], [-4.0, 100.0]];

    private function __construct(
        public float $z,
        public int $risk,
        public string $zone,
        public float $x1,
        public float $x2,
        public float $x3,
        public float $x4,
    ) {
    }

    public static function of(CompanyFinancial $year): ?self
    {
        $fixed = $year->fixed_assets_lei;
        $current = $year->current_assets_lei;
        $debts = $year->liabilities_lei;
        $equity = $year->equity_lei;
        $revenue = $year->total_revenue_lei;
        $expenses = $year->total_expenses_lei;

        if ($fixed === null || $current === null || $debts === null || $equity === null || $revenue === null || $expenses === null) {
            return null;
        }

        $assets = $fixed + $current;

        if ($assets < self::MIN_ASSETS_LEI) {
            return null;
        }

        $x1 = ($current - $debts) / $assets;
        $x2 = 0.0;
        $x3 = ($revenue - $expenses) / $assets;
        $x4 = $debts > 0 ? min($equity / $debts, self::MAX_COVER) : self::MAX_COVER;
        $z = 6.56 * $x1 + 3.26 * $x2 + 6.72 * $x3 + 1.05 * $x4;

        return new self(
            z: round($z, 2),
            risk: self::risk($z),
            zone: $z > self::SAFE_ABOVE ? 'safe' : ($z >= self::DISTRESS_BELOW ? 'grey' : 'distress'),
            x1: round($x1, 3),
            x2: $x2,
            x3: round($x3, 3),
            x4: round($x4, 3),
        );
    }

    /** The score on the 0–100 gauge, linear between the scale's points and held at its ends. */
    private static function risk(float $z): int
    {
        $first = self::SCALE[0];
        $last = self::SCALE[count(self::SCALE) - 1];

        if ($z >= $first[0]) {
            return (int) $first[1];
        }

        if ($z <= $last[0]) {
            return (int) $last[1];
        }

        for ($i = 1; $i < count(self::SCALE); $i++) {
            [$highZ, $lowRisk] = self::SCALE[$i - 1];
            [$lowZ, $highRisk] = self::SCALE[$i];

            $span = $highZ - $lowZ;

            if ($z >= $lowZ && $span > 0.0) {
                return (int) round($lowRisk + ($highZ - $z) / $span * ($highRisk - $lowRisk));
            }
        }

        return (int) $last[1];
    }

    /** @return array{z: float, risk: int, zone: string, ratios: array{x1: float, x2: float, x3: float, x4: float}} */
    public function toArray(): array
    {
        return ['z' => $this->z, 'risk' => $this->risk, 'zone' => $this->zone, 'ratios' => ['x1' => $this->x1, 'x2' => $this->x2, 'x3' => $this->x3, 'x4' => $this->x4]];
    }
}
