<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\ProcurementChecksConfig;
use Kern\Companies\Models\SeapDirectAcquisition;

/**
 * Check the direct acquisitions whose value is over the configured limit (ADR 0032). An offline notification
 * is typed by hand, and a typo turns 62 427,40 lei into 62 427 401 511,30 — one record then outweighs a city.
 * When the authority publishes the correct notice, it is recognised by four facts the record already holds:
 *
 *  1. the same authority, 2. the same supplier, 3. published on the day or within the configured days after,
 *  4. its value's digits (trailing zeros aside, at least {@see MIN_DIGITS}) are how the wrong value starts:
 *     6242740 bani is the start of 6242740151130.
 *
 * Exactly one such notice replaces the wrong one (`superseded_by_id`), which then leaves every list and total;
 * none, or more than one, leaves it `value_suspect` — shown, but not summed. Recomputed whole on every run, so
 * a correction that arrives in a later import turns a suspect into a replaced one. Four statements, whatever
 * the number checked: clear, read the large values, read their possible corrections, mark.
 */
final readonly class DirectAcquisitionValues
{
    /** The fewest digits a correction's value may match on: fewer would match by chance. */
    private const MIN_DIGITS = 3;

    public function __construct(
        private DatabaseManager $db,
        private ProcurementChecksConfig $config,
    ) {
    }

    /** @return array{replaced: int, suspect: int} */
    public function check(): array
    {
        return $this->db->connection()->transaction(function (): array {
            $limit = $this->config->suspectAboveLei * 100;

            SeapDirectAcquisition::query()
                ->where(static fn ($where) => $where->whereNotNull('superseded_by_id')->orWhere('value_suspect', true))
                ->update(['superseded_by_id' => null, 'value_suspect' => false]);

            $large = SeapDirectAcquisition::query()->where('value_bani', '>', $limit)
                ->get(['id', 'authority_id', 'supplier_id', 'value_bani', 'published_at']);

            if ($large->isEmpty()) {
                return ['replaced' => 0, 'suspect' => 0];
            }

            $replacements = $this->replacements(array_values($large->all()), $limit);
            $suspect = $large->pluck('id')->diff(array_keys($replacements))->values()->all();

            if ($replacements !== []) {
                $cases = implode(' ', array_fill(0, count($replacements), 'when ? then cast(? as bigint)'));
                $bindings = [];

                foreach ($replacements as $wrong => $right) {
                    array_push($bindings, $wrong, $right);
                }

                $table = (new SeapDirectAcquisition())->getTable();
                $ids = implode(',', array_fill(0, count($replacements), '?'));
                $this->db->connection()->update(
                    "update {$table} set superseded_by_id = case id {$cases} end where id in ({$ids})",
                    [...$bindings, ...array_keys($replacements)],
                );
            }

            if ($suspect !== []) {
                SeapDirectAcquisition::query()->whereKey($suspect)->update(['value_suspect' => true]);
            }

            return ['replaced' => count($replacements), 'suspect' => count($suspect)];
        });
    }

    /**
     * Each large value that exactly one later notice corrects, as wrong id => correcting id.
     *
     * @param  list<SeapDirectAcquisition>  $large
     * @return array<int, int>
     */
    private function replacements(array $large, int $limit): array
    {
        $dated = array_values(array_filter($large, static fn (SeapDirectAcquisition $row): bool => $row->published_at !== null && $row->supplier_id !== null));

        if ($dated === []) {
            return [];
        }

        $days = $this->config->correctionDays;
        $first = min(array_map(static fn (SeapDirectAcquisition $row): string => $row->published_at?->toDateString() ?? '', $dated));
        $last = Carbon::parse(max(array_map(static fn (SeapDirectAcquisition $row): string => $row->published_at?->toDateString() ?? '', $dated)))->addDays($days)->toDateString();

        $candidates = SeapDirectAcquisition::query()
            ->whereIn('authority_id', array_values(array_unique(array_map(static fn (SeapDirectAcquisition $row): int => $row->authority_id, $dated))))
            ->whereIn('supplier_id', array_values(array_unique(array_map(static fn (SeapDirectAcquisition $row): int => (int) $row->supplier_id, $dated))))
            ->whereBetween('published_at', [$first, $last])
            ->where('value_bani', '>', 0)->where('value_bani', '<=', $limit)
            ->get(['id', 'authority_id', 'supplier_id', 'value_bani', 'published_at'])
            ->groupBy(static fn (SeapDirectAcquisition $row): string => "{$row->authority_id}:{$row->supplier_id}");

        $replacements = [];

        foreach ($dated as $wrong) {
            $from = $wrong->published_at;

            if ($from === null) {
                continue;
            }

            $until = $from->copy()->addDays($days);
            $matches = ($candidates->get("{$wrong->authority_id}:{$wrong->supplier_id}") ?? collect())
                ->filter(static fn (SeapDirectAcquisition $right): bool => $right->published_at !== null
                    && $right->published_at->betweenIncluded($from, $until)
                    && self::corrects((int) $right->value_bani, (int) $wrong->value_bani));

            if ($matches->count() === 1) {
                $replacements[$wrong->id] = (int) $matches->first()?->id;
            }
        }

        return $replacements;
    }

    /** Whether a value's digits, trailing zeros aside, are how the wrong value's start. */
    private static function corrects(int $right, int $wrong): bool
    {
        $digits = rtrim((string) $right, '0');

        return strlen($digits) >= self::MIN_DIGITS && str_starts_with((string) $wrong, $digits);
    }
}
