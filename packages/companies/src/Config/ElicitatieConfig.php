<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads e-licitatie's public API for what a procurement record's open-data report lacks.
 *
 * - `baseUrl`, `userAgent`, `referer`: where it is, and how a request presents itself — the site refuses a client
 *   that does not read as a browser, and one that names no referrer.
 * - `requestIntervalSeconds`: the least time between two requests, across every process.
 * - `live`: whether opening a record reads it then; `liveWaitSeconds`, how long that read waits for its turn
 *   before the page is answered without it.
 * - `refreshHours`: how long a record whose state can still change is left before it is read again.
 * - `notFoundRetryDays`: a number e-licitatie does not know, asked again after each of these in turn, then not.
 * - `pauseMinutes`: how long every read stops after a refusal or an answer of a shape not understood.
 * - `maxFailures`: after this many failures in a row (timeouts, server errors) a record is not asked again — some
 *   notices with hundreds of lots take e-licitatie longer than any request may.
 * - `perRun`: how many records one background round reads.
 *
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class ElicitatieConfig
{
    /**
     * @param  list<positive-int>  $notFoundRetryDays
     */
    public function __construct(
        public string $baseUrl,
        public string $userAgent,
        public string $referer,
        public int $requestIntervalSeconds,
        public bool $live,
        public int $liveWaitSeconds,
        public int $refreshHours,
        public array $notFoundRetryDays,
        public int $pauseMinutes,
        public int $maxFailures,
        public int $perRun,
    ) {
    }
}
