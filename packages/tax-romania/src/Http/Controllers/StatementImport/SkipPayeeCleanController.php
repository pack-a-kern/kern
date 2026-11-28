<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\StatementImport;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\TaxRomania\StatementImport\Actions\SkipPayeeClean;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * `POST .../wallet/imports/{import}/payees/skip` — go on from the gate without cleaning.
 *
 * The other way through the review gate: the names are left as they are and the model round begins at
 * once. The same endpoint serves "continue" after a clean could not be reached.
 */
final class SkipPayeeCleanController
{
    public function __invoke(
        Request $request,
        string $subject,
        string $import,
        SkipPayeeClean $skip,
    ): JsonResponse {
        // Tenant-scoped: another subject's import is not found rather than advanced.
        $model = StatementImport::query()->findOrFail($import);
        $actor = $request->user()?->getAuthIdentifier();

        try {
            $skip($model, is_scalar($actor) ? (string) $actor : null);
        } catch (ImportNotOpenException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => 'IMPORT_NOT_OPEN'], 409);
        }

        return response()->json(['id' => $model->id, 'status' => $model->status->value], 202);
    }
}
