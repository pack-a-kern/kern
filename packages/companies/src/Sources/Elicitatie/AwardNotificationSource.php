<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

/**
 * A direct award made outside the catalogue and notified (`DAN…`): its state, the document it was made by (an
 * order, an invoice, a contract), when that was signed, and the value awarded.
 *
 * Final once read: a notification is published once, after the award. The supplier's address and contacts are
 * not read — a sole trader's are a person's, and the company's are its register's to give.
 */
final readonly class AwardNotificationSource implements LiveDetailSource
{
    private const LIST = '/api-pub/DaAwardNoticeCommon/GetDaAwardNoticeList/';

    private const VIEW = '/api-pub/PublicDAAwardNotice/getView/';

    public function __construct(
        private ElicitatieClient $client,
        private DetailWriter $writer,
    ) {
    }

    public function kind(): LiveKind
    {
        return LiveKind::AwardNotification;
    }

    public function read(string $number, int $waitSeconds): ?LiveRead
    {
        $item = Answer::itemFor($this->client->search(self::LIST, [
            'pageSize' => 1,
            'pageIndex' => 0,
            'publicationDateStart' => null,
            'noticeNo' => $number,
        ], $waitSeconds), 'noticeNo', $number);

        if ($item === null) {
            return null;
        }

        $id = Answer::id($item, 'daAwardNoticeId');
        $view = $this->client->view(self::VIEW . $id, $waitSeconds);

        if ($view === null) {
            return null;
        }

        if (Answer::text($view, 'noticeNo') !== $number) {
            throw ElicitatieRefused::shape("the view of {$id} is not {$number}'s");
        }

        $this->writer->acquisition($number, [
            'external_id' => $id,
            'state' => Answer::text($view, 'sysNoticeState.text', 120),
            'closing_value_bani' => Answer::minor($view, 'awardedValue'),
            'document_type' => Answer::text($view, 'sysDirectAcqDocType.text', 120),
            'contract_date' => Answer::day($view, 'contractDate'),
        ], []);

        return new LiveRead($id, true);
    }
}
