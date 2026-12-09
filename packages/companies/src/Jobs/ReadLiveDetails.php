<?php

declare(strict_types=1);

namespace Kern\Companies\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Kern\Companies\Config\HttpConfig;
use Kern\Companies\Sources\Elicitatie\ElicitatieBusy;
use Kern\Companies\Sources\Elicitatie\ElicitatieRefused;
use Kern\Companies\Sources\Elicitatie\ElicitatieUnavailable;
use Kern\Companies\Sources\Elicitatie\LiveDetails;
use Kern\Companies\Sources\Elicitatie\LiveKind;

/**
 * One record read from e-licitatie in the background, because it was opened and its read is too slow to wait for —
 * an award notice's. Tried once: how it went is recorded, and a record still due is read by a later opening or the
 * background round. Unique by record, so one opened again while its read waits is not queued twice.
 */
final class ReadLiveDetails implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(
        public readonly string $kind,
        public readonly string $number,
    ) {
    }

    public function uniqueId(): string
    {
        return "{$this->kind}:{$this->number}";
    }

    public function handle(LiveDetails $live, HttpConfig $http): void
    {
        $kind = LiveKind::tryFrom($this->kind);

        if ($kind === null || LiveKind::ofNumber($this->number) !== $kind || ! $live->due($kind, $this->number)) {
            return;
        }

        try {
            $live->read($kind, $this->number, $http->timeoutSeconds);
        } catch (ElicitatieUnavailable|ElicitatieRefused|ElicitatieBusy) {
            // Recorded where there was anything to record; the record stays due.
        }
    }
}
