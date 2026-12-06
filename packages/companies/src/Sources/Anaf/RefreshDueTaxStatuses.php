<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Sources\Onrc\CompanyStanding;
use RuntimeException;
use Throwable;

/**
 * One round of the background tax-status refresh: up to `refreshPerRun` companies that are due — never
 * checked, or checked longer ago than the snapshot's life — asked about `batchSize` at a time.
 *
 * The never-checked come first, then the longest-unchecked. A dissolved (radiated) company is not asked about:
 * the register keeps every company ever formed, most of them long gone, and their standing at ANAF no longer
 * changes. The first request that fails ends the round, as ANAF being down would fail every one after it; the
 * batches already answered stay recorded, the run is marked failed with how far it got, and the next round
 * starts again from what is still due.
 */
final readonly class RefreshDueTaxStatuses
{
    public function __construct(
        private RefreshTaxStatus $refresh,
        private IngestionLedger $ledger,
        private AnafConfig $config,
        private ReferenceData $references,
    ) {
    }

    /** The round's run, or null when nothing was due — a round with nothing to do leaves no run behind. */
    public function run(): ?SourceRun
    {
        $due = $this->due();

        if ($due === []) {
            return null;
        }

        $this->references->require(SourceName::Anaf);

        return $this->ledger->capture(SourceName::Anaf, function () use ($due): RunResult {
            $found = 0;
            $notFound = 0;

            foreach (array_chunk($due, $this->config->batchSize) as $batch) {
                try {
                    $check = $this->refresh->check($batch);
                } catch (Throwable $e) {
                    throw new RuntimeException(sprintf(
                        'Stopped after %d of %d companies: %s',
                        $found + $notFound,
                        count($due),
                        $e->getMessage(),
                    ), 0, $e);
                }

                $found += $check->found;
                $notFound += $check->notFound;
            }

            return RunResult::checked(count($due), $found, $notFound);
        });
    }

    /**
     * The CUIs due, never-checked first, at most `refreshPerRun`. Two reads: the never-checked are found by an
     * anti-join that stops at the limit, and only if they fall short are the stale ones read off the
     * `checked_at` index, oldest first — neither sorts the register whole.
     *
     * @return list<string>
     */
    private function due(): array
    {
        $limit = $this->config->refreshPerRun;
        $companies = (new Company())->getTable();
        $statuses = (new CompanyTaxStatus())->getTable();

        $connection = (new Company())->getConnection();
        $grammar = $connection->getQueryGrammar();
        $standing = new Expression('not (' . CompanyStanding::radiated($connection, $grammar->wrap("{$companies}.reg_com"), $grammar->wrap("{$companies}.cui")) . ')');

        /** @var list<string> $never */
        $never = Company::query()
            ->whereRaw($standing)
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')->from($statuses)->whereColumn("{$statuses}.cui", "{$companies}.cui"))
            ->limit($limit)
            ->pluck('cui')
            ->all();

        if (count($never) >= $limit) {
            return $never;
        }

        /** @var list<string> $stale */
        $stale = CompanyTaxStatus::query()
            ->where('checked_at', '<', Carbon::now()->subDays($this->config->statusTtlDays))
            ->whereExists(static fn ($query) => $query->selectRaw('1')->from($companies)
                ->whereColumn("{$companies}.cui", "{$statuses}.cui")
                ->whereRaw($standing))
            ->orderBy('checked_at')
            ->limit($limit - count($never))
            ->pluck('cui')
            ->all();

        return [...$never, ...$stale];
    }
}
