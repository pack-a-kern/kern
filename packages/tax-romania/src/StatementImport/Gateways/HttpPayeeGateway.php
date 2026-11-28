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
                clean: is_string($result['clean'] ?? null) ? $result['clean'] : '',
                type: is_string($result['type'] ?? null) ? $result['type'] : '',
            );
        }

        return $cleaned;
    }
}
