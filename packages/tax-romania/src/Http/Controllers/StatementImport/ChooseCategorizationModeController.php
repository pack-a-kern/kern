<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\StatementImport;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\TaxRomania\StatementImport\Actions\ChooseCategorizationMode;
use Kern\TaxRomania\StatementImport\Enums\ClassificationMode;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * `POST .../wallet/imports/{import}/categorize` — begin the model round in the chosen mode.
 *
 * The categorization gate's one decision: `payee` keeps the long-standing way — one answer per
 * counterparty — and `transaction` asks about each statement line, so a payee's salary and dividends
 * take their own categories. The body carries nothing else; the rows the round reads are the import's
 * own.
 */
final class ChooseCategorizationModeController
{
    public function __invoke(
        Request $request,
        string $subject,
        string $import,
        ChooseCategorizationMode $choose,
    ): JsonResponse {
        $validated = $request->validate([
            'mode' => ['required', 'string', 'in:payee,transaction'],
        ]);

        // Tenant-scoped: another subject's import is not found rather than started.
        $model = StatementImport::query()->findOrFail($import);
        $actor = $request->user()?->getAuthIdentifier();

        try {
            $choose(
                $model,
                ClassificationMode::from($validated['mode']),
                is_scalar($actor) ? (string) $actor : null,
            );
        } catch (ImportNotOpenException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => 'IMPORT_NOT_OPEN'], 409);
        }

        return response()->json(['id' => $model->id, 'status' => $model->status->value], 202);
    }
}
