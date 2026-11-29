<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Kern\Platform\Http\StackService;
use Kern\TaxRomania\StatementImport\DataTransferObjects\CleanedPayee;
use Kern\TaxRomania\StatementImport\Exceptions\PayeeCleanUnavailableException;
use Throwable;

/**
 * Cleans payee names by asking the processing plane over the internal network.
 *
 * The same shape as {@see HttpStatementParseGateway}: a shared-secret bearer token and a timeout.
 * What goes out is the list of names and nothing else — no amount, no date, no account, no taxpayer —
 * and nothing about them is logged here.
 */
final readonly class HttpPayeeGateway implements PayeeGateway
{
    /** The longest cleaned name trusted back, matching the cleaner's own cap on the names it reads. */
    private const int MAX_CLEANED_NAME_LENGTH = 512;

    public function __construct(
        private HttpFactory $http,
        private StackService $service,
        private int $timeoutSeconds,
    ) {
    }

    public function clean(array $names): array
    {
        if ($names === []) {
            return [];
        }

        if (! $this->service->hasToken()) {
            throw PayeeCleanUnavailableException::authenticationNotConfigured();
        }

        $payload = [
            'names' => array_map(
                static fn (string $name, int $count): array => ['name' => $name, 'count' => $count],
                array_keys($names),
                array_values($names),
            ),
        ];

        try {
            $response = $this->service->request($this->http, $this->timeoutSeconds)
                ->post($this->service->url('/v1/payees/clean'), $payload);
        } catch (ConnectionException $exception) {
            throw PayeeCleanUnavailableException::requestFailed($exception);
        } catch (Throwable $exception) {
            throw PayeeCleanUnavailableException::requestFailed($exception);
        }

        if ($response->status() === 401) {
            throw PayeeCleanUnavailableException::authenticationNotConfigured();
        }

        if ($response->failed()) {
            throw PayeeCleanUnavailableException::malformedResponse();
        }

        /** @var array<string, mixed>|null $body */
        $body = $response->json();

        if (! is_array($body) || ! is_array($body['results'] ?? null)) {
            throw PayeeCleanUnavailableException::malformedResponse();
        }

        $cleaned = [];

        foreach ($body['results'] as $result) {
            if (! is_array($result) || ! is_string($result['raw'] ?? null)) {
                continue;
            }

            $cleaned[$result['raw']] = new CleanedPayee(
                clean: self::sanitizeCleanedName(is_string($result['clean'] ?? null) ? $result['clean'] : ''),
                type: is_string($result['type'] ?? null) ? $result['type'] : '',
            );
        }

        return $cleaned;
    }

    /**
     * The cleaned name comes from another service, so before it is trusted as a payee name — stored,
     * indexed, later shown or exported — its length is capped and its C0/DEL control characters are
     * stripped. A malformed or oversized reply then cannot become an oversized row or smuggle control
     * bytes downstream; a name emptied by this is treated as unchanged and the row is left as it was.
     * Only the single-byte control range is removed, so valid multi-byte UTF-8 is left intact.
     */
    private static function sanitizeCleanedName(string $name): string
    {
        $withoutControls = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        return mb_substr(trim($withoutControls), 0, self::MAX_CLEANED_NAME_LENGTH);
    }
}
