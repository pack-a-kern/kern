import { useState, type JSX, type PointerEvent } from 'react';
import { Banknote, ChevronDown } from 'lucide-react';
import { Slider } from 'radix-ui';

import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover';
import { PanelButton, PanelInput } from '../panel';
import { useTranslation } from '../../i18n';
import { cn } from '../../lib/utils';
import {
    ANY_AMOUNT,
    amountRangeLabel,
    bucketInRange,
    isAnyAmount,
    isOrderedRange,
    rangeAtStops,
    sliderPosition,
    sliderStops,
    type AmountRange,
} from '../../lib/amountRange';
import { formatNumber } from '../../lib/format';
import { MINOR_PER_MAJOR, typedMinor, type AmountBucket } from '../../types/wallet';

/** A stored end of the range as the box shows it: the major amount, as typed. */
function typedOf(minor: number | null): string {
    return minor === null ? '' : String(minor / MINOR_PER_MAJOR);
}

/**
 * The amount filter: one control like the selects beside it, opening onto the ledger's own amounts.
 *
 * The bars are the control. Each is a stretch of amounts on a 1-2-5 scale, as tall as the number of
 * transactions in it: click one to take that stretch, press and drag across several to take them all.
 * A pointer rather than a mouse, so a finger does the same on a phone. The slider under them moves
 * with the selection and takes it a step at a time from the keyboard; the two boxes take an exact
 * figure when one is wanted. Every bar edge and slider stop is a figure a person would type, so a
 * selection never lands on 137,40.
 *
 * Nothing narrows the list until it is applied — a range is a pair, and half of one, mid-drag, is a
 * different question whose answer would only flicker past.
 */
