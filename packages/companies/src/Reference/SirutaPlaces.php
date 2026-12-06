<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Illuminate\Support\Str;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Models\TerritorialUnit;

/**
 * Turn a place written as names — a county and a locality, as the registers write them — into SIRUTA codes:
 * the county, and the administrative unit (municipality, town, commune, or a Bucharest sector) the locality is
 * in. The unit, not the village, because that is what a place is counted by: a village names the commune it
 * belongs to. A Bucharest sector is a unit, written in the locality ("Bucureşti Sectorul 1"); a locality written
 * with its unit after a comma ("Sat Dudu, Comuna Chiajna", "Loc. Buftea, Oraş Buftea") is that unit.
 *
 * Names are compared folded — diacritics (either ş or ș; î inside a word as â), case, punctuation and the words a register may or
 * may not prefix ("Municipiul", "Oraș", "Comuna", "Județul") set aside — so "MUNICIPIUL BUCUREŞTI",
 * "Bucureşti" and "BUCURESTI" are one county. A locality is looked for among the county's units first, then
 * among its villages; a village name two communes share answers no unit rather than a guess.
 *
 * A name that matches nothing so is tried once more {@see loose()}: with a, ă, â, î and i read as one letter. The
 * pre-1993 spelling written without diacritics is "TIRGU MURES" for Târgu Mureş, and SIRUTA itself has lost the
 * î in some names ("RIŞCA" for Râşca, "COVĂSINŢ" for Covăsânţ) — no rule of letters turns one into the other,
 * so the vowels are set aside. Only a name one unit (or one commune's villages) answers is taken. The counties are
 * read once per instance, on first use; a county's units and villages (a few hundred rows, of some 17 000)
 * only when a place in it is asked for — one place costs two small indexed reads, a whole re-match 43.
 */
final class SirutaPlaces
{
    /** Words a register may put before a place's name, or leave off — written out or abbreviated ("Com.", "Mun."). */
    private const PREFIXES = '/^(judetul|jud|municipiul|mun|orasul|oras|or|comuna|com|satul|sat|localitatea|loc) /';

    /**
     * The abbreviations the registers write a town's words in, as SIRUTA writes them (folded): "TG-JIU" is
     * Târgu Jiu, "M.CIUC" Miercurea Ciuc, "TR.MAGURELE" Turnu Măgurele, "DR.TR.SEVERIN" Drobeta-Turnu Severin.
     */
    private const ABBREVIATIONS = [
        'tg' => 'targu', 'tr' => 'turnu', 'od' => 'odorheiu', 'm' => 'miercurea', 'sf' => 'sfantu',
        'rm' => 'ramnicu', 'dr' => 'drobeta', 'c lung' => 'campulung',
    ];

    /** What separates a village from its unit: a comma, or a spaced dash ("Sat Dragosloveni - Com. Soveja"). */
    private const UNIT_SEPARATOR = '/,| - /';

    /** @var array<string, array{0: int, 1: int}>|null folded county name → [county SIRUTA code, county number] */
    private ?array $counties = null;

    /** @var array<string, list<array{0: int, 1: int}>> loose county name → the counties of that name */
    private array $looseCounties = [];

    /** @var array<int, true> the counties' SIRUTA codes */
    private array $countyCodes = [];

    /** @var array<int, array<string, list<int>>> county number → folded name → the units of that name */
    private array $units = [];

    /** @var array<int, array<string, list<int>>> county number → folded name → the units its villages of that name are in */
    private array $villages = [];

    /** @var array<int, array<string, list<int>>> county number → loose name → the units of that name */
    private array $looseUnits = [];

    /** @var array<int, array<string, list<int>>> county number → loose name → the units its villages of that name are in */
    private array $looseVillages = [];

    /**
     * @return array{0: int|null, 1: int|null} the county's code and the unit's, each null where it does not resolve
     */
    public function locate(?string $county, ?string $locality): array
    {
        $this->load();
        $loose = $this->looseCounties[self::loose(self::fold($county))] ?? [];
        $found = $this->counties[self::fold($county)] ?? (count($loose) === 1 ? $loose[0] : null);

        if ($found === null) {
            return [null, null];
        }

        [$countyCode, $number] = $found;

        // ONRC writes a village with its unit after a comma ("Sat Dudu, Comuna Chiajna"): the unit answers.
        /** @var non-empty-list<string> $parts */
        $parts = preg_split(self::UNIT_SEPARATOR, (string) $locality);
        $unit = count($parts) > 1 ? $this->unit($number, $parts[count($parts) - 1]) : null;

        return [$countyCode, $unit ?? $this->unit($number, $parts[0], villages: true)];
    }

