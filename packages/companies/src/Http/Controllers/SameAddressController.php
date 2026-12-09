<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Companies\Models\Company;
use Kern\Companies\Queries\SameAddress;
use Kern\Companies\Support\FiscalCode;

/**
 * The other companies registered at a company's address, a page at a time ({@see SameAddress}): what its
 * profile shows the first of. Sole traders are never listed, and a sole trader's address is never looked up.
 */
final class SameAddressController
{
    private const PER_PAGE = 20;

    private const MAX_PER_PAGE = 50;

    public function __construct(private readonly SameAddress $sameAddress)
    {
    }

    public function index(Request $request, string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        if ($normalized === null) {
            return new JsonResponse(['message' => 'The CUI must contain digits.'], 422);
        }

        $paging = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:' . SameAddress::COUNTED],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ]);
        $page = (int) ($paging['page'] ?? 1);
        $perPage = (int) ($paging['per_page'] ?? self::PER_PAGE);

        $company = Company::query()->find($normalized);

        if ($company === null) {
            return new JsonResponse(['message' => "No company with CUI {$normalized}."], 404);
        }

        $found = $this->sameAddress->page($company, $page, $perPage);

        return new JsonResponse($found === null ? ['meta' => null, 'data' => []] : [
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $found['total'],
                'capped' => $found['capped'],
                'has_more' => $found['has_more'],
            ],
            'data' => array_map(self::row(...), $found['companies']),
        ]);
    }

    /** @return array{cui: string, name: string, legal_form: string|null, status: string|null} */
    public static function row(Company $company): array
    {
        return ['cui' => $company->cui, 'name' => $company->name, 'legal_form' => $company->legal_form, 'status' => $company->status?->value];
    }
}
