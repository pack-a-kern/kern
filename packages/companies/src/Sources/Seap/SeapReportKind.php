<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Support\Str;
use Kern\Companies\Sources\DataGov\ResourceRef;

/**
 * The kinds of report ADR publishes each quarter in "Achiziții publice {year}" that the record reads, in the
 * order a year's files are loaded: procedures before the contracts that name them (a contract whose procedure
 * is not loaded yet is linked once it is). The invitations under a dynamic purchasing system are not read —
 * a hundred rows a quarter, with no winner.
 *
 * A file is told apart by the publisher's title for it as well as its name: ADR names some files generically
 * (`achizitii.xlsx`) but titles every one ("Achizitii directe TIII 2026"). Its header then has the last word —
 * each kind has a column no other kind's report carries ({@see columns()}, {@see confirmedBy()}).
 */
enum SeapReportKind: string
{
    case Procedures = 'procedures';
    case Contracts = 'contracts';
    case AwardsWithoutCall = 'awards_without_call';
    case ContractChanges = 'contract_changes';
    case DirectAcquisitions = 'direct_acquisitions';
    case DirectAwardNotices = 'direct_award_notices';

    /**
     * Each kind's words in a title or file name, accents and case aside. Read in this order: the contract
     * changes and the awards without a call also speak of contracts and of an initiation notice.
     */
    private const PATTERNS = [
        'contract_changes' => '/modificare[- _]contract/',
        'awards_without_call' => '/fara[- _]anunt[- _]de[- _]initiere/',
        'procedures' => '/anunturi[- _]de[- _]in(i)?tiere/',
        'direct_award_notices' => '/notificari[- _]de[- _]atribuire/',
        // "achiziii" is ADR's own misspelling in the 2022 file names.
        'direct_acquisitions' => '/achizi(t)?ii[- _]directe/',
        'contracts' => '/contracte/',
    ];

    /** The kind of report a catalogue file is, or null for one the record does not read. */
    public static function of(ResourceRef $file): ?self
    {
        $name = mb_strtolower(Str::ascii("{$file->title} {$file->fileName}"));

        foreach (self::PATTERNS as $kind => $pattern) {
            if (preg_match($pattern, $name) === 1) {
                return self::from($kind);
            }
        }

        return null;
    }

    /**
     * The column only this kind's report carries — how a header shows which kind a file is — under each name ADR
     * has given it, today's first. The contract changes of 2024's first two quarters are an older form, whose
     * column carries its section number, misspelt as published.
     *
     * @return non-empty-list<string>
     */
    public function columns(): array
    {
        return match ($this) {
            self::Procedures => ['denumire procedura'],
            self::Contracts => ['numar lot'],
            self::AwardsWithoutCall => ['denumire contract'],
            self::ContractChanges => ['descrierea modificarilor', 'secunea vii.2.1) descrierea modificarilor'],
            self::DirectAcquisitions => ['numar achizitie directa'],
            self::DirectAwardNotices => ['numar notificare'],
        };
    }

    /**
     * The kind a file's header shows it is: this one, the kind its title promised, when its own column is there;
     * otherwise the one kind whose column is; null when none is, or several. ADR now and then titles a file as a
     * kind it is not — its T2 2025 "awards without a prior notice" holds the direct-award notifications.
     *
     * @param  list<string>  $columns  the header, lower-cased and trimmed as the readers give it
     */
    public function confirmedBy(array $columns): ?self
    {
        if ($this->shownBy($columns)) {
            return $this;
        }

        $shown = array_values(array_filter(self::cases(), static fn (self $kind): bool => $kind->shownBy($columns)));

        return count($shown) === 1 ? $shown[0] : null;
    }

    /** @param  list<string>  $columns */
    private function shownBy(array $columns): bool
    {
        return array_intersect($this->columns(), $columns) !== [];
    }

    /** A report of signed contracts — with or without a call — whose lines are put back together as contracts. */
    public function isContracts(): bool
    {
        return $this === self::Contracts || $this === self::AwardsWithoutCall;
    }

    /** Where the kind comes in a year's load: its position among the cases. */
    public function order(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
