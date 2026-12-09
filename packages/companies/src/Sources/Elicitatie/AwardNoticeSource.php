<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Support\Carbon;

/**
 * A procedure's award notice (`CAN…`), shared by every contract it announced: the notice's and the procedure's
 * states, the description, the authority's reference, the legislation, the authority's type and main activity,
 * its TED numbers, and every lot of the procedure — awarded or cancelled, and why a cancelled one was.
 *
 * A utility's notice (sectoral law) carries the same facts under sections of its own, named with a `_U`.
 *
 * Final once the procedure is awarded or cancelled, or once its state has not moved in half a year. The notice's
 * contact points and the people named in it are not read.
 */
final readonly class AwardNoticeSource implements LiveDetailSource
{
    private const LIST = '/api-pub/NoticeCommon/GetCANoticeList/';

    private const VIEW = '/api-pub/C_PUBLIC_CANotice/get/';

    private const SETTLED_DAYS = 180;

    private const MAX_LOTS = 2000;

    /** The currencies a lot is valued in, as e-licitatie names them. */
    private const CURRENCIES = ['leu' => 'RON', 'lei' => 'RON', 'ron' => 'RON', 'euro' => 'EUR', 'eur' => 'EUR', 'usd' => 'USD', 'dolar' => 'USD'];

    public function __construct(
        private ElicitatieClient $client,
        private DetailWriter $writer,
    ) {
    }

    public function kind(): LiveKind
    {
        return LiveKind::AwardNotice;
    }

    public function read(string $number, int $waitSeconds): ?LiveRead
    {
        $item = Answer::itemFor($this->client->search(self::LIST, [
            'sysNoticeTypeIds' => [],
            'sortProperties' => [],
            'pageSize' => 1,
            'pageIndex' => 0,
            'number' => $number,
        ], $waitSeconds), 'noticeNo', $number);

        if ($item === null) {
            return null;
        }

        $id = Answer::id($item, 'caNoticeId');
        $view = $this->client->view(self::VIEW . $id, $waitSeconds);

        if ($view === null) {
            return null;
        }

        if (Answer::text($view, 'noticeNumber') !== $number) {
            throw ElicitatieRefused::shape("the view of {$id} is not {$number}'s");
        }

        $utility = is_array($view['caNoticeEdit_New_U'] ?? null);
        $edit = $utility ? $view['caNoticeEdit_New_U'] : (is_array($view['caNoticeEdit_New'] ?? null) ? $view['caNoticeEdit_New'] : []);
        $section2 = $utility ? 'section2_New_U.section2_1_New_U' : 'section2_New.section2_1_New';
        $procedureState = Answer::text($item, 'sysProcedureState.text', 120);

        $this->writer->notice($number, [
            'external_id' => $id,
            'notice_state' => Answer::text($item, 'sysNoticeState.text', 120),
            'procedure_state' => $procedureState,
            'description' => Answer::text($edit, "{$section2}.shortDescription", 10000),
            'reference_no' => Answer::text($edit, "{$section2}.referenceNumber"),
            'legislation' => Answer::text($view, 'legislationType.text'),
            'authority_type' => Answer::text($view, 'contractingAuthorityType.text'),
            'main_activity' => Answer::text($edit, $utility ? 'section1_New_U.section1_6_U.mainActivity.text' : 'section1_New.section1_5.mainActivity.text'),
            'ted_no' => Answer::text($view, 'tedNoticeNo', 40),
            'previous_ted_no' => Answer::text($edit, 'section4_New.section4_2_New.previousPublicationNoticeNumber', 40),
        ], $this->lots($number, $edit, $utility ? 'section2_New_U.section2_2_New_U.descriptionList' : 'section2_New.section2_2_New.descriptionList'));

        $settled = $procedureState !== null && preg_match('/^(atribuit|anulat)/i', $procedureState) === 1;
        $since = Answer::date($item, 'noticeStateDate');

        return new LiveRead($id, $settled || ($since !== null && $since->lessThan(Carbon::now()->subDays(self::SETTLED_DAYS))));
    }

    /**
     * Every lot the notice lists, each once by its number, with the reason and date of a cancelled one.
     *
     * @param  array<mixed>  $edit
     * @return list<array<string, mixed>>
     */
    private function lots(string $number, array $edit, string $descriptions): array
    {
        $cancelled = [];

        foreach (self::list($edit, 'section5.cancelledLotList') as $entry) {
            $lotNo = Answer::text($entry, 'noticeLot.no', 16);

            if ($lotNo !== null) {
                $cancelled[$lotNo] = [
                    'cancellation_reason' => Answer::text($entry, 'cancellationReasonComment', 4000),
                    'cancelled_at' => Answer::day($entry, 'cancellationDate'),
                ];
            }
        }

        $lots = [];

        foreach (array_slice(self::list($edit, $descriptions), 0, self::MAX_LOTS) as $index => $lot) {
            // A procedure without lots lists its one description unnumbered.
            $lotNo = Answer::text($lot, 'lotNumber', 16) ?? (string) ($index + 1);
            $currency = Answer::text($lot, 'currency.text', 20);

            $lots[$lotNo] = [
                'number' => $number,
                'lot_no' => $lotNo,
                'title' => Answer::text($lot, 'contractTitle', 2000),
                'description' => Answer::text($lot, 'shortDescription', 10000),
                'location' => Answer::text($lot, 'mainLocation', 2000),
                'duration_months' => self::months(Answer::int($lot, 'monthDuration')),
                'award_criterion' => Answer::text($lot, 'sysAwardCriteriaType.text'),
                'financing' => Answer::text($lot, 'sysFinancingType.text'),
                'estimated_value_minor' => Answer::minor($lot, 'estimatedValue'),
                'currency' => $currency === null ? null : (self::CURRENCIES[mb_strtolower($currency)] ?? null),
                'status' => Answer::text($lot, 'lotInfo', 40),
                'cancellation_reason' => $cancelled[$lotNo]['cancellation_reason'] ?? null,
                'cancelled_at' => $cancelled[$lotNo]['cancelled_at'] ?? null,
            ];
        }

        return array_values($lots);
    }

    /**
     * @param  array<mixed>  $answer
     * @return list<array<mixed>>
     */
    private static function list(array $answer, string $path): array
    {
        $value = data_get($answer, $path);

        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    private static function months(?int $months): ?int
    {
        return $months !== null && $months <= 1200 ? $months : null;
    }
}
