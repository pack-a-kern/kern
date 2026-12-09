<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use JsonException;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\PrincipalCaen;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\Value;
use RuntimeException;

/**
 * Companies' tax standing from ANAF (ADR 0032), a request of up to `batchSize` CUIs at a time — the one path
 * for a single company and for the background refresh alike.
 *
 * What ANAF answers is recorded whole: a CUI it found gets its tax facts, and a CUI it does not know is
 * remembered as checked and not found, so neither is asked for again before the snapshot's life is over.
 * Only the CUIs that were asked about are written, whatever else an answer holds. A request that fails in any
 * way — refused, timed out, or answered with something other than ANAF's JSON (a maintenance page served as
 * 200) — throws, having written nothing: the service is down, and a caller going through many companies
 * stops rather than recording a stretch of failures as facts. ANAF's answer itself is not kept: besides the tax
 * facts it carries each company's addresses and telephone, and a sole trader's name is a person's; the record
 * keeps only the facts read from it, and a check can be repeated at any time.
 */
final readonly class RefreshTaxStatus
{
    public function __construct(
        private AnafClient $client,
        private AnafConfig $config,
        private PrincipalCaen $principalCaen,
        private PlaceNames $places,
        private CompanyStandings $standings,
    ) {
    }

    /**
     * The held snapshot while it is current; otherwise ANAF's answer. Null when ANAF does not know the CUI. With
     * `$waitSeconds`, the turn to ask ANAF is waited for no longer than that.
     */
    public function refreshIfStale(string $cui, ?int $waitSeconds = null): ?CompanyTaxStatus
    {
        $held = CompanyTaxStatus::query()->find($cui);

        if ($held !== null && ! $this->isStale($held)) {
            return $held->found ? $held : null;
        }

        $this->check([$cui], $waitSeconds);

        return CompanyTaxStatus::query()->where('found', true)->find($cui);
    }

    /** Whether a snapshot has outlived `statusTtlDays` — when the background refresh and a page alike ask again. */
    public function isStale(?CompanyTaxStatus $held): bool
    {
        return $held === null || ! $held->checked_at->greaterThan(Carbon::now()->subDays($this->config->statusTtlDays));
    }

    /** ANAF's answer now, whatever is held. Null when ANAF does not know the CUI. */
    public function refresh(string $cui): ?CompanyTaxStatus
    {
        $this->check([$cui]);

        return CompanyTaxStatus::query()->where('found', true)->find($cui);
    }

    /**
     * Ask ANAF about these CUIs — at most the configured batch size — and record its answer.
     *
     * @param  list<string>  $cuis  normalised CUIs
     */
    public function check(array $cuis, ?int $waitSeconds = null): TaxCheck
    {
        if ($cuis === []) {
            return new TaxCheck(0, 0);
        }

        if (count($cuis) > $this->config->batchSize) {
            throw new RuntimeException(sprintf('ANAF takes at most %d CUIs a request; %d were given.', $this->config->batchSize, count($cuis)));
        }

        $now = Carbon::now();
        $response = $this->client->tva($cuis, $now->format('Y-m-d'), $waitSeconds);

        if (! $response->successful()) {
            throw new RuntimeException("ANAF answered {$response->status}.");
        }

        try {
            $data = $response->json();
        } catch (JsonException) {
            throw new RuntimeException('ANAF answered with something other than its JSON.');
        }

        $found = Arr::get($data, 'found');
        $notFound = Arr::get($data, 'notFound');

        if (! is_array($found) || ! is_array($notFound)) {
            throw new RuntimeException("ANAF's answer has no found/notFound lists.");
        }

        $asked = array_fill_keys($cuis, true);
        $statuses = [];
        $companies = [];

        foreach ($found as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $status = TaxStatus::fromFound($entry);

            if (! isset($asked[$status->cui])) {
                continue;
            }

            $general = GeneralData::fromFound($entry);
            $statuses[$status->cui] = self::foundRow($status, $general, $now);
            $companies[] = $general;
        }

        foreach ($notFound as $value) {
            $cui = FiscalCode::normalize(Value::text($value));

            if ($cui !== null && isset($asked[$cui]) && ! isset($statuses[$cui])) {
                $statuses[$cui] = self::notFoundRow($cui, $now);
            }
        }

        if ($statuses !== []) {
            CompanyTaxStatus::query()->upsert(array_values($statuses), ['cui'], array_keys(self::notFoundRow('', $now)));
        }

        $this->enrichCompanies($companies, $now);
        // ANAF's word decides the standing of a company ONRC does not list. (An all-digit CUI became an integer
        // key; the column is text.)
        $this->standings->refresh(array_map(strval(...), array_keys($statuses)));

        $foundCount = count(array_filter($statuses, static fn (array $row): bool => $row['found'] === true));

        return new TaxCheck($foundCount, count($statuses) - $foundCount);
    }

    /** @return array<string, mixed> */
    private static function foundRow(TaxStatus $status, GeneralData $general, Carbon $now): array
    {
        return [
            'cui' => $status->cui,
            'found' => true,
            'vat_payer' => $status->vatPayer,
            'vat_since' => $status->vatSince,
            'cash_vat' => $status->cashVat,
            'split_vat' => $status->splitVat,
            'inactive' => $status->inactive,
            'inactive_since' => $status->inactiveSince,
            'reactivated_at' => $status->reactivatedAt,
            'efactura' => $status->efactura,
            'efactura_since' => $status->efacturaSince,
            'registration_status' => $general->status->value,
            'checked_at' => $now,
            'source' => SourceName::Anaf->value,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Checked and not found: no tax facts, only when it was asked. The same columns as a found row, so one
     * upsert writes both and a CUI that leaves or joins ANAF's register has every fact replaced.
     *
     * @return array<string, mixed>
     */
    private static function notFoundRow(string $cui, Carbon $now): array
    {
        return [
            'cui' => $cui,
            'found' => false,
            'vat_payer' => null,
            'vat_since' => null,
            'cash_vat' => null,
            'split_vat' => null,
            'inactive' => null,
            'inactive_since' => null,
            'reactivated_at' => null,
            'efactura' => null,
            'efactura_since' => null,
            'registration_status' => null,
            'checked_at' => $now,
            'source' => SourceName::Anaf->value,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Carry ANAF's identity into the base record: the principal CAEN (ANAF's to give; its edition read by
     * {@see PrincipalCaen}), and — for a company not
     * yet in the record — its name, registration number and registered office, so an installation that holds no bulk
     * ONRC import still gains a company the day it is checked. An existing row's name and address are left to
     * their own source (ONRC); only the principal activity is refreshed. ANAF's word on the company's standing
     * is kept with its other facts (`registration_status`), read when the company has no ONRC state. When ANAF checked is the tax
     * snapshot's `checked_at`, not a date on the company.
     *
     * Written in two statements for the whole batch, never one per company: the rows that bring a CAEN, and
     * the rows that do not — those only add a company not yet held; an existing one is left as it is.
     *
     * @param  list<GeneralData>  $companies
     */
    private function enrichCompanies(array $companies, Carbon $now): void
    {
        $withCaen = [];
        $withoutCaen = [];
        $principal = $this->principalCaen->resolve(array_filter(array_column(array_map(
            static fn (GeneralData $general): array => ['cui' => $general->cui, 'code' => $general->caenCode],
            $companies,
        ), 'code', 'cui'), static fn (?string $code): bool => $code !== null));

        foreach ($companies as $general) {
            if ($general->cui === '') {
                continue;
            }

            $row = [
                'cui' => $general->cui,
                'name' => $general->name ?? $general->cui,
                'reg_com' => $general->regCom,
                'county_name' => $general->countyName,
                'locality_name' => $general->localityName,
                'address' => $general->address,
                'postal_code' => $general->postalCode,
                'source' => SourceName::Anaf->value,
                'first_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (isset($principal[$general->cui])) {
                ['code' => $code, 'revision' => $revision] = $principal[$general->cui];
                $withCaen[] = $row + ['caen_code' => $code, 'caen_revision' => $revision?->value];
            } else {
                $withoutCaen[] = $row;
            }
        }

        // A company ANAF adds is somewhere: its county and locality become their spelling's id.
        $withCaen = $this->places->pointAtPlaces($withCaen);
        $withoutCaen = $this->places->pointAtPlaces($withoutCaen);

        if ($withCaen !== []) {
            Company::query()->upsert($withCaen, ['cui'], ['caen_code', 'caen_revision', 'updated_at']);
        }

        if ($withoutCaen !== []) {
            Company::query()->insertOrIgnore($withoutCaen);
        }
    }
}
