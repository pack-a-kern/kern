<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use RuntimeException;

/**
 * e-licitatie could not answer for now — too many requests, a server error, a timeout. The record is asked again
 * later, after the wait the site named when it named one; nothing is concluded about it.
 */
final class ElicitatieUnavailable extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }
}
