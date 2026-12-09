<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Config\HttpConfig;
use Kern\Companies\Sources\Elicitatie\LiveDetails;
use Kern\Companies\Sources\Elicitatie\LiveKind;
use Kern\Companies\Sources\Elicitatie\RefreshDueLiveDetails;
use Throwable;

/**
 * One round of the background e-licitatie read — the procurement records due, a configured number at a time — or,
 * given a SEAP number, that record read now, due or not. Meant to run often (TaxOS: every ten minutes, as a task);
 * a round with nothing due does nothing.
 */
final class FetchProcurementDetailsCommand extends Command
{
    protected $signature = 'companies:fetch-procurement-details {number? : one SEAP number (DA…, DAN…, CAN…) to read now}';

    protected $description = 'Read from e-licitatie what the procurement reports lack, for the records due or for one number.';

    public function handle(RefreshDueLiveDetails $round, LiveDetails $live, HttpConfig $http): int
    {
        $number = $this->argument('number');

        try {
            if (is_string($number)) {
                $kind = LiveKind::ofNumber($number);

                if ($kind === null) {
                    $this->error('Not a DA, DAN or CAN number.');

                    return self::INVALID;
                }

                $fetch = $live->read($kind, $number, $http->timeoutSeconds);
                $this->info($fetch === null ? 'Already being read.' : "{$number}: {$fetch->status}.");

                return self::SUCCESS;
            }

            $run = $round->run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($run === null ? 'Nothing due, or reads are paused.' : (string) $run->message);

        return self::SUCCESS;
    }
}
