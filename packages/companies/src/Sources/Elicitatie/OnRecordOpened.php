<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Contracts\Bus\Dispatcher;
use Kern\Companies\Config\ElicitatieConfig;
use Kern\Companies\Jobs\ReadLiveDetails;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;

/**
 * A procurement record opened: when e-licitatie is read live and the record is due, a quick read is done there and
 * then — briefly waiting its turn, and going without when that does not come or e-licitatie fails — and a slow one
 * is queued, the page showing it as on its way.
 */
final readonly class OnRecordOpened
{
    public function __construct(
        private LiveDetails $live,
        private ElicitatieConfig $config,
        private Dispatcher $bus,
    ) {
    }

    /** The SEAP number e-licitatie knows the record by, when it is of a kind read there. */
    public static function numberOf(SeapContract|SeapDirectAcquisition $row): ?string
    {
        $number = $row instanceof SeapContract ? $row->award_notice_no : $row->number;

        return LiveKind::ofNumber($number) === null ? null : $number;
    }

    public function handle(SeapContract|SeapDirectAcquisition $row): LiveOutcome
    {
        $number = self::numberOf($row);

        if (! $this->config->live || $number === null) {
            return LiveOutcome::Untouched;
        }

        $kind = LiveKind::ofNumber($number);

        if ($kind === null || ! $this->live->due($kind, $number)) {
            return LiveOutcome::Untouched;
        }

        if (! $kind->readsInline()) {
            $this->bus->dispatch(new ReadLiveDetails($kind->value, $number));

            return LiveOutcome::Queued;
        }

        try {
            return $this->live->read($kind, $number, $this->config->liveWaitSeconds) === null ? LiveOutcome::Untouched : LiveOutcome::Read;
        } catch (ElicitatieUnavailable|ElicitatieRefused|ElicitatieBusy) {
            return LiveOutcome::Untouched;
        }
    }
}
