<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Enums\SeapTermKind;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Models\SeapCpvCode;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\SeapTerm;
use Kern\Companies\Support\FiscalCode;

/**
 * The parties, terms and CPV codes a SEAP import points its facts at — each stored once, by its identity.
 *
 * A batch of rows is read in two passes. Mapping a row names what it points at ({@see party()}, {@see term()},
 * {@see cpv()}): those calls only note what is new and hand back a {@see SeapRef}. {@see flush()} then writes
 * everything new in one statement per table and reads the ids back in one query each, and {@see resolve()}
 * turns the batch's refs into those ids. What an import has already resolved is remembered for the rest of
 * it, so a party seen in every row of a file is written once, not per batch.
 */
final class SeapReferences
{
    private const NAME_WIDTH = 255;

    private const LABEL_WIDTH = 255;

    /** @var array<string, int> party key => id */
    private array $parties = [];

    /** @var array<string, array{party_key: string, cui: string|null, foreign_code: string|null, name: string}> */
    private array $newParties = [];

    /** @var array<string, int> "kind\0label" => id */
    private array $terms = [];

    /** @var array<string, array{kind: string, label: string}> */
    private array $newTerms = [];

    /** @var array<string, true> */
    private array $cpvCodes = [];

    /** @var array<string, array{code: string, label: string}> */
    private array $newCpvCodes = [];

    public function __construct(private readonly BulkUpsert $writer)
    {
    }

    /**
     * A party by its fiscal code and name as the report writes them: a Romanian code is its CUI, anything else
     * that carries a digit is a foreign code kept as written, and with neither the name alone identifies it.
     * Null when the row names no one.
     */
    public function party(?string $code, ?string $name): ?SeapRef
    {
        $name = $name === null ? null : mb_substr($name, 0, self::NAME_WIDTH);
        $cui = FiscalCode::normalize($code);
        $foreign = $cui === null ? FiscalCode::foreign($code) : null;
        $key = self::partyKey($cui, $foreign, $name);

        if ($key === null) {
            return null;
        }

        if (! isset($this->parties[$key])) {
            $this->newParties[$key] = [
                'party_key' => $key,
                'cui' => $cui,
                'foreign_code' => $foreign,
                'name' => $name ?? $cui ?? (string) $foreign,
            ];
        }

        return SeapRef::party($key);
    }

    public function term(SeapTermKind $kind, ?string $label): ?SeapRef
    {
        if ($label === null) {
            return null;
        }

        $label = mb_substr($label, 0, self::LABEL_WIDTH);
        $key = "{$kind->value}\0{$label}";

        if (! isset($this->terms[$key])) {
            $this->newTerms[$key] = ['kind' => $kind->value, 'label' => $label];
        }

        return SeapRef::term($key);
    }

    /** The CPV code itself is the key the facts hold; noting it keeps its label, once. */
    public function cpv(?string $code, ?string $label): ?string
    {
        if ($code === null) {
            return null;
        }

        if (! isset($this->cpvCodes[$code])) {
            $this->newCpvCodes[$code] = ['code' => $code, 'label' => mb_substr($label ?? $code, 0, self::LABEL_WIDTH)];
        }

        return $code;
    }

    /** Write what the batch named that is not stored yet, and learn its ids. */
    public function flush(): void
    {
        if ($this->newParties !== []) {
            $now = Carbon::now()->toDateTimeString();
            $rows = array_map(static fn (array $party): array => $party + ['created_at' => $now, 'updated_at' => $now], array_values($this->newParties));

            // A name read again replaces the one kept: the party's current name is the latest the reports give.
            $this->writer->write((new SeapParty())->getTable(), $rows, ['party_key'], ['name', 'updated_at']);

            foreach (SeapParty::query()->whereIn('party_key', array_keys($this->newParties))->get(['id', 'party_key']) as $party) {
                $this->parties[$party->party_key] = $party->id;
            }

            $this->newParties = [];
        }

        if ($this->newTerms !== []) {
            $this->writer->write((new SeapTerm())->getTable(), array_values($this->newTerms), ['kind', 'label'], []);

            foreach (SeapTerm::query()->whereIn('label', array_column($this->newTerms, 'label'))->get(['id', 'kind', 'label']) as $term) {
                $this->terms["{$term->kind->value}\0{$term->label}"] = $term->id;
            }

            $this->newTerms = [];
        }

        if ($this->newCpvCodes !== []) {
            $this->writer->write((new SeapCpvCode())->getTable(), array_values($this->newCpvCodes), ['code'], ['label']);
            $this->cpvCodes += array_fill_keys(array_keys($this->newCpvCodes), true);
            $this->newCpvCodes = [];
        }
    }

    /**
     * A mapped row as it is written: each ref replaced by its id. {@see flush()} must have run since the row
     * was mapped.
     *
     * @param  array<string, scalar|SeapRef|null>  $row
     * @return array<string, scalar|null>
     */
    public function resolve(array $row): array
    {
        return array_map(fn (mixed $value): mixed => $value instanceof SeapRef ? $this->id($value) : $value, $row);
    }

    public function id(SeapRef $ref): int
    {
        return ($ref->isParty ? $this->parties : $this->terms)[$ref->key];
    }

    /**
     * A party's identity: `ro:` and its CUI, `x:` and its foreign code with the spacing and case a report may
     * vary dropped, or `n:` and a hash of its name, accents, case and spacing aside — never longer than the
     * column whatever the name's length.
     */
    private static function partyKey(?string $cui, ?string $foreign, ?string $name): ?string
    {
        $foreignKey = $foreign === null ? '' : strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $foreign));
        $nameKey = $name === null ? '' : trim((string) preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($name))));

        return match (true) {
            $cui !== null => "ro:{$cui}",
            $foreignKey !== '' => 'x:' . substr($foreignKey, 0, 62),
            $nameKey !== '' => 'n:' . sha1($nameKey),
            default => null,
        };
    }
}
