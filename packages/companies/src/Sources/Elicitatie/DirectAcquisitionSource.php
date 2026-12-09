<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Support\Carbon;

/**
 * A catalogue direct acquisition (`DA…`): its state, description, estimated and closing values, the two decisions
 * and the terms, and every article — code, name, description, quantity, unit, prices, CPV.
 *
 * Final once finalized, or once it is older than any direct acquisition stays open: SEAP closes one within weeks.
 * The buyer's and the supplier's user accounts on the platform, and a supplier's e-mail on an article, are not read.
 */
final readonly class DirectAcquisitionSource implements LiveDetailSource
{
    private const LIST = '/api-pub/DirectAcquisitionCommon/GetDirectAcquisitionList/';

    private const VIEW = '/api-pub/PublicDirectAcquisition/getView/';

    private const OPEN_DAYS = 90;

    private const MAX_ITEMS = 2000;

    public function __construct(
        private ElicitatieClient $client,
        private DetailWriter $writer,
    ) {
    }

    public function kind(): LiveKind
    {
        return LiveKind::DirectAcquisition;
    }

    public function read(string $number, int $waitSeconds): ?LiveRead
    {
        $item = Answer::itemFor($this->client->search(self::LIST, [
            'pageSize' => 1,
            'showOngoingDa' => false,
            'cookieContext' => null,
            'pageIndex' => 0,
            'sysDirectAcquisitionStateId' => null,
            'publicationDateStart' => null,
            'publicationDateEnd' => null,
            'finalizationDateStart' => null,
            'finalizationDateEnd' => null,
            'uniqueIdentificationCode' => $number,
        ], $waitSeconds), 'uniqueIdentificationCode', $number);

        if ($item === null) {
            return null;
        }

        $id = Answer::id($item, 'directAcquisitionId');
        $view = $this->client->view(self::VIEW . $id, $waitSeconds);

        if ($view === null) {
            return null;
        }

        if (Answer::text($view, 'uniqueIdentificationCode') !== $number) {
            throw ElicitatieRefused::shape("the view of {$id} is not {$number}'s");
        }

        $items = [];

        foreach (array_slice(is_array($view['directAcquisitionItems'] ?? null) ? array_values($view['directAcquisitionItems']) : [], 0, self::MAX_ITEMS) as $position => $article) {
            if (! is_array($article)) {
                continue;
            }

            $items[] = [
                'number' => $number,
                'position' => $position + 1,
                'code' => Answer::text($article, 'catalogItemCode'),
                'name' => Answer::text($article, 'catalogItemName', 2000),
                'description' => Answer::text($article, 'catalogItemDescription', 10000),
                'quantity' => self::quantity($article['itemQuantity'] ?? null),
                'unit' => Answer::text($article, 'itemMeasureUnit', 80),
                'estimated_price_bani' => Answer::minor($article, 'itemEstimatedPrice'),
                'closing_price_bani' => Answer::minor($article, 'itemClosingPrice'),
                'cpv_code' => self::cpv(Answer::text($article, 'cpvCode.localeKey')),
                'rejected' => ($article['isRejectedBySupplier'] ?? false) === true,
            ];
        }

        $finalized = Answer::date($view, 'finalizationDate');
        $published = Answer::date($view, 'publicationDate');

        $this->writer->acquisition($number, [
            'external_id' => $id,
            'state' => Answer::text($view, 'sysDirectAcquisitionState.text', 120),
            'description' => Answer::text($view, 'directAcquisitionDescription', 10000),
            'estimated_value_bani' => Answer::minor($view, 'estimatedValue'),
            'closing_value_bani' => Answer::minor($view, 'closingValue'),
            'supplier_decided_at' => Answer::date($view, 'supplierDecisionDate'),
            'authority_decided_at' => Answer::date($view, 'caDecisionDate'),
            'delivery_terms' => Answer::text($view, 'deliveryCondition', 4000),
            'payment_terms' => Answer::text($view, 'paymentCondition', 4000),
            'eu_fund' => Answer::text($view, 'sysEuropeanFund.text'),
        ], $items);

        return new LiveRead($id, $finalized !== null || ($published !== null && $published->lessThan(Carbon::now()->subDays(self::OPEN_DAYS))));
    }

    private static function quantity(mixed $value): ?string
    {
        return (is_int($value) || is_float($value)) && abs($value) < 1e15 ? number_format((float) $value, 4, '.', '') : null;
    }

    /** A CPV code as SEAP writes it, `44115200-1`; anything else is not kept. */
    private static function cpv(?string $code): ?string
    {
        return $code !== null && preg_match('/^\d{8}-\d$/', $code) === 1 ? $code : null;
    }
}
