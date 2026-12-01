<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use JsonException;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;
use RuntimeException;

/**
 * A company's tax standing, pulled on demand (ADR 0032). `refreshIfStale` is what a company page calls: it
 * fetches from ANAF only when there is no snapshot or the one held is older than the configured life, so
 * only companies someone looks at are ever fetched. `refresh` always fetches. A CUI ANAF does not find
 * returns null and writes nothing.
 */
final readonly class RefreshTaxStatus
{
    public function __construct(
        private AnafClient $client,
        private ObjectStore $store,
        private AnafConfig $config,
    ) {
    }

    public function refreshIfStale(string $cui): ?CompanyTaxStatus
    {
        $held = CompanyTaxStatus::query()->find($cui);

        if ($held !== null && $held->checked_at->greaterThan(Carbon::now()->subDays($this->config->statusTtlDays))) {
            return $held;
        }

        return $this->refresh($cui);
    }

    public function refresh(string $cui): ?CompanyTaxStatus
    {
        $date = Carbon::now()->format('Y-m-d');
        $response = $this->client->tva([$cui], $date);

        if (! $response->successful()) {
            throw new RuntimeException("ANAF answered {$response->status} for CUI {$cui}.");
        }

        $key = $this->store->put("anaf/tva/{$cui}/{$date}.json", $response->body);

        try {
            /** @var array<string, mixed> $data */
            $data = $response->json();
        } catch (JsonException) {
            // A 2xx whose body is not the JSON we expect — an ANAF maintenance page served with status 200,
            // say. The raw bytes are already in the store above, so nothing is lost and the answer can be
            // re-parsed later; degrade to "no snapshot this time" rather than failing the page that asked.
            return null;
        }

        $found = Arr::get($data, 'found');

        if (! is_array($found) || $found === [] || ! is_array($found[0] ?? null)) {
            return null;
        }

        $status = TaxStatus::fromFound($found[0]);
        $now = Carbon::now();

        CompanyTaxStatus::query()->updateOrCreate(['cui' => $cui], [
            'vat_payer' => $status->vatPayer,
            'vat_since' => $status->vatSince,
            'cash_vat' => $status->cashVat,
            'split_vat' => $status->splitVat,
            'inactive' => $status->inactive,
            'inactive_since' => $status->inactiveSince,
            'reactivated_at' => $status->reactivatedAt,
            'efactura' => $status->efactura,
            'checked_at' => $now,
            'source' => SourceName::Anaf->value,
            'raw_object_key' => $key,
        ]);

        $this->enrichCompany(GeneralData::fromFound($found[0]));

        return CompanyTaxStatus::query()->find($cui);
    }

    /**
     * Carry ANAF's identity into the base record: the principal CAEN (ANAF's to give), and — when the
     * company is not yet in the record — its name, registration number and standing, so an installation
     * that holds no bulk ONRC import still gains a company the day someone looks at it. An existing row's
     * name and standing are left to their own source (ONRC); only the principal activity and the
     * last-seen time are refreshed here.
     */
    private function enrichCompany(GeneralData $general): void
    {
        if ($general->cui === '') {
            return;
        }

        $company = Company::query()->firstOrNew(['cui' => $general->cui]);

        if (! $company->exists) {
            $company->name = $general->name ?? $general->cui;
            $company->reg_com = $general->regCom;
            $company->status = $general->status;
            $company->source = SourceName::Anaf->value;
            $company->first_seen_at = Carbon::now();
        }

        if ($general->caenCode !== null) {
            $company->caen_code = $general->caenCode;
            $company->caen_revision = CaenRevision::Rev2;
        }

        $company->last_seen_at = Carbon::now();
        $company->save();
    }
}
