<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

/**
 * The kinds of procurement record e-licitatie is read for, each told by its SEAP number's prefix: a catalogue
 * direct acquisition (`DA…`), a direct award made outside the catalogue and notified (`DAN…`), and a procedure's
 * award notice (`CAN…`).
 */
enum LiveKind: string
{
    case DirectAcquisition = 'da';
    case AwardNotification = 'dan';
    case AwardNotice = 'can';

    /** The kind a SEAP number is of; null for one e-licitatie is not read for, or that is not a number at all. */
    public static function ofNumber(string $number): ?self
    {
        return match (true) {
            preg_match('/^DAN\d{1,12}\z/', $number) === 1 => self::AwardNotification,
            preg_match('/^DA\d{1,12}\z/', $number) === 1 => self::DirectAcquisition,
            preg_match('/^CAN\d{1,12}\z/', $number) === 1 => self::AwardNotice,
            default => null,
        };
    }

    /** Whether opening the record waits for the read, or has it done in the background: a notice's is slow. */
    public function readsInline(): bool
    {
        return $this !== self::AwardNotice;
    }
}
