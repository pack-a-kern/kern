<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads single facts out of an e-licitatie answer by dotted path — text cut to the column it goes to, sums in
 * hundredths, dates — each null when the answer has nothing usable there. Only the facts asked for are ever read
 * out, so whatever else an answer carries (people's names, e-mails, telephones) is never copied anywhere.
 */
final class Answer
{
    /** @param  array<mixed>  $answer */
    public static function text(array $answer, string $path, int $max = 255): ?string
    {
        $value = Arr::get($answer, $path);

        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $text = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    /** @param  array<mixed>  $answer */
    public static function int(array $answer, string $path): ?int
    {
        $value = Arr::get($answer, $path);

        return is_int($value) || (is_string($value) && preg_match('/^\d{1,18}$/', $value) === 1) ? (int) $value : null;
    }

    /**
     * A sum in hundredths of its currency — bani for lei; null when none is given.
     *
     * @param  array<mixed>  $answer
     */
    public static function minor(array $answer, string $path): ?int
    {
        $value = Arr::get($answer, $path);

        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        $minor = round($value * 100);

        return abs($minor) < 1e17 ? (int) $minor : null;
    }

    /** @param  array<mixed>  $answer */
    public static function date(array $answer, string $path): ?Carbon
    {
        $value = Arr::get($answer, $path);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}(T[\d:.]+([+-]\d{2}:\d{2}|Z)?)?$/', $value) !== 1) {
            return null;
        }

        // In the application's zone: a date is written without its offset, so one kept in e-licitatie's (+02:00 or
        // +03:00) would be read back hours off.
        try {
            return Carbon::parse($value)->setTimezone(date_default_timezone_get());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * A day as e-licitatie wrote it (`2026-08-06T00:00:00+03:00` is the 6th): a day, not a moment, so not moved
     * into another zone, where midnight would fall the day before.
     *
     * @param  array<mixed>  $answer
     */
    public static function day(array $answer, string $path): ?string
    {
        $value = Arr::get($answer, $path);

        return is_string($value) && self::date($answer, $path) !== null ? substr($value, 0, 10) : null;
    }

    /**
     * e-licitatie's id for a record, which every later request is built of: a positive whole number, or the
     * answer is not what it was understood to be.
     *
     * @param  array<mixed>  $answer
     */
    public static function id(array $answer, string $path): int
    {
        $id = self::int($answer, $path);

        if ($id === null || $id < 1) {
            throw ElicitatieRefused::shape("no id at {$path}");
        }

        return $id;
    }

    /**
     * The item a list gives for exactly this number — a search the site ignored answers with another record, which
     * is not this one.
     *
     * @param  list<array<mixed>>  $items
     * @return array<mixed>|null
     */
    public static function itemFor(array $items, string $key, string $number): ?array
    {
        foreach ($items as $item) {
            if (self::text($item, $key) === $number) {
                return $item;
            }
        }

        return null;
    }
}