export default function AmountRangeFilter(props: {
    value: AmountRange;
    onChange: (next: AmountRange) => void;
    /** The currency chosen in the filter beside it, if any — named on the boxes, or explained as absent. */
    currency: string;
    /** How the amounts under the other filters are spread — empty for none, and then no bars are drawn. */
    histogram: readonly AmountBucket[];
}): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.walletTransactions.filters);
    const [open, setOpen] = useState(false);
    const [minTyped, setMinTyped] = useState('');
    const [maxTyped, setMaxTyped] = useState('');
    /** The bar a drag across the bars started on, while one is under way. */
    const [dragFrom, setDragFrom] = useState<number | null>(null);

    const draft: AmountRange = {
        min: minTyped.trim() === '' ? null : typedMinor(minTyped),
        max: maxTyped.trim() === '' ? null : typedMinor(maxTyped),
    };
    const minUnreadable = minTyped.trim() !== '' && draft.min === null;
    const maxUnreadable = maxTyped.trim() !== '' && draft.max === null;
    const upsideDown = !isOrderedRange(draft);
    const applicable = !minUnreadable && !maxUnreadable && !upsideDown;

    const stops = sliderStops(props.histogram);
    const tallest = Math.max(1, ...props.histogram.map((bucket) => bucket.count));
    // What the bars light up and where the handles stand: the boxes, or what is filtering while they
    // cannot be read, so a half-typed figure never throws the picture about.
    const shown = applicable ? draft : props.value;
    const [lower, upper] = sliderPosition(shown, stops);
    const figure = (minor: number): string => formatNumber(minor / MINOR_PER_MAJOR, locale, 2);
    const label = amountRangeLabel(props.value, locale, t);

    const choose = (next: AmountRange): void => {
        props.onChange(next);
        setOpen(false);
    };

    const apply = (): void => {
        if (applicable) {
            choose(draft);
        }
    };

    /** The boxes set to the range between two slider stops. */
    const selectStops = (from: number, to: number): void => {
        const range = rangeAtStops(stops, from, to);

        setMinTyped(typedOf(range.min));
        setMaxTyped(typedOf(range.max));
    };

    /** The bars from one to another, in either order: a bar spans from its stop to the next. */
    const selectBars = (first: number, last: number): void => {
        selectStops(Math.min(first, last), Math.max(first, last) + 1);
    };

    /** Which bar is under the pointer, measured across the row so the gaps between bars count too. */
    const barAt = (event: PointerEvent<HTMLDivElement>): number => {
        const area = event.currentTarget.getBoundingClientRect();
        const share = area.width === 0 ? 0 : (event.clientX - area.left) / area.width;

        return Math.min(props.histogram.length - 1, Math.max(0, Math.floor(share * props.histogram.length)));
    };

    return (
        <Popover
            open={open}
            onOpenChange={(next) => {
                // Opened onto what is filtering, so changing one end does not mean typing both again.
                if (next) {
                    setMinTyped(typedOf(props.value.min));
                    setMaxTyped(typedOf(props.value.max));
                }

                setOpen(next);
            }}
        >
            <PopoverTrigger asChild>
                <button
                    type="button"
                    className="ctl select-trigger w-full"
                    aria-label={`${words.labelAmount}: ${label}`}
                >
                    <span className="flex shrink-0 items-center">
                        <Banknote className="size-3.5" aria-hidden="true" />
                    </span>
                    <span className="min-w-0 flex-1 truncate text-left">
                        {isAnyAmount(props.value) ? (
                            <span className="text-muted-foreground">{label}</span>
                        ) : (
                            <>
                                {label}
                                {props.currency === '' ? null : (
                                    <span className="text-muted-foreground"> {props.currency}</span>
                                )}
                            </>
                        )}
                    </span>
                    <ChevronDown
                        className={cn(
                            'text-muted-foreground size-3.5 shrink-0 transition-transform',
                            open && 'rotate-180',
                        )}
                        aria-hidden="true"
                    />
                </button>
            </PopoverTrigger>

            <PopoverContent align="start" className="amount-panel">
                {/* What is selected, said as it changes: the bars and the slider are pictures of it. */}
                <p className="amount-panel-title" aria-live="polite">
                    {applicable ? amountRangeLabel(draft, locale, t) : label}
                    {props.currency === '' ? null : <span className="text-muted-foreground"> {props.currency}</span>}
                </p>

                {stops.length < 2 ? null : (
                    <div className="flex flex-col gap-1">
                        {/* A drawing for a pointer; the slider under it is the same choice for the
                            keyboard and for a screen reader, so the bars themselves stay out of both. */}
                        <div
                            className="amount-histogram"
                            aria-hidden="true"
                            onPointerDown={(event) => {
                                event.currentTarget.setPointerCapture(event.pointerId);
                                const bar = barAt(event);

                                setDragFrom(bar);
                                selectBars(bar, bar);
                            }}
                            onPointerMove={(event) => {
                                if (dragFrom !== null) {
                                    selectBars(dragFrom, barAt(event));
                                }
                            }}
                            onPointerUp={() => {
                                setDragFrom(null);
                            }}
                            onPointerCancel={() => {
                                setDragFrom(null);
                            }}
                        >
                            {props.histogram.map((bucket) => (
                                <span
                                    key={bucket.from}
                                    className={cn(
                                        'amount-histogram-bar',
                                        bucketInRange(bucket, shown) && 'amount-histogram-bar-on',
                                    )}
                                    title={words.amountBar
                                        .replace(
                                            '{range}',
                                            amountRangeLabel({ min: bucket.from, max: bucket.to }, locale, t),
                                        )
                                        .replace('{count}', String(bucket.count))}
                                >
                                    <span
                                        className="amount-histogram-fill"
                                        style={{ height: `${String((bucket.count / tallest) * 100)}%` }}
                                    />
                                </span>
                            ))}
                        </div>
                        <Slider.Root
                            className="range-slider"
                            min={0}
                            max={stops.length - 1}
                            step={1}
                            minStepsBetweenThumbs={1}
                            value={[lower, upper]}
                            onValueChange={([from, to]) => {
                                selectStops(from ?? 0, to ?? stops.length - 1);
                            }}
                        >
                            <Slider.Track className="range-slider-track">
                                <Slider.Range className="range-slider-range" />
                            </Slider.Track>
                            {(
                                [
                                    [lower, words.amountMin],
                                    [upper, words.amountMax],
                                ] as const
                            ).map(([stop, name]) => (
                                <Slider.Thumb
                                    key={name}
                                    className="range-slider-thumb"
                                    aria-label={name}
                                    aria-valuetext={figure(stops[stop] ?? 0)}
                                />
                            ))}
                        </Slider.Root>
                        <div className="range-slider-ends" aria-hidden="true">
                            <span>{figure(stops[0] ?? 0)}</span>
                            <span>{figure(stops[stops.length - 1] ?? 0)}+</span>
                        </div>
                    </div>
                )}

                <form
                    className="amount-boxes"
                    onSubmit={(event) => {
                        event.preventDefault();
                        apply();
                    }}
                >
                    <PanelInput
                        id="amount-range-min"
                        icon={null}
                        inputMode="decimal"
                        autoComplete="off"
                        placeholder={words.amountMin}
                        aria-label={words.amountMin}
                        aria-invalid={minUnreadable || upsideDown ? true : undefined}
                        {...(props.currency === '' ? {} : { addonEnd: props.currency })}
                        value={minTyped}
                        onChange={(event) => {
                            setMinTyped(event.target.value);
                        }}
                    />
                    <span className="text-muted-foreground" aria-hidden="true">
                        –
                    </span>
                    <PanelInput
                        id="amount-range-max"
                        icon={null}
                        inputMode="decimal"
                        autoComplete="off"
                        placeholder={words.amountMax}
                        aria-label={words.amountMax}
                        aria-invalid={maxUnreadable || upsideDown ? true : undefined}
                        {...(props.currency === '' ? {} : { addonEnd: props.currency })}
                        value={maxTyped}
                        onChange={(event) => {
                            setMaxTyped(event.target.value);
                        }}
                    />
                    {/* Submitted by Enter in either box; the buttons below are its visible face. */}
                    <button type="submit" hidden aria-hidden="true" tabIndex={-1} />
                </form>

                {upsideDown ? (
                    <p className="field-error" role="alert">
                        {words.amountUpsideDown}
                    </p>
                ) : props.currency === '' ? (
                    <p className="field-hint">{words.amountAnyCurrency}</p>
                ) : null}

                <div className="flex justify-end gap-2">
                    <PanelButton
                        variant="outline"
                        disabled={isAnyAmount(props.value) && minTyped === '' && maxTyped === ''}
                        onClick={() => {
                            choose(ANY_AMOUNT);
                        }}
                    >
                        {words.amountClear}
                    </PanelButton>
                    <PanelButton primary disabled={!applicable} onClick={apply}>
                        {words.amountApply}
                    </PanelButton>
                </div>
            </PopoverContent>
        </Popover>
    );
}
