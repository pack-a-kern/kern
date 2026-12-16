<?php

declare(strict_types=1);

namespace Kern\Investments\Tests\Unit\Parsing\TreasuryOrderParserTest;

use Kern\Investments\Enums\PayoutKind;
use Kern\Investments\Parsing\Orders\OrderIssue;
use Kern\Investments\Parsing\Orders\OrderPayout;
use Kern\Investments\Parsing\Orders\TreasuryOrderParser;
use Kern\Investments\Parsing\ParseFailure;
use Kern\Legislation\Parsing\LegislatieJustRoHtmlParser;
use Kern\Legislation\Parsing\ParsedSection;

/**
 * A Ministry of Finance order as legislatie.just.ro serves it — public, the Official Gazette's text — changed
 * where a test says: its first provisions, as kern/legislation reads them.
 *
 * @return list<ParsedSection>
 */
function order(string $name, array $changes = []): array
{
    $html = strtr((string) file_get_contents(__DIR__ . "/../../Fixtures/orders/{$name}.html"), $changes);

    return (new LegislatieJustRoHtmlParser())->parse($html)->topLevelSections;
}

/** @return list<string> */
function dates(OrderIssue $issue, PayoutKind $kind): array
{
    return array_values(array_map(
        fn (OrderPayout $p): string => $p->paymentDate->format('Y-m-d'),
        array_filter($issue->payouts, fn (OrderPayout $p): bool => $p->kind === $kind),
    ));
}

it('reads every issue a Fidelis order’s final terms set, as the order sets them', function (): void {
    $issues = TreasuryOrderParser::fidelis(order('fidelis-terms'));
    $first = $issues[0];
    $euro = $issues[2];

    expect(array_map(fn (OrderIssue $i): ?string => $i->symbol, $issues))->toBe(['R2810B', 'R2810A', 'R2910BE', 'R2910CE', 'R3010A', 'R3610A', 'R3610AE'])
        ->and($first->isin)->toBe('ROQEJCC1VXP7')
        ->and($first->currency)->toBe('RON')
        ->and($first->faceValue)->toBe('100')
        ->and($first->ratePercent)->toBe('7.60')
        ->and($first->issueDate->format('Y-m-d'))->toBe('2026-10-14')
        ->and($first->maturityDate->format('Y-m-d'))->toBe('2028-10-14')
        // "Perioada ofertei: 2 octombrie 2026-9 octombrie 2026": days before the issue date.
        ->and($first->offerStartsOn?->format('Y-m-d'))->toBe('2026-10-02')
        ->and($first->offerEndsOn?->format('Y-m-d'))->toBe('2026-10-09')
        ->and(dates($first, PayoutKind::COUPON))->toBe(['2027-10-14', '2028-10-14'])
        ->and($first->payouts[0]->recordDate?->format('Y-m-d'))->toBe('2027-10-05')
        ->and(dates($first, PayoutKind::PRINCIPAL))->toBe(['2028-10-14'])
        ->and($euro->currency)->toBe('EUR')
        ->and($euro->ratePercent)->toBe('5.50')
        ->and(dates($issues[5], PayoutKind::COUPON))->toHaveCount(10);
});

it('reads a Fidelis order of the older layouts: its opening a block of labels then values, or a table; its terms a table of their own', function (): void {
    // Order 691/2021: annex 1 lists its opening labels, then their values; annexes 2 and 3 print them in a
    // table, the terms in a second, with "Rata dobânzii (Rata cuponului)" and "Datele de plată".
    $issues = TreasuryOrderParser::fidelis(order('fidelis-terms-2021'));
    $two = $issues[1];

    expect(array_map(fn (OrderIssue $i): array => [$i->symbol, $i->isin, $i->currency, $i->ratePercent], $issues))->toBe([
        ['R2207A', 'RO5O4PH7MDL6', 'RON', '2.95'],
        ['R2307A', 'ROTWSR4X3BI9', 'RON', '3.25'],
        ['R2307AE', 'ROWZDXY07216', 'EUR', '1.00'],
    ])
        ->and($two->issueDate->format('Y-m-d'))->toBe('2021-07-15')
        ->and($two->maturityDate->format('Y-m-d'))->toBe('2023-07-15')
        ->and(dates($two, PayoutKind::COUPON))->toBe(['2022-07-15', '2023-07-15'])
        ->and($two->payouts[1]->recordDate?->format('Y-m-d'))->toBe('2023-07-06');
});

/** @return list<string> each coupon's period, "from – to" */
function periods(OrderIssue $issue): array
{
    return array_values(array_map(
        fn (OrderPayout $p): string => $p->periodStart?->format('Y-m-d') . ' – ' . $p->periodEnd?->format('Y-m-d'),
        array_filter($issue->payouts, fn (OrderPayout $p): bool => $p->kind === PayoutKind::COUPON),
    ));
}

