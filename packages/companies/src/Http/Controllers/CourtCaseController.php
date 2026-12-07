<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\Payer;
use Kern\Companies\Sources\Portal\FetchCompanyCases;
use Kern\Companies\Support\FiscalCode;
use Throwable;

/**
 * A company's court cases (ADR 0032): the ones on record, and — when someone asks — a fresh look at the
 * courts' portal. The portal is asked at most once per company in the configured hours, whoever asks: the
 * mark is taken before the call, so two visitors at once make one call, and a failed call gives it back.
 * Non-personal facts only, as the fetch keeps them ({@see FetchCompanyCases}).
 */
final class CourtCaseController
{
    public function __construct(
        private readonly FetchCompanyCases $fetch,
        private readonly PortalConfig $config,
        private readonly Cache $cache,
    ) {
    }

    /** The cases on record, newest first, and when the portal was last asked (null: not lately). */
    public function index(string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        return $normalized === null ? self::malformed() : $this->answer($normalized);
    }

    /** Ask the portal again, unless it was asked lately; then answer as the list does ({@see index}). */
    public function refresh(string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        if ($normalized === null) {
            return self::malformed();
        }

        $name = Company::query()->where('cui', $normalized)->value('name')
            ?? Payer::query()->where('cui', $normalized)->value('name');

        if (! is_string($name) || $name === '') {
            return new JsonResponse(['message' => "No company with CUI {$normalized}."], 404);
        }

        if ($this->cache->add(self::mark($normalized), Carbon::now()->toIso8601String(), $this->config->refreshHours * 3600)) {
            try {
                $this->fetch->fetch($normalized, $name);
            } catch (Throwable $failure) {
                $this->cache->forget(self::mark($normalized));
                report($failure);

                return new JsonResponse(['message' => "The courts' portal did not answer; try again later."], 502);
            }
        }

        return $this->answer($normalized);
    }

    private function answer(string $cui): JsonResponse
    {
        $cases = CompanyCase::query()->where('cui', $cui)
            ->orderByDesc('case_date')->orderBy('case_number')
            ->get();
        $checked = $this->cache->get(self::mark($cui));

        return new JsonResponse([
            'checked_at' => is_string($checked) ? $checked : null,
            'data' => $cases->map(static fn (CompanyCase $case): array => [
                'case_number' => $case->case_number,
                'institution' => $case->institution,
                'object' => $case->object,
                'stage' => $case->stage,
                'category' => $case->category,
                'case_date' => $case->case_date?->toDateString(),
                'modified_at' => $case->modified_at?->toDateString(),
                'party_count' => $case->party_count,
                'company_role' => $case->company_role,
            ])->all(),
        ]);
    }

    private static function mark(string $cui): string
    {
        return "companies:court-cases-checked:{$cui}";
    }

    private static function malformed(): JsonResponse
    {
        return new JsonResponse(['message' => 'The CUI must contain digits.'], 422);
    }
}