    /**
     * The unit a name is, or with $villages the unit a village of that name is in — by the folded name, then by
     * the loose one; null where none, or more than one.
     */
    private function unit(int $county, string $name, bool $villages = false): ?int
    {
        $this->loadCounty($county);
        $folded = self::fold($name);

        return self::one($this->units[$county][$folded] ?? ($villages ? $this->villages[$county][$folded] ?? [] : []))
            ?? self::one($this->looseUnits[$county][self::loose($folded)] ?? ($villages ? $this->looseVillages[$county][self::loose($folded)] ?? [] : []));
    }

    /** @param  list<int>  $units */
    private static function one(array $units): ?int
    {
        $units = array_values(array_unique($units));

        return count($units) === 1 ? $units[0] : null;
    }

    /**
     * A place name as it is compared: ASCII, lower-case, single-spaced, without a register's prefix word, its
     * abbreviations written out — and an "î" inside a word read as the "â" the 1993 spelling put there
     * ("Sîngeorgiu" is "Sângeorgiu"). A Bucharest sector written any way is the one SIRUTA names.
     */
    public static function fold(?string $name): string
    {
        $modern = (string) preg_replace('/(?<=\p{L})î(?=\p{L})/u', 'â', mb_strtolower((string) $name));
        $folded = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::ascii($modern)));
        $folded = (string) preg_replace(self::PREFIXES, '', $folded);

        // A word abbreviated wherever it stands, followed by the rest of the name ("dr tr severin").
        foreach (self::ABBREVIATIONS as $short => $long) {
            $folded = (string) preg_replace("/(?<![a-z0-9]){$short} (?=[a-z])/", "{$long} ", $folded);
        }

        return self::sector($folded) ?? $folded;
    }

    /**
     * A Bucharest sector as SIRUTA names it ("bucuresti sectorul 1"), from a name that is the sector and nothing
     * else — "1 Sectorul 1", "Sector 6 Mun. Bucureşti Sectorul 6" — and null for anything more ("PARIS Sectorul 1",
     * a foreign address the payers register files under a sector).
     */
    private static function sector(string $folded): ?string
    {
        if (preg_match('/\bsector(?:ul)? ([1-6])\b/', $folded, $sector) !== 1) {
            return null;
        }

        $rest = trim((string) preg_replace('/\b(?:sector(?:ul)? [1-6]|bucuresti|municipiul|mun|[1-6])\b/', ' ', $folded));

        return $rest === '' ? "bucuresti sectorul {$sector[1]}" : null;
    }

    /**
     * A folded name with its a and i made one letter — a, ă, â, î and i alike, which the old spelling, the new one
     * and SIRUTA's own exchange: "tirgu mures", "targu mures" and "târgu mureş" are all "targu mures".
     */
    public static function loose(string $folded): string
    {
        return strtr($folded, 'i', 'a');
    }

    private function load(): void
    {
        if ($this->counties !== null) {
            return;
        }

        $this->counties = [];
        $counties = TerritorialUnit::query()->where('kind', TerritorialKind::County)->whereNotNull('county_code')
            ->get(['siruta_code', 'name', 'county_code']);

        foreach ($counties as $unit) {
            $this->counties[self::fold($unit->name)] = [$unit->siruta_code, (int) $unit->county_code];
            $this->looseCounties[self::loose(self::fold($unit->name))][] = [$unit->siruta_code, (int) $unit->county_code];
            $this->countyCodes[$unit->siruta_code] = true;
        }
    }

    /** A county's units and villages, by folded name — read on the first place asked for in it. */
    private function loadCounty(int $county): void
    {
        if (isset($this->units[$county])) {
            return;
        }

        $all = TerritorialUnit::query()->where('county_code', $county)->whereNotNull('parent_code')
            ->get(['siruta_code', 'name', 'kind', 'parent_code']);
        $this->units[$county] = [];
        $this->villages[$county] = [];
        $this->looseUnits[$county] = [];
        $this->looseVillages[$county] = [];
        $unitCodes = [];

        // A unit hangs off its county; Bucharest's sectors hang off the municipality, and count as units too.
        foreach ($all as $unit) {
            if (isset($this->countyCodes[(int) $unit->parent_code]) || $unit->kind === TerritorialKind::Sector) {
                $this->units[$county][self::fold($unit->name)][] = $unit->siruta_code;
                $this->looseUnits[$county][self::loose(self::fold($unit->name))][] = $unit->siruta_code;
                $unitCodes[$unit->siruta_code] = true;
            }
        }

        foreach ($all as $unit) {
            if (isset($unitCodes[(int) $unit->parent_code]) && $unit->kind !== TerritorialKind::Sector) {
                $this->villages[$county][self::fold($unit->name)][] = (int) $unit->parent_code;
                $this->looseVillages[$county][self::loose(self::fold($unit->name))][] = (int) $unit->parent_code;
            }
        }
    }
}