it('reads each Fidelis coupon’s period, however the order lays the periods out', function (): void {
    // 2026: the froms stacked in one cell, the tos beside them. 2021: a row per period, or the periods
    // stacked in one cell, each from and to on a line.
    $twentySix = TreasuryOrderParser::fidelis(order('fidelis-terms'))[0];
    $twentyOne = TreasuryOrderParser::fidelis(order('fidelis-terms-2021'));

    expect(periods($twentySix))->toBe(['2026-10-14 – 2027-10-13', '2027-10-14 – 2028-10-13'])
        ->and(array_map(periods(...), $twentyOne))->toBe([
            ['2021-07-15 – 2022-07-14'],
            ['2021-07-15 – 2022-07-14', '2022-07-15 – 2023-07-14'],
            ['2021-07-15 – 2022-07-14', '2022-07-15 – 2023-07-14'],
        ]);
});

it('reads the periods however the 2026 orders print them, and leaves without one the coupon an order left out', function (): void {
    // Order 1.005/2026: a row per period, a cell stacking them, or a cell beside an empty one; its annex 5
    // lists three periods for four coupons. Order 1.178/2026, annex 1: the periods under the heading, in its cell.
    $august = TreasuryOrderParser::fidelis(order('fidelis-terms-2026-08'));
    $september = TreasuryOrderParser::fidelis(order('fidelis-terms-2026-09'));

    expect(periods($august[0]))->toBe(['2026-08-19 – 2027-08-18', '2027-08-19 – 2028-08-18'])
        ->and(periods($august[1]))->toBe(['2026-08-19 – 2027-08-18', '2027-08-19 – 2028-08-18'])
        ->and(periods($august[3]))->toHaveCount(3)
        ->and(periods($august[4]))->toBe(['2026-08-19 – 2027-08-18', '2027-08-19 – 2028-08-18', '2028-08-19 – 2029-08-18', ' – '])
        ->and(periods($august[5])[9])->toBe('2035-08-19 – 2036-08-18')
        ->and(periods($september[0]))->toBe(['2026-09-16 – 2027-09-15', '2027-09-16 – 2028-09-15']);
});

it('reads the tos run together on one line beside froms a line each', function (): void {
    // Order 2.961/2020, annex 2: "3 decembrie 2021 3 decembrie 2022 3 decembrie 2023" in one line.
    $together = TreasuryOrderParser::fidelis(order('fidelis-terms', [
        'id="id_parA1362">13 octombrie 2027 <!----></span><span class="S_PAR" style="display: block; color:black;" id="id_parA1363">13 octombrie 2028' => 'id="id_parA1362">13 octombrie 2027 13 octombrie 2028',
    ]))[0];

    expect(periods($together))->toBe(['2026-10-14 – 2027-10-13', '2027-10-14 – 2028-10-13']);
});

it('reads an issue whose period the order misprints, its coupons without periods', function (): void {
    // Order 848/2026, annex 5: "14 iuie 2029" — iunie or iulie. The bond and its coupons still read.
    $issue = TreasuryOrderParser::fidelis(order('fidelis-terms', ['id="id_parA1363">13 octombrie 2028' => 'id="id_parA1363">13 octombie 2028']))[0];

    expect(periods($issue))->toBe([' – ', ' – '])
        ->and(dates($issue, PayoutKind::COUPON))->toBe(['2027-10-14', '2028-10-14']);
});

it('fails a Fidelis order whose periods do not read', function (): void {
    expect(fn () => TreasuryOrderParser::fidelis(order('fidelis-terms', ['id="id_parA1359">14 octombrie 2026' => 'id="id_parA1359">oricând'])))
        ->toThrow(ParseFailure::class, 'Perioada de dobândă');
});

it('reads a Fidelis order however it words what it prints the same', function (array $changes, string $rate): void {
    $first = TreasuryOrderParser::fidelis(order('fidelis-terms', $changes))[0];

    expect([$first->currency, $first->faceValue, $first->ratePercent, dates($first, PayoutKind::COUPON)])
        ->toBe(['RON', '100', $rate, ['2027-10-14', '2028-10-14']]);
})->with([
    'its currency capitalised' => [['100 lei' => '100 Lei'], '7.60'],
    'a rate of whole percents' => [['7,60% pe an' => '7% pe an'], '7'],
    'a rate with a point' => [['7,60% pe an' => '7.60% pe an'], '7.60'],
    'a rate spaced from its sign' => [['7,60% pe an' => '7,60 % pe an'], '7.60'],
    'its last date after "respectiv"' => [['14 octombrie 2027, 14 octombrie 2028' => '14 octombrie 2027, respectiv 14 octombrie 2028'], '7.60'],
    'its annex opening with a mark' => [['<span class="A_PAR">TERMENI FINALI' => '<span class="A_PAR">+ TERMENI FINALI'], '7.60'],
]);

it('reads when a Fidelis issue can be subscribed, however the older terms space it, and none where it does not read', function (): void {
    // 2021: "22 iunie 2021- 12 iulie 2021", a space after the dash.
    $older = TreasuryOrderParser::fidelis(order('fidelis-terms-2021'))[1];
    $unread = TreasuryOrderParser::fidelis(order('fidelis-terms', ['2 octombrie 2026-9 octombrie 2026' => 'în curând']))[0];

    expect([$older->offerStartsOn?->format('Y-m-d'), $older->offerEndsOn?->format('Y-m-d')])->toBe(['2021-06-22', '2021-07-12'])
        // The bond still reads: only when it could be bought is not known.
        ->and([$unread->offerStartsOn, $unread->offerEndsOn])->toBe([null, null])
        ->and($unread->symbol)->toBe('R2810B');
});

