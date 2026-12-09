<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Contracts\Cache\LockTimeoutException;
use JsonException;
use Kern\Companies\Config\ElicitatieConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\DestinationNotAllowed;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Http\RequestTurn;
use Throwable;

/**
 * The calls to e-licitatie's public API: a list searched by a SEAP number, and a record's view by e-licitatie's id.
 * Everything leaves through the {@see HttpFetcher}, so the host is allow-listed, presented as a browser coming from
 * the site — it refuses anything else — and each request waits its turn, across every process.
 *
 * An answer is sorted here: a view that is not there is null; too many requests, a server error or a timeout is
 * {@see ElicitatieUnavailable}; a refusal, a request the site calls wrong, or JSON of an unexpected shape is
 * {@see ElicitatieRefused}.
 */
final readonly class ElicitatieClient
{
    private const SOURCE = 'elicitatie';

    public function __construct(
        private HttpFetcher $fetcher,
        private ElicitatieConfig $config,
        private RequestTurn $turn,
    ) {
    }

    /**
     * The items on the first page of a list searched for a SEAP number.
     *
     * @param  array<string, mixed>  $search
     * @return list<array<mixed>>
     */
    public function search(string $path, array $search, int $waitSeconds): array
    {
        $answer = $this->json($this->send($waitSeconds, fn (): FetchResponse => $this->fetcher->post(
            $this->config->baseUrl . $path,
            json_encode($search, JSON_THROW_ON_ERROR),
            [...$this->headers(), 'Content-Type' => 'application/json'],
        )), $path);

        if ($answer === null || ! array_key_exists('items', $answer) || ! is_array($answer['items']) || ! array_is_list($answer['items'])) {
            throw ElicitatieRefused::shape("{$path} has no list of items");
        }

        return array_values(array_filter($answer['items'], is_array(...)));
    }

    /**
     * A record's view; null when e-licitatie has no such record.
     *
     * @return array<string, mixed>|null
     */
    public function view(string $path, int $waitSeconds): ?array
    {
        $answer = $this->json($this->send($waitSeconds, fn (): FetchResponse => $this->fetcher->get($this->config->baseUrl . $path, $this->headers())), $path);

        if ($answer === []) {
            throw ElicitatieRefused::shape("{$path} is empty");
        }

        return $answer;
    }

    /** @param  callable(): FetchResponse  $request */
    private function send(int $waitSeconds, callable $request): FetchResponse
    {
        try {
            $this->turn->await(self::SOURCE, $this->config->requestIntervalSeconds, $waitSeconds);
        } catch (LockTimeoutException) {
            throw new ElicitatieBusy('Waited too long for a turn to ask e-licitatie.');
        }

        try {
            return $request();
        } catch (DestinationNotAllowed $e) {
            throw new ElicitatieRefused($e->getMessage());
        } catch (Throwable $e) {
            throw new ElicitatieUnavailable('e-licitatie did not answer: ' . $e::class . '.');
        }
    }

    /** @return array<mixed>|null null for a 404 */
    private function json(FetchResponse $response, string $path): ?array
    {
        $status = $response->status;

        if ($status === 404) {
            return null;
        }

        if ($status === 408 || $status === 429 || $status >= 500) {
            throw new ElicitatieUnavailable("e-licitatie answered {$status} for {$path}.", $status, self::retryAfter($response));
        }

        if (! $response->successful()) {
            throw new ElicitatieRefused("e-licitatie answered {$status} for {$path}.", $status);
        }

        try {
            return $response->json();
        } catch (JsonException) {
            throw ElicitatieRefused::shape("{$path} is not JSON");
        }
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'User-Agent' => $this->config->userAgent,
            'Referer' => $this->config->referer,
            'Accept' => 'application/json, text/plain, */*',
        ];
    }

    /** The seconds a `Retry-After` header asks for, when it gives them as a number; its date form is not read. */
    private static function retryAfter(FetchResponse $response): ?int
    {
        foreach ($response->headers as $name => $value) {
            if (strcasecmp($name, 'Retry-After') === 0 && preg_match('/^\s*(\d{1,6})\s*$/', $value, $m) === 1) {
                return (int) $m[1];
            }
        }

        return null;
    }
}
