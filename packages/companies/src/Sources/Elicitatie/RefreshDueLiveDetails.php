<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\ElicitatieConfig;
use Kern\Companies\Config\HttpConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapLiveFetch;
use Kern\Companies\Models\SourceRun;
use RuntimeException;
use Throwable;

/**
 * One round of the background e-licitatie read: up to `perRun` records that are due, through {@see LiveDetails}.
 *
 * Those whose wait is over come first, then records never read — the newest of each kind, an equal share each, so
 * what is being looked at now is filled in before the archive. The first read e-licitatie fails or refuses ends the
 * round, as it would fail every one after it; the reads already done stay recorded and the run says how far it got.
 */
final readonly class RefreshDueLiveDetails
{
    public function __construct(
        private LiveDetails $live,
        private IngestionLedger $ledger,
        private ElicitatieConfig $config,
        private HttpConfig $http,
    ) {
    }

    /** The round's run, or null when nothing was due or reads are paused — such a round leaves no run behind. */
    public function run(): ?SourceRun
    {
        if ($this->live->paused()) {
            return null;
        }

        $due = $this->due();

        if ($due === []) {
            return null;
        }

        return $this->ledger->capture(SourceName::Elicitatie, function () use ($due): RunResult {
            $found = 0;
            $notFound = 0;

            foreach ($due as [$kind, $number]) {
                try {
                    $fetch = $this->live->read($kind, $number, $this->http->timeoutSeconds);
                } catch (Throwable $e) {
                    throw new RuntimeException(sprintf('Stopped after %d of %d records: %s', $found + $notFound, count($due), $e->getMessage()), 0, $e);
                }

                if ($fetch?->status === SeapLiveFetch::FOUND) {
                    $found++;
                } elseif ($fetch?->status === SeapLiveFetch::NOT_FOUND) {
                    $notFound++;
                }
            }

            return RunResult::checked(count($due), $found, $notFound, 'e-licitatie');
        });
    }

    /**
     * The records due, at most `perRun`: those waiting to be read again, longest waiting first, then never-read
     * ones, newest first.
     *
     * @return list<array{LiveKind, string}>
     */
    private function due(): array
    {
        $limit = $this->config->perRun;
        $due = [];

        foreach (SeapLiveFetch::query()->whereNotNull('retry_after')->where('retry_after', '<=', Carbon::now())
            ->orderBy('retry_after')->limit($limit)->get(['kind', 'number']) as $fetch) {
            $kind = LiveKind::tryFrom($fetch->kind);

            if ($kind !== null && LiveKind::ofNumber($fetch->number) === $kind) {
                $due[] = [$kind, $fetch->number];
            }
        }

        $kinds = LiveKind::cases();

        foreach ($kinds as $index => $kind) {
            // What is left, shared among the kinds not yet asked; a kind with fewer leaves its share to the rest.
            $share = intdiv($limit - count($due) + (count($kinds) - $index - 1), count($kinds) - $index);

            foreach ($share > 0 ? $this->neverRead($kind, $share) : [] as $number) {
                $due[] = [$kind, $number];
            }
        }

        return $due;
    }

    /**
     * Numbers of a kind with no reading at all, newest first.
     *
     * @return list<string>
     */
    private function neverRead(LiveKind $kind, int $limit): array
    {
        $fetches = (new SeapLiveFetch())->getTable();
        $unread = static fn (string $column): Closure => static function (Builder $query) use ($fetches, $kind, $column): void {
            $query->selectRaw('1')->from($fetches)->where("{$fetches}.kind", $kind->value)->whereColumn("{$fetches}.number", $column);
        };

        if ($kind === LiveKind::AwardNotice) {
            $contracts = (new SeapContract())->getTable();

            $numbers = SeapContract::query()->where('award_notice_no', 'like', 'CAN%')
                ->whereNotExists($unread("{$contracts}.award_notice_no"))
                ->groupBy('award_notice_no')->orderByRaw('max(contract_date) desc nulls last')->limit($limit)
                ->pluck('award_notice_no')->all();
        } else {
            $acquisitions = (new SeapDirectAcquisition())->getTable();
            $query = SeapDirectAcquisition::query()->whereNull('superseded_by_id')->whereNotExists($unread("{$acquisitions}.number"));
            $query = $kind === LiveKind::AwardNotification
                ? $query->where('number', 'like', 'DAN%')
                : $query->where('number', 'like', 'DA%')->where('number', 'not like', 'DAN%');

            $numbers = $query->orderByRaw('finalized_at desc nulls last')->orderByDesc('id')->limit($limit)->pluck('number')->all();
        }

        return array_values(array_filter(
            array_map(static fn (mixed $number): string => is_string($number) ? $number : '', $numbers),
            static fn (string $number): bool => LiveKind::ofNumber($number) === $kind,
        ));
    }
}
