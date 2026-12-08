<?php

declare(strict_types=1);

namespace Kern\Platform\KeyManagement\Contracts;

use Kern\Platform\KeyManagement\Exceptions\KeyManagementException;
use Kern\Platform\KeyManagement\ValueObjects\WrappedDataKey;

/**
 * A {@see KeyManagementService} that unwraps many DEKs in one round trip — a page of 25 accounts is one call to the
 * KMS, not 25. Optional: {@see \Kern\Platform\KeyManagement\SubjectDekService::preload()} unwraps one at a time
 * through any service without it.
 */
interface UnwrapsDataKeysInBatch
{
    /**
     * @param  list<WrappedDataKey>  $wrapped
     * @return list<string> raw plaintext keys, in the order asked — the same contract as `unwrapDataKey()`.
     *
     * @throws KeyManagementException on any transport, auth, or KMS-side failure.
     */
    public function unwrapDataKeys(array $wrapped): array;
}
