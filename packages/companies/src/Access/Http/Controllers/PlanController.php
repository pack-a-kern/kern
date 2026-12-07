<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Kern\Companies\Access\Http\Actor;
use Kern\Companies\Access\Models\Plan;
use Kern\Companies\Access\Queries\AccessOverview;
use Kern\Companies\Access\Services\PlanLimits;
use Kern\Companies\Access\Services\Plans;

/**
 * The plans, as an administrator edits them. Mounted by the installation behind its own manage permission; the
 * actor is the signed-in person, whose id goes into the audit record.
 */
final readonly class PlanController
{
    /** The largest limit or price accepted: well inside an unsigned 32-bit column. */
    private const int MAX = 1_000_000_000;

    public function __construct(private Plans $plans)
    {
    }

    public function store(Request $request): JsonResponse
    {
        $plan = $this->plans->create($this->limits($request, null), Actor::id($request));

        return new JsonResponse(['plan' => AccessOverview::planRow($plan)], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $this->plans->update($plan, $this->limits($request, $plan), Actor::id($request));

        return new JsonResponse(['plan' => AccessOverview::planRow($plan)]);
    }

    public function makeDefault(Request $request, Plan $plan): Response
    {
        $this->plans->makeDefault($plan, Actor::id($request));

        return new Response(status: 204);
    }

    public function destroy(Request $request, Plan $plan): Response
    {
        $this->plans->delete($plan, Actor::id($request));

        return new Response(status: 204);
    }

    private function limits(Request $request, ?Plan $plan): PlanLimits
    {
        $valid = $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique(Plan::class, 'name')->ignore($plan?->id)],
            'monthlyPriceBani' => ['present', 'nullable', 'integer', 'min:0', 'max:' . self::MAX],
            'requestsPerMinute' => ['present', 'nullable', 'integer', 'min:1', 'max:' . self::MAX],
            'requestsPerDay' => ['present', 'nullable', 'integer', 'min:1', 'max:' . self::MAX],
            'keysPerAccount' => ['present', 'nullable', 'integer', 'min:1', 'max:' . self::MAX],
        ]);

        return new PlanLimits(
            trim((string) $valid['name']),
            self::intOrNull($valid['monthlyPriceBani']),
            self::intOrNull($valid['requestsPerMinute']),
            self::intOrNull($valid['requestsPerDay']),
            self::intOrNull($valid['keysPerAccount']),
        );
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
