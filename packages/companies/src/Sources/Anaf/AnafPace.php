<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\HttpConfig;
use Kern\Companies\Http\RequestTurn;

/**
 * Keeps requests to ANAF at least `requestIntervalSeconds` apart — across every process at once, not within
 * one: the background refresh and a one-company refresh run in different processes, and the service's limit
 * (one request a second) is the installation's to keep, whoever is asking.
 *
 * The turn is {@see RequestTurn}'s. A caller whose turn has not come waits, no longer than a request itself may
 * take; past that, the wait fails like a request that timed out.
 */
final readonly class AnafPace
{
    public function __construct(
        private RequestTurn $turn,
        private AnafConfig $anaf,
        private HttpConfig $http,
    ) {
    }

    /** Wait for the turn: at most `$waitSeconds` when given (a page being opened), else as long as a request may take. */
    public function await(?int $waitSeconds = null): void
    {
        $this->turn->await('anaf', $this->anaf->requestIntervalSeconds, $waitSeconds ?? $this->http->timeoutSeconds);
    }
}
