<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\StatementImport;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\TaxRomania\StatementImport\Actions\StartPayeeClean;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * `POST .../wallet/imports/{import}/payees/clean` — tidy this statement's payee names before the
 * model sees them.
 *
 * The optional pre-step at the review gate. Accepted rather than answered: the cleaning runs on a
 * queue, and the screen follows its progress over the import's channel, as it does the model calls.
 * Only a person who may act for the subject reaches here, and only their own names are ever sent on.
 */
final class CleanImportPayeesController
{
    public function __invoke(
        Request $request,
        string $subject,
        string $import,
        StartPayeeClean $start,
    ): JsonResponse {
        // Tenant-scoped: another subject's import is not found rather than cleaned.
        $model = StatementImport::query()->findOrFail($import);
        $actor = $request->user()?->getAuthIdentifier();

        if (! is_scalar($actor)) {
            return response()->json(['message' => 'No actor bound.', 'reason' => 'NO_ACTOR'], 403);
        }

        try {
            $start($model, (string) $actor);
        } catch (ImportNotOpenException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => 'IMPORT_NOT_OPEN'], 409);
        }

        return response()->json(['id' => $model->id, 'status' => $model->status->value], 202);
    }
}