it('reads every issue a Tezaur prospectus launches, each coupon with its period', function (): void {
    $issues = TreasuryOrderParser::tezaur(order('tezaur-prospectus'));
    $three = $issues[1];

    expect(array_map(fn (OrderIssue $i): ?string => $i->issueCode, $issues))->toBe(['0228', '0229', '0230'])
        ->and($three->isin)->toBeNull()
        ->and($three->currency)->toBe('RON')
        ->and($three->faceValue)->toBe('1')
        ->and($three->ratePercent)->toBe('7.00')
        ->and($three->issueDate->format('Y-m-d'))->toBe('2026-11-10')
        ->and($three->maturityDate->format('Y-m-d'))->toBe('2029-11-10')
        ->and($three->offerStartsOn?->format('Y-m-d'))->toBe('2026-10-05')
        ->and($three->offerEndsOn?->format('Y-m-d'))->toBe('2026-11-06')
        // A payment on a day that is not a working day moves, as the schedule prints it.
        ->and(dates($three, PayoutKind::COUPON))->toBe(['2027-11-10', '2028-11-10', '2029-11-12'])
        ->and($three->payouts[0]->periodStart?->format('Y-m-d'))->toBe('2026-11-10')
        ->and($three->payouts[0]->periodEnd?->format('Y-m-d'))->toBe('2027-11-09')
        ->and(dates($three, PayoutKind::PRINCIPAL))->toBe(['2029-11-12']);
});

it('reads a Tezaur prospectus however its table of issues names its first column', function (string $heading): void {
    // "Cod emisiune" in the prospectuses of 2018-2020, "Codulemisiunii" in order 123/2026.
    $issues = TreasuryOrderParser::tezaur(order('tezaur-prospectus', ['>Codul emisiunii<' => ">{$heading}<"]));

    expect(array_map(fn (OrderIssue $i): ?string => $i->issueCode, $issues))->toBe(['0228', '0229', '0230']);
})->with(['Cod emisiune', 'Codulemisiunii', 'CODUL EMISIUNII']);

it('reads a Tezaur prospectus that prints every schedule in one table, each issue its own', function (): void {
    // The three schedules one after another in a single table, each from its own "Cod emisiune" row.
    $cell = '<td style="border: 1px solid black;white-space:pre" colspan="3" align="" rowspan="">Cod emisiune';
    $issues = TreasuryOrderParser::tezaur(order('tezaur-prospectus', ['</table><table style="display: block; color:black;"><tr>' . $cell => '<tr>' . $cell]));

    expect(array_map(fn (OrderIssue $i): ?string => $i->issueCode, $issues))->toBe(['0228', '0229', '0230'])
        ->and(dates($issues[0], PayoutKind::COUPON))->toBe(['2027-11-10'])
        ->and(dates($issues[1], PayoutKind::COUPON))->toBe(['2027-11-10', '2028-11-10', '2029-11-12'])
        ->and(dates($issues[1], PayoutKind::PRINCIPAL))->toBe(['2029-11-12'])
        ->and(count(dates($issues[2], PayoutKind::COUPON)))->toBe(5)
        ->and(dates($issues[2], PayoutKind::PRINCIPAL))->toBe(['2031-11-10']);
});

it('reads an order of the other programme as no issue', function (): void {
    expect(TreasuryOrderParser::tezaur(order('fidelis-terms')))->toBe([])
        ->and(TreasuryOrderParser::fidelis(order('tezaur-prospectus')))->toBe([]);
});

it('fails a Fidelis order whose terms do not read, saying where', function (array $changes, string $message): void {
    expect(fn () => TreasuryOrderParser::fidelis(order('fidelis-terms', $changes)))->toThrow(ParseFailure::class, $message);
})->with([
    'an ISIN with a wrong check digit' => [['ROQEJCC1VXP7' => 'ROQEJCC1VXP8'], 'Fidelis order, Anexa nr. 1: an ISIN whose check digit is wrong'],
    'a rate that is not one' => [['7,60% pe an' => 'șapte la sută'], 'Anexa nr. 1: not a rate'],
    'a payment date that does not exist' => [['14 octombrie 2027, 14 octombrie 2028' => '31 februarie 2027, 14 octombrie 2028'], 'Anexa nr. 1: not a date'],
    'a face value in a currency it does not know' => [['100 lei' => '100 dolari'], 'Anexa nr. 1: not a face value'],
]);

it('fails a Tezaur prospectus whose issue has no schedule', function (): void {
    expect(fn () => TreasuryOrderParser::tezaur(order('tezaur-prospectus', ['Cod emisiune 0229' => 'Cod emisiune 9229'])))
        ->toThrow(ParseFailure::class, 'issue 2: no schedule for issue 0229');
});
