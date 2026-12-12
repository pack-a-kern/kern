<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyStateCode;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Support\Value;
use RuntimeException;

/**
 * The companies' states from the ONRC open dataset (ADR 0032): `OD_STARE_FIRMA` lists, per registration
 * number, every state code it holds — several at once for 375 283 companies in the 2026 file ("funcțiune" and
 * "sediu expirat") — and `N_STARE_FIRMA`, in the companion "Nomenclatoare…" dataset, says what each code is.
 *
 * 1. The decoder is written to `ext_company_states`: each code with ONRC's phrase, the standing it reduces to
 *    ({@see CompanyStatus::fromRegisterWord()}), and whether it is a state of the company — the 1xxx family —
 *    or a mention beside one (2xxx: an expired office lease, an unfiled balance sheet).
 * 2. The file is applied to `ext_company_state_codes` as a snapshot ({@see SnapshotSync}): the pairs it gained
 *    are added, the pairs it lost removed, nothing else written — a re-import writes the month's changes, not
 *    4.7 million rows. A file that would remove more than the allowed share is refused as broken, unless the
 *    run is told a large change is real (`$maxRemovedPercent`).
 *
 * The companies' stored standing is then brought up to date ({@see CompanyStandings}), read from these states
 * ({@see CompanyStanding}).
 */
final readonly class ImportCompanyStatus
{
    /** ONRC numbers its states from 1000 and the mentions beside them from 2000. */
    private const FIRST_MENTION_CODE = 2000;

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private SnapshotSync $sync,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $onrc,
        private ReferenceData $references,
        private CompanyStandings $standings,
    ) {
    }

    /**
     * @param  int|null  $maxRemovedPercent  this run only: the largest share of the held states the file may
     *     remove, for an edition known to change many (a re-coding); null keeps the configured guard
     */
    public function import(?int $maxRemovedPercent = null): SourceRun
    {
        $this->references->require(SourceName::Onrc);

        return $this->ledger->capture(SourceName::Onrc, function (SourceRun $run) use ($maxRemovedPercent): RunResult {
            $found = $this->ckan->locate($this->onrc->datasetQuery, 'od_stare_firma', $this->onrc->formatPreference, $this->onrc->publishers)
                ?? throw new RuntimeException("No ONRC dataset with an OD_STARE_FIRMA file found for '{$this->onrc->datasetQuery}'.");

            [, $state] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Onrc, $state->resourceId);

            if (Freshness::unchanged($state, $last)) {
                return RunResult::skippedUnchanged($state);
            }

            $this->loadStates();
            $fetched = $this->fetch->fetch($state, 'datagov/onrc');

            try {
                $changes = $this->sync->sync(
                    (new CompanyStateCode())->getTable(),
                    ['reg_com', 'code'],
                    $this->ledger->counting($run, $this->pairs($fetched)),
                    [],
                    $maxRemovedPercent ?? $this->dataGov->snapshotMaxRemovedPercent,
                );
            } finally {
                $this->fetch->cleanup($fetched);
            }

            $this->standings->refreshAll();

            return RunResult::synced($changes, $state, $fetched->evidenceKey);
        });
    }

    /**
     * Write the decoder, `N_STARE_FIRMA`, from ONRC's companion "Nomenclatoare…" dataset. A code is kept once
     * written — an older record still holds it — and its phrase and reading refreshed.
     */
    private function loadStates(): void
    {
        $query = $this->onrc->nomenclatureQuery
            ?? throw new RuntimeException('COMPANIES_ONRC_NOMENCLATURE_QUERY must be set to decode firm states.');

        $found = $this->ckan->locate($query, 'n_stare_firma', $this->onrc->formatPreference, $this->onrc->publishers)
            ?? throw new RuntimeException("No ONRC nomenclature dataset with an N_STARE_FIRMA file found for '{$query}'.");

        [, $ref] = $found;
        $fetched = $this->fetch->fetch($ref, 'datagov/onrc');
        $states = [];

        try {
            foreach (TabularReader::rows($fetched->localPath, $ref->format, $this->onrc->delimiter) as $row) {
                $code = self::code($row['cod'] ?? '');
                $label = trim((string) ($row['denumire'] ?? ''));

                if ($code !== null && $label !== '') {
                    $states[$code] = [
                        'code' => $code,
                        'label' => mb_substr($label, 0, 255),
                        'status' => CompanyStatus::fromRegisterWord($label)->value,
                        'main' => $code < self::FIRST_MENTION_CODE,
                    ];
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        if ($states === []) {
            throw new RuntimeException('N_STARE_FIRMA decoded no state; the states were left as they are.');
        }

        CompanyState::query()->upsert(array_values($states), ['code'], ['label', 'status', 'main']);
    }

    /**
     * The file's (registration number, code) pairs, a batch at a time. A row with no registration number or
     * no numeric code is not a state of anyone, and is skipped.
     *
     * @return iterable<list<array{reg_com: string, code: int}>>
     */
    private function pairs(FetchedResource $fetched): iterable
    {
        $batch = [];

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $reg = mb_substr(trim((string) ($row['cod_inmatriculare'] ?? '')), 0, 24);
            $code = self::code($row['cod'] ?? '');

            if ($reg === '' || $code === null) {
                continue;
            }

            $batch[] = ['reg_com' => $reg, 'code' => $code];

            if (count($batch) >= $this->dataGov->writeChunk) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }
    }

    private static function code(mixed $value): ?int
    {
        $value = Value::text($value);

        return ctype_digit($value) && (int) $value <= 32767 ? (int) $value : null;
    }
}
