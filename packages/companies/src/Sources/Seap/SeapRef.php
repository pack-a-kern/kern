<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

/**
 * A mapped row's pointer at a party or a term not yet known by id — the key {@see SeapReferences} resolves once
 * the batch's new parties and terms are written.
 */
final readonly class SeapRef
{
    private function __construct(public bool $isParty, public string $key)
    {
    }

    public static function party(string $key): self
    {
        return new self(true, $key);
    }

    public static function term(string $key): self
    {
        return new self(false, $key);
    }
}
