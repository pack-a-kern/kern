import { describe, expect, it } from 'vitest';
import { en } from '../../i18n/en';
import type { Dictionary } from '../../i18n/dictionary';
import type { AmountBucket } from '../../types/wallet';
import {
    ANY_AMOUNT,
    amountRangeLabel,
    bucketInRange,
    isAnyAmount,
    isOrderedRange,
    rangeAtStops,
    sliderPosition,
    sliderStops,
} from '../amountRange';

const t = <T>(select: (d: Dictionary) => T): T => select(en);

describe('amountRangeLabel', () => {
    it('names a range by its open and closed ends, in major units', () => {
        expect(amountRangeLabel({ min: null, max: 10_000 }, 'en', t)).toBe('Up to 100');
        expect(amountRangeLabel({ min: 1_250, max: null }, 'en', t)).toBe('From 12.5');
        expect(amountRangeLabel({ min: 10_000, max: 50_000 }, 'en', t)).toBe('100 – 500');
        expect(amountRangeLabel(ANY_AMOUNT, 'en', t)).toBe('Any amount');
    });
});

describe('isAnyAmount', () => {
    it('is any amount only with both ends open', () => {
        expect(isAnyAmount(ANY_AMOUNT)).toBe(true);
        expect(isAnyAmount({ min: 0, max: null })).toBe(false);
        expect(isAnyAmount({ min: null, max: 5_000 })).toBe(false);
    });
});

describe('isOrderedRange', () => {
    it('accepts an open end, equal ends and a range the right way up, and nothing else', () => {
        expect(isOrderedRange({ min: 5, max: null })).toBe(true);
        expect(isOrderedRange({ min: 5, max: 5 })).toBe(true);
        expect(isOrderedRange({ min: 6, max: 5 })).toBe(false);
    });
});

const histogram: AmountBucket[] = [
    { from: 1_000, to: 2_000, count: 3 },
    { from: 2_000, to: 5_000, count: 2 },
    { from: 5_000, to: 10_000, count: 3 },
    { from: 10_000, to: 20_000, count: 2 },
];

describe('the slider', () => {
    const stops = sliderStops(histogram);

    it('stops on every bucket edge', () => {
        expect(stops).toEqual([1_000, 2_000, 5_000, 10_000, 20_000]);
        expect(sliderStops([])).toEqual([]);
    });

    it('puts the handles where a range is, an open end at the end of the scale', () => {
        expect(sliderPosition(ANY_AMOUNT, stops)).toEqual([0, 4]);
        expect(sliderPosition({ min: 2_000, max: 10_000 }, stops)).toEqual([1, 3]);
        // A figure between stops widens to the stops around it.
        expect(sliderPosition({ min: 3_000, max: 6_000 }, stops)).toEqual([1, 3]);
    });

    it('reads the handles back as a range, leaving an end at the edge of the scale open', () => {
        expect(rangeAtStops(stops, 0, 4)).toEqual(ANY_AMOUNT);
        expect(rangeAtStops(stops, 1, 3)).toEqual({ min: 2_000, max: 10_000 });
    });

    it('lights the bars a range lets through', () => {
        const lit = histogram.filter((bucket) => bucketInRange(bucket, { min: 2_000, max: 5_000 }));

        expect(lit.map((bucket) => bucket.from)).toEqual([2_000, 5_000]);
    });
});
