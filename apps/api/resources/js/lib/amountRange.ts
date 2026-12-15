import type { Dictionary } from '../i18n/dictionary';
import { formatNumber } from './format';
import { MINOR_PER_MAJOR, type AmountBucket } from '../types/wallet';

/** How much, in minor units, whichever way the money went. Either end may be open; both are inclusive. */
export interface AmountRange {
    min: number | null;
    max: number | null;
}

export const ANY_AMOUNT: AmountRange = { min: null, max: null };

/** Whether a range narrows by anything at all. */
export function isAnyAmount(range: AmountRange): boolean {
    return range.min === null && range.max === null;
}

/** Whether a range can be asked for: an upside-down one is refused by the server, and narrows nothing. */
export function isOrderedRange(range: AmountRange): boolean {
    return range.min === null || range.max === null || range.min <= range.max;
}

/** A range in the reader's words — "Up to 100", "100 – 500", "From 1.000". */
export function amountRangeLabel(
    range: AmountRange,
    locale: string,
    t: <T>(select: (d: Dictionary) => T) => T,
): string {
    const words = t((d) => d.pages.walletTransactions.filters);
    const amount = (minor: number): string => formatNumber(minor / MINOR_PER_MAJOR, locale, 2);

    if (range.min !== null && range.max !== null) {
        return words.amountBetween.replace('{min}', amount(range.min)).replace('{max}', amount(range.max));
    }

    if (range.min !== null) {
        return words.amountFrom.replace('{amount}', amount(range.min));
    }

    return range.max === null ? words.anyAmount : words.amountUpTo.replace('{amount}', amount(range.max));
}

/** The slider's stops: every bucket's lower edge and the last one's upper edge. */
export function sliderStops(histogram: readonly AmountBucket[]): number[] {
    const first = histogram[0];

    return first === undefined ? [] : [first.from, ...histogram.map((bucket) => bucket.to)];
}

/**
 * Where a range puts the slider's two handles, as stops: the lower at the last stop at or under its
 * minimum, the upper at the first at or over its maximum. An open end sits at the end of the scale.
 */
export function sliderPosition(range: AmountRange, stops: readonly number[]): [number, number] {
    const last = stops.length - 1;
    const { min, max } = range;
    const lower = min === null ? 0 : stops.reduce((found, stop, index) => (stop <= min ? index : found), 0);
    const upper = max === null ? last : stops.findIndex((stop) => stop >= max);

    return [lower, upper === -1 ? last : upper];
}

/** The range two handles stand for. A handle at either end of the scale leaves that end open. */
export function rangeAtStops(stops: readonly number[], lower: number, upper: number): AmountRange {
    return {
        min: lower <= 0 ? null : (stops[lower] ?? null),
        max: upper >= stops.length - 1 ? null : (stops[upper] ?? null),
    };
}

/** Whether a bucket holds any amount the range lets through — drawn lit on the histogram. */
export function bucketInRange(bucket: AmountBucket, range: AmountRange): boolean {
    return (range.min === null || bucket.to > range.min) && (range.max === null || bucket.from <= range.max);
}
