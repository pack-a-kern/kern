<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Queries\SourceStatus;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The record's ingestion state, for an operator: every source with its latest runs and the table sizes, and
 * the copy kept of the file a run read. Read-only; the installing application mounts it behind its own
 * operator check ({@see \Kern\Companies\Http\CompaniesRoutes::status()}).
 */
final class StatusController
{
    public function __construct(
        private readonly SourceStatus $status,
        private readonly ObjectStore $store,
    ) {
    }

    public function index(): JsonResponse
    {
        return new JsonResponse($this->status->overview());
    }

    /** Every file a source keeps a copy of, newest first, a page at a time (`page`). An unknown source is a 404. */
    public function files(Request $request, string $source): JsonResponse
    {
        $name = SourceName::tryFrom($source);

        if ($name === null) {
            return new JsonResponse(['message' => 'No such source.'], 404);
        }

        /** @var array{page?: int|string|null} $input */
        $input = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:100000']]);

        return new JsonResponse($this->status->files($name, (int) ($input['page'] ?? 1)));
    }

    /**
     * The evidence copy of the file a run read, exactly as it was downloaded, streamed — a register is
     * hundreds of megabytes and is never held whole in memory. Found by the run, never by a path from the
     * request: the key comes from the ledger, so nothing outside the evidence a run recorded can be asked for.
     */
    public function evidence(string $run): StreamedResponse|JsonResponse
    {
        $record = SourceRun::query()->find($run);
        $stream = $record?->evidence_key === null ? null : $this->store->readStream($record->evidence_key);

        if ($stream === null) {
            return new JsonResponse(['message' => 'No evidence copy is kept for this run.'], 404);
        }

        $name = $record->resource_name ?? basename((string) $record->evidence_key);

        return new StreamedResponse(static function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            // The name as the publisher gave it, and a plain-ASCII form of it for clients that read no other.
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $name,
                (string) preg_replace('/[^\x20-\x7e]|[\/\\\\%"]/', '_', $name),
            ),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
