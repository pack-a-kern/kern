<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Queries\SourceStatus;

/**
 * The record's ingestion state, for an admin screen or a monitor: an overview of every source and the
 * table sizes, and a source's recent run history. Read-only; it reports the run ledger, nothing more.
 */
final class StatusController
{
    public function __construct(private readonly SourceStatus $status)
    {
    }

    public function index(): JsonResponse
    {
        return new JsonResponse($this->status->overview());
    }

    public function show(string $source): JsonResponse
    {
        $name = SourceName::tryFrom($source);

        if ($name === null) {
            return new JsonResponse(['message' => "Unknown source: {$source}."], 404);
        }

        return new JsonResponse([
            'source' => $name->value,
            'runs' => $this->status->history($name, 20),
        ]);
    }
}
