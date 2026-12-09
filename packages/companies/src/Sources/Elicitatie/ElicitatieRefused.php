<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use RuntimeException;

/**
 * e-licitatie refused the requests, or answered in a shape that is not understood: asking again at once would
 * only repeat it — or, with a changed API, misread it — so every read stops for a while.
 */
final class ElicitatieRefused extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }

    public static function shape(string $what): self
    {
        return new self("e-licitatie answered in a shape not understood: {$what}.");
    }
}
