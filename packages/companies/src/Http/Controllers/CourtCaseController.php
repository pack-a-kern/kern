<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\Payer;
use Kern\Companies\Sources\Portal\CourtName;
use Kern\Companies\Sources\Portal\FetchCompanyCases;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\LegalForm;
use Throwable;

/**
 * A company's court cases (ADR 0032): the ones on record, and — when someone asks — a fresh look at the
 * courts' portal. The portal is asked at most once per company in the configured hours, whoever asks: the
 * mark is taken before the call, so two visitors at once make one call, and a failed call gives it back.
 * Non-personal facts only, as the fetch keeps them ({@see FetchCompanyCases}).
 */
final class CourtCaseController
{
    /** A page of cases, unless it asks for another size (up to {@see MAX_PER_PAGE}). */
    private const PER_PAGE = 10;

    private const MAX_PER_PAGE = 50;

    /** The installation's portal lookups this minute, whoever set them off. */
    private const BUDGET = 'companies:portal:lookups';

    public function __construct(
        private readonly FetchCompanyCases $fetch,
        private readonly PortalConfig $config,
        private readonly Cache $cache,
        private readonly RateLimiter $limiter,
    ) {
    }

    /**
     * A page of the cases on record, newest first (`page`, `per_page`), how many there are in all, and when the
     * portal was last asked (null: never).
     */
    public function index(Request $request, string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        return $normalized === null ? self::malformed() : $this->answer($request, $normalized);
    }

    /** Ask the portal again, unless it was asked lately; then answer as the list does ({@see index}). */
    public function refresh(Request $request, string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        if ($normalized === null) {
            return self::malformed();
        }

        $name = self::searchName($normalized);

        if ($name === false) {
            return new JsonResponse(['message' => "No company with CUI {$normalized}."], 404);
        }

        if ($name === null) {
            return new JsonResponse(['message' => "A sole trader's cases are not looked up: the name searched would be a person's."], 422);
        }

        if ($this->cache->add(self::mark($normalized), Carbon::now()->toIso8601String(), $this->config->refreshHours * 3600)) {
            // The portal is a public service: however many visitors, at most so many lookups a minute in all.
            // Counted and checked in one atomic step, so a burst cannot slip past the limit.
            if ($this->limiter->hit(self::BUDGET, 60) > $this->config->lookupsPerMinute) {
                $this->cache->forget(self::mark($normalized));

                return new JsonResponse(['message' => "The courts' portal is asked often just now; try again in a minute."], 429);
            }

            try {
                $this->fetch->fetch($normalized, $name);
            } catch (Throwable $failure) {
                $this->cache->forget(self::mark($normalized));
                report($failure);

                return new JsonResponse(['message' => "The courts' portal did not answer; try again later."], 502);
            }
        }

        return $this->answer($request, $normalized);
    }

    private function answer(Request $request, string $cui): JsonResponse
    {
        $paging = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ]);
        $page = (int) ($paging['page'] ?? 1);
        $perPage = (int) ($paging['per_page'] ?? self::PER_PAGE);

        $query = CompanyCase::query()->where('cui', $cui);
        $total = (clone $query)->count();
        $cases = $query
            ->orderByDesc('case_date')->orderBy('case_number')
            ->forPage($page, $perPage)
            ->get();

        return new JsonResponse([
            'checked_at' => $this->checkedAt($cui),
            // Whether pressing to update would ask the portal now: not lately asked, and not a sole trader.
            'can_refresh' => ! $this->cache->has(self::mark($cui)) && is_string(self::searchName($cui)),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => $page * $perPage < $total,
            ],
            'data' => $cases->map(static fn (CompanyCase $case): array => [
                'case_number' => $case->case_number,
                'institution' => $case->institution,
                // The portal's code, named: `TribunalulBRAILA` is "Tribunalul Brăila".
                'institution_name' => CourtName::of($case->institution),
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

    /**
     * When the portal was last asked: the mark while it lasts, else when the cases on record were last written —
     * so a check is not forgotten once its mark runs out. Null when it never was.
     */
    private function checkedAt(string $cui): ?string
    {
        $marked = $this->cache->get(self::mark($cui));

        if (is_string($marked)) {
            return $marked;
        }

        $written = CompanyCase::query()->where('cui', $cui)->max('updated_at');

        return is_string($written) || $written instanceof \DateTimeInterface
            ? Carbon::parse($written)->toIso8601String()
            : null;
    }

    private static function mark(string $cui): string
    {
        return "companies:court-cases-checked:{$cui}";
    }

    /**
     * The name the portal is searched by: false when the record holds no company or authority with the CUI, null
     * when it may be a sole trader's ({@see LegalForm}: the form, or for a payer the name) — a person's name, never sent.
     */
    private static function searchName(string $cui): string|false|null
    {
        $company = Company::query()->where('cui', $cui)->first(['name', 'legal_form']);

        if ($company !== null) {
            return LegalForm::isPersonal($company->legal_form) ? null : ($company->name === '' ? false : $company->name);
        }

        $payer = Payer::query()->where('cui', $cui)->value('name');

        if (! is_string($payer) || $payer === '') {
            return false;
        }

        // ANAF's payer record gives no legal form: a name that reads as a person's business is not sent.
        return LegalForm::isPersonName($payer) ? null : $payer;
    }

    private static function malformed(): JsonResponse
    {
        return new JsonResponse(['message' => 'The CUI must contain digits.'], 422);
    }
}
