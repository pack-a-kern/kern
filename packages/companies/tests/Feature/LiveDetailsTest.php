<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Jobs\ReadLiveDetails;
use Kern\Companies\Models\SeapAcquisitionDetail;
use Kern\Companies\Models\SeapAcquisitionItem;
use Kern\Companies\Models\SeapLiveFetch;
use Kern\Companies\Models\SeapNoticeDetail;
use Kern\Companies\Models\SeapNoticeLot;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Elicitatie\ElicitatieRefused;
use Kern\Companies\Sources\Elicitatie\ElicitatieUnavailable;
use Kern\Companies\Sources\Elicitatie\LiveDetails;
use Kern\Companies\Sources\Elicitatie\LiveKind;
use Kern\Companies\Sources\Elicitatie\RefreshDueLiveDetails;

/**
 * A fetcher answering each request by the first route its URL contains, each route's answers in turn (the last
 * repeated), and remembering every request. The clock moves two seconds a request, so the pacing lock — one second
 * here — has always lapsed by the next one.
 *
 * @param  array<string, list<FetchResponse>>  $routes
 */
function fakeElicitatie(array $routes): HttpFetcher
{
    $fetcher = new class ($routes) implements HttpFetcher {
        /** @var list<array{method: string, url: string, body: string|null, headers: array<string, string>}> */
        public array $requests = [];

        /** @param  array<string, list<FetchResponse>>  $routes */
        public function __construct(private array $routes)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return $this->answer('GET', $url, null, $headers);
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            return $this->answer('POST', $url, $body, $headers);
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        /** @param  array<string, string>  $headers */
        private function answer(string $method, string $url, ?string $body, array $headers): FetchResponse
        {
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body, 'headers' => $headers];
            Carbon::setTestNow(Carbon::now()->addSeconds(2));

            foreach ($this->routes as $path => &$answers) {
                if (str_contains($url, $path)) {
                    return count($answers) > 1 ? array_shift($answers) : $answers[0];
                }
            }

            throw new RuntimeException("No answer for {$url}.");
        }
    };

    app()->instance(HttpFetcher::class, $fetcher);

    return $fetcher;
}

/** @param  array<mixed>  $body */
function answer(array $body, int $status = 200, array $headers = []): FetchResponse
{
    return new FetchResponse($status, json_encode($body, JSON_THROW_ON_ERROR), $headers);
}

/** @param  list<array<string, mixed>>  $items */
function listed(array $items): FetchResponse
{
    return answer(['total' => count($items), 'items' => $items, 'searchTooLong' => false]);
}

/** A direct acquisition's view as e-licitatie answers it, people's details included — none of them may be kept. */
function daView(string $number = 'DA41116398', ?string $finalized = '2026-11-05T09:28:49+02:00'): FetchResponse
{
    return answer([
        'uniqueIdentificationCode' => $number,
        'directAcquisitionID' => 122935493,
        'directAcquisitionDescription' => 'LADA GIMNASTICA TRAPEZOIDALA INCLUSIV TRANSPORT',
        'estimatedValue' => 2024.0,
        'closingValue' => 2024.0,
        // Recent, so one not finalized is still open.
        'publicationDate' => '2026-11-20T12:12:57+02:00',
        'supplierDecisionDate' => '2026-09-04T14:40:00+03:00',
        'caDecisionDate' => '2026-11-05T09:28:49+02:00',
        'finalizationDate' => $finalized,
        'deliveryCondition' => 'La sediul spitalului',
        'paymentCondition' => '60 ZILE',
        'sysEuropeanFund' => null,
        'sysDirectAcquisitionState' => ['id' => 7, 'text' => 'Oferta acceptata'],
        'assignedCAUser' => ['id' => 290244, 'text' => 'Ion Popescu'],
        'directAcquisitionItems' => [[
            'catalogItemCode' => 'LADA-1',
            'catalogItemName' => 'Lada gimnastica',
            'catalogItemDescription' => "Lada din lemn\nstratificat",
            'itemClosingPrice' => 2024.0,
            'itemEstimatedPrice' => 2024.0,
            'itemQuantity' => 1.5,
            'itemMeasureUnit' => 'bucata',
            'assignedUserEmail' => 'vanzari@example.test',
            'isRejectedBySupplier' => false,
            'cpvCode' => ['id' => 14066, 'text' => 'Articole sport', 'localeKey' => '37400000-2'],
        ]],
    ]);
}

function daRoutes(?FetchResponse $view = null): array
{
    return [
        'GetDirectAcquisitionList' => [listed([['uniqueIdentificationCode' => 'DA41116398', 'directAcquisitionId' => 122935493]])],
        'PublicDirectAcquisition/getView/122935493' => [$view ?? daView()],
    ];
}

/** Every text column of the e-licitatie tables, as one string, to look for what must never be there. */
function everythingKept(): string
{
    return json_encode([
        SeapAcquisitionDetail::query()->get()->toArray(),
        SeapAcquisitionItem::query()->get()->toArray(),
        SeapNoticeDetail::query()->get()->toArray(),
        SeapNoticeLot::query()->get()->toArray(),
    ], JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-08 12:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('tells a record kind by its number, and nothing else', function (string $number, ?LiveKind $kind): void {
    expect(LiveKind::ofNumber($number))->toBe($kind);
})->with([
    'a trailing newline' => ["DA123\n", null],
    ['DA41116398', LiveKind::DirectAcquisition],
    ['DAN2927014', LiveKind::AwardNotification],
    ['CAN1173907', LiveKind::AwardNotice],
    ['SCNA1000', null],
    ['DA', null],
    ['da123', null],
    ['DA1/../x', null],
    ['CAN1 OR 1=1', null],
]);

it('reads a direct acquisition by its number, then its view, as a browser from the site, keeping its articles and no person', function (): void {
    $fetcher = fakeElicitatie(daRoutes());

    $fetch = app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'DA41116398', 0);

    expect($fetch->status)->toBe(SeapLiveFetch::FOUND)
        ->and($fetch->external_id)->toBe(122935493)
        ->and($fetch->final)->toBeTrue()
        ->and($fetch->retry_after)->toBeNull();

    [$search, $view] = $fetcher->requests;
    expect($search['method'])->toBe('POST')
        ->and($search['url'])->toBe('https://www.e-licitatie.ro/api-pub/DirectAcquisitionCommon/GetDirectAcquisitionList/')
        ->and(json_decode((string) $search['body'], true)['uniqueIdentificationCode'])->toBe('DA41116398')
        ->and($search['headers']['User-Agent'])->toContain('Chrome/')
        ->and($search['headers']['Referer'])->toBe('https://www.e-licitatie.ro/')
        ->and($view['url'])->toBe('https://www.e-licitatie.ro/api-pub/PublicDirectAcquisition/getView/122935493');

    $detail = SeapAcquisitionDetail::query()->findOrFail('DA41116398');
    expect($detail->state)->toBe('Oferta acceptata')
        ->and($detail->estimated_value_bani)->toBe(202400)
        ->and($detail->payment_terms)->toBe('60 ZILE')
        ->and($detail->supplier_decided_at?->toIso8601String())->toBe('2026-09-04T11:40:00+00:00');

    $item = SeapAcquisitionItem::query()->sole();
    expect($item->name)->toBe('Lada gimnastica')
        ->and((float) $item->quantity)->toBe(1.5)
        ->and($item->closing_price_bani)->toBe(202400)
        ->and($item->cpv_code)->toBe('37400000-2');

    expect(everythingKept())->not->toContain('example.test')->not->toContain('Popescu');
});

it('replaces what an earlier read kept: articles no longer listed are gone', function (): void {
    fakeElicitatie(daRoutes(daView(finalized: null)));
    app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'DA41116398', 0);
    SeapAcquisitionItem::query()->create(['number' => 'DA41116398', 'position' => 2, 'name' => 'left over']);

    Carbon::setTestNow(Carbon::now()->addDay());
    fakeElicitatie(daRoutes());
    app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'DA41116398', 0);

    expect(SeapAcquisitionItem::query()->pluck('name')->all())->toBe(['Lada gimnastica']);
});

it('reads a record whose state can still change again after the refresh hours; a final one never', function (): void {
    fakeElicitatie(daRoutes(daView(finalized: null)));
    $live = app(LiveDetails::class);

    $fetch = $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0);
    expect($fetch->final)->toBeFalse()
        ->and($fetch->retry_after?->equalTo($fetch->fetched_at?->copy()->addHours(24)))->toBeTrue()
        ->and($live->due(LiveKind::DirectAcquisition, 'DA41116398'))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addHours(25));
    expect($live->due(LiveKind::DirectAcquisition, 'DA41116398'))->toBeTrue();

    fakeElicitatie(daRoutes());
    $live = app(LiveDetails::class);
    $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0);
    Carbon::setTestNow(Carbon::now()->addYears(2));
    expect($live->due(LiveKind::DirectAcquisition, 'DA41116398'))->toBeFalse();
});

it('takes a list that answers with another record as not found, and asks again after 1, 7 and 30 days, then never', function (): void {
    // The list ignored the number and answered with its first record — not this one.
    $fetcher = fakeElicitatie(['GetDirectAcquisitionList' => [listed([['uniqueIdentificationCode' => 'DA1', 'directAcquisitionId' => 5]])]]);
    $live = app(LiveDetails::class);
    $waits = [];

    foreach (range(1, 4) as $ignored) {
        $fetch = $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0);
        $waits[] = $fetch->retry_after === null ? null : (int) round($fetch->fetched_at?->diffInDays($fetch->retry_after));

        if ($fetch->retry_after !== null) {
            Carbon::setTestNow($fetch->retry_after->copy()->addMinute());
        }
    }

    expect($waits)->toBe([1, 7, 30, null])
        ->and($fetch->status)->toBe(SeapLiveFetch::NOT_FOUND)
        ->and($fetch->attempts)->toBe(4)
        ->and(count($fetcher->requests))->toBe(4)
        ->and(SeapAcquisitionDetail::query()->count())->toBe(0);

    Carbon::setTestNow(Carbon::now()->addYears(5));
    expect($live->due(LiveKind::DirectAcquisition, 'DA41116398'))->toBeFalse();
});

it('takes a view that is not there as not found', function (): void {
    fakeElicitatie(daRoutes(new FetchResponse(404, '')));

    expect(app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'DA41116398', 0)->status)->toBe(SeapLiveFetch::NOT_FOUND);
});

it('puts a record off for the wait e-licitatie asks after too many requests, keeping what was found before', function (): void {
    fakeElicitatie(daRoutes(daView(finalized: null)));
    $live = app(LiveDetails::class);
    $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0);

    Carbon::setTestNow(Carbon::now()->addHours(25));
    fakeElicitatie(['GetDirectAcquisitionList' => [answer(['message' => 'slow down'], 429, ['Retry-After' => '600'])]]);
    $live = app(LiveDetails::class);
    $now = Carbon::now()->copy();

    expect(fn () => $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0))->toThrow(ElicitatieUnavailable::class);

    $fetch = SeapLiveFetch::query()->sole();
    expect($fetch->status)->toBe(SeapLiveFetch::FOUND)
        ->and($fetch->failures)->toBe(1)
        ->and($fetch->last_http_status)->toBe(429)
        ->and($fetch->retry_after?->toIso8601String())->toBe($now->addSeconds(600)->toIso8601String())
        ->and(SeapAcquisitionItem::query()->count())->toBe(1)
        ->and($live->paused())->toBeFalse();
});

it('doubles the wait with each failure in a row when e-licitatie names none', function (): void {
    fakeElicitatie(['GetDirectAcquisitionList' => [new FetchResponse(503, 'down')]]);
    $live = app(LiveDetails::class);
    $waits = [];

    foreach (range(1, 3) as $ignored) {
        try {
            $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0);
        } catch (ElicitatieUnavailable) {
        }

        $fetch = SeapLiveFetch::query()->sole();

        if ($fetch->retry_after !== null) {
            $waits[] = (int) round(Carbon::now()->diffInMinutes($fetch->retry_after));
            Carbon::setTestNow($fetch->retry_after);
        }
    }

    // The third failure in a row (max_failures 3 here) is the last: it is not asked again.
    expect($waits)->toBe([2, 4])
        ->and($fetch->status)->toBe(SeapLiveFetch::FAILED)
        ->and($fetch->failures)->toBe(3)
        ->and($fetch->retry_after)->toBeNull()
        ->and($live->due(LiveKind::DirectAcquisition, 'DA41116398'))->toBeFalse();
});

it('stops every read for a while after a refusal or an answer it does not understand', function (FetchResponse $refusal): void {
    $fetcher = fakeElicitatie(['GetDirectAcquisitionList' => [$refusal]]);
    $live = app(LiveDetails::class);

    expect(fn () => $live->read(LiveKind::DirectAcquisition, 'DA41116398', 0))->toThrow(ElicitatieRefused::class)
        ->and($live->paused())->toBeTrue()
        ->and($live->due(LiveKind::DirectAcquisition, 'DA2'))->toBeFalse()
        ->and(fn () => $live->read(LiveKind::DirectAcquisition, 'DA2', 0))->toThrow(ElicitatieRefused::class)
        ->and(count($fetcher->requests))->toBe(1);
})->with([
    'forbidden' => [new FetchResponse(403, 'Referrer cannot be null')],
    'not JSON' => [new FetchResponse(200, '<html>maintenance</html>')],
    'no items' => [answer(['data' => []])],
    'no id' => [listed([['uniqueIdentificationCode' => 'DA41116398', 'directAcquisitionId' => 'x']])],
]);

it('refuses to read a number that is not of the kind', function (): void {
    fakeElicitatie([]);

    expect(fn () => app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'CAN1', 0))->toThrow(InvalidArgumentException::class);
});

it('reads a notification: its document, contract date and state, and nothing of the supplier\'s contacts', function (): void {
    $fetcher = fakeElicitatie([
        'GetDaAwardNoticeList' => [listed([['noticeNo' => 'DAN2927014', 'daAwardNoticeId' => 101127493]])],
        'PublicDAAwardNotice/getView/101127493' => [answer([
            'noticeNo' => 'DAN2927014',
            'sysNoticeState' => ['id' => 2, 'text' => 'Publicat'],
            'awardedValue' => 195.8,
            'contractDate' => '2023-12-15T11:10:07+02:00',
            'sysDirectAcqDocType' => ['id' => 3, 'text' => 'Comanda'],
            'noticeEntityAddress' => ['email' => 'firma@example.test', 'phone' => '+40 000000000'],
        ])],
    ]);

    $fetch = app(LiveDetails::class)->read(LiveKind::AwardNotification, 'DAN2927014', 0);

    expect($fetch->final)->toBeTrue()
        ->and(json_decode((string) $fetcher->requests[0]['body'], true)['noticeNo'])->toBe('DAN2927014');

    $detail = SeapAcquisitionDetail::query()->findOrFail('DAN2927014');
    expect($detail->document_type)->toBe('Comanda')
        ->and($detail->contract_date?->toDateString())->toBe('2023-12-15')
        ->and($detail->closing_value_bani)->toBe(19580)
        ->and($detail->state)->toBe('Publicat')
        ->and(everythingKept())->not->toContain('example.test')->not->toContain('+40');
});

/** An award notice's view: two lots, one cancelled. */
function canRoutes(string $procedureState = 'Atribuita'): array
{
    return [
        'GetCANoticeList' => [listed([[
            'noticeNo' => 'CAN1173907',
            'caNoticeId' => 100653547,
            'sysNoticeState' => ['id' => 2, 'text' => 'Publicat'],
            'sysProcedureState' => ['id' => 5, 'text' => $procedureState],
            'noticeStateDate' => '2026-09-08T13:03:43+03:00',
        ]])],
        'C_PUBLIC_CANotice/get/100653547' => [answer([
            'noticeNumber' => 'CAN1173907',
            'tedNoticeNo' => '618649-2026',
            'legislationType' => ['text' => 'Legea nr. 98/23.05.2016'],
            'contractingAuthorityType' => ['text' => 'Organe de specialitate'],
            'caNoticeEdit_New' => [
                'section1_New' => [
                    'section1_1' => ['caAddress' => ['email' => 'achizitii@example.test', 'contactPerson' => 'Ion Popescu']],
                    'section1_5' => ['mainActivity' => ['text' => 'Mediu']],
                ],
                'section2_New' => [
                    'section2_1_New' => ['shortDescription' => 'Servicii de exploatare', 'referenceNumber' => '77ARC279_26'],
                    'section2_2_New' => ['descriptionList' => [
                        ['lotNumber' => '13', 'contractTitle' => 'Partida 308', 'mainLocation' => 'U.P. 6', 'monthDuration' => 6,
                            'sysAwardCriteriaType' => ['text' => 'Pretul cel mai scazut'], 'sysFinancingType' => ['text' => 'Alte fonduri'],
                            'estimatedValue' => 19784.0, 'currency' => ['text' => 'Leu'], 'lotInfo' => 'Anulat'],
                        ['lotNumber' => '2', 'contractTitle' => 'Partida 12', 'estimatedValue' => 1000.5, 'currency' => ['text' => 'Euro'], 'lotInfo' => 'Atribuit'],
                    ]],
                ],
                'section4_New' => ['section4_2_New' => ['previousPublicationNoticeNumber' => '466671-2026']],
                'section5' => ['cancelledLotList' => [
                    ['noticeLot' => ['no' => '13'], 'cancellationReasonComment' => 'Lotul a fost anulat administrativ', 'cancellationDate' => '2026-08-06T00:00:00+03:00'],
                ]],
            ],
        ])],
    ];
}

it('reads an award notice: its states and references, and every lot with why a cancelled one was', function (): void {
    fakeElicitatie(canRoutes());

    $fetch = app(LiveDetails::class)->read(LiveKind::AwardNotice, 'CAN1173907', 0);

    expect($fetch->final)->toBeTrue();

    $detail = SeapNoticeDetail::query()->findOrFail('CAN1173907');
    expect($detail->procedure_state)->toBe('Atribuita')
        ->and($detail->main_activity)->toBe('Mediu')
        ->and($detail->reference_no)->toBe('77ARC279_26')
        ->and($detail->ted_no)->toBe('618649-2026')
        ->and($detail->previous_ted_no)->toBe('466671-2026');

    $lots = SeapNoticeLot::query()->orderBy('id')->get()->keyBy('lot_no');
    expect($lots['13']->status)->toBe('Anulat')
        ->and($lots['13']->cancellation_reason)->toBe('Lotul a fost anulat administrativ')
        ->and($lots['13']->cancelled_at?->toDateString())->toBe('2026-08-06')
        ->and($lots['13']->estimated_value_minor)->toBe(1978400)
        ->and($lots['13']->currency)->toBe('RON')
        ->and($lots['13']->duration_months)->toBe(6)
        ->and($lots['2']->currency)->toBe('EUR')
        ->and($lots['2']->cancellation_reason)->toBeNull()
        ->and(everythingKept())->not->toContain('example.test')->not->toContain('Popescu');
});

it('reads a utility\'s notice, whose sections are named apart', function (): void {
    fakeElicitatie([
        'GetCANoticeList' => [listed([['noticeNo' => 'CAN1175172', 'caNoticeId' => 100658255, 'sysProcedureState' => ['text' => 'Atribuita']]])],
        'C_PUBLIC_CANotice/get/100658255' => [answer([
            'noticeNumber' => 'CAN1175172',
            'isUtilityContract' => true,
            'caNoticeEdit_New' => null,
            'caNoticeEdit_New_U' => [
                'section1_New_U' => ['section1_6_U' => ['mainActivity' => ['text' => 'Activităţi aeroportuare']]],
                'section2_New_U' => [
                    'section2_1_New_U' => ['shortDescription' => '7 autoutilitare de teren', 'referenceNumber' => '123456'],
                    'section2_2_New_U' => ['descriptionList' => [
                        ['lotNumber' => '1', 'contractTitle' => 'Lot implicit', 'mainLocation' => 'Sediul', 'lotInfo' => 'Atribuit'],
                    ]],
                ],
                'section5' => ['cancelledLotList' => []],
            ],
        ])],
    ]);

    app(LiveDetails::class)->read(LiveKind::AwardNotice, 'CAN1175172', 0);

    $detail = SeapNoticeDetail::query()->findOrFail('CAN1175172');
    expect($detail->description)->toBe('7 autoutilitare de teren')
        ->and($detail->main_activity)->toBe('Activităţi aeroportuare')
        ->and(SeapNoticeLot::query()->sole()->location)->toBe('Sediul');
});

it('reads a notice of a procedure still under way again later', function (): void {
    fakeElicitatie(canRoutes('In desfasurare'));

    expect(app(LiveDetails::class)->read(LiveKind::AwardNotice, 'CAN1173907', 0)->final)->toBeFalse();
});

it('reads a direct acquisition there and then when it is opened, and shows what it kept', function (): void {
    config()->set('companies.elicitatie.live', true);
    $world = procurementWorld();
    $acquisition = seapAcquisition(['number' => 'DA41116398', 'authority_id' => $world['authority']->id, 'title' => 'Lada']);
    $fetcher = fakeElicitatie(daRoutes());

    $this->getJson("/api/companies/procurement/direct_acquisition/{$acquisition->id}")
        ->assertOk()
        ->assertJsonPath('live.status', 'found')
        ->assertJsonPath('live.pending', false)
        ->assertJsonPath('live.acquisition.state', 'Oferta acceptata')
        ->assertJsonPath('live.acquisition.items.0.name', 'Lada gimnastica')
        ->assertJsonPath('live.acquisition.items.0.closing_price_bani', 202400);

    // Opened again, it is not due: nothing more is asked.
    $this->getJson("/api/companies/procurement/direct_acquisition/{$acquisition->id}")->assertOk()->assertJsonPath('live.status', 'found');
    expect(count($fetcher->requests))->toBe(2);
});

it('queues an award notice\'s read when it is opened, once, and the page says it is on its way', function (): void {
    config()->set('companies.elicitatie.live', true);
    Bus::fake();
    $world = procurementWorld();
    $contract = seapContract(['award_notice_no' => 'CAN1173907', 'authority_id' => $world['authority']->id], [$world['other']]);
    $fetcher = fakeElicitatie([]);

    $this->getJson("/api/companies/procurement/contract/{$contract->id}")
        ->assertOk()
        ->assertJsonPath('live.status', null)
        ->assertJsonPath('live.pending', true)
        ->assertJsonPath('live.notice', null);

    Bus::assertDispatched(ReadLiveDetails::class, static fn (ReadLiveDetails $job): bool => $job->kind === 'can' && $job->number === 'CAN1173907');
    expect($fetcher->requests)->toBe([]);
});

it('reads nothing on opening while live reads are off, or for a record of a kind not read', function (): void {
    $world = procurementWorld();
    $fetcher = fakeElicitatie([]);
    $other = seapContract(['award_notice_no' => 'SCNA77', 'authority_id' => $world['authority']->id], [$world['other']]);

    $acquisition = DB::table('ext_seap_direct_acquisitions')->where('number', 'DA1')->value('id');
    $this->getJson("/api/companies/procurement/direct_acquisition/{$acquisition}")->assertOk()->assertJsonPath('live.status', null);

    config()->set('companies.elicitatie.live', true);
    $this->getJson("/api/companies/procurement/contract/{$other->id}")->assertOk()->assertJsonPath('live', null);

    expect($fetcher->requests)->toBe([]);
});

it('runs a round: those waiting to be read again first, then the newest never read, and records the run', function (): void {
    config()->set('companies.elicitatie.per_run', 3);
    $world = procurementWorld();
    seapAcquisition(['number' => 'DA41116398', 'authority_id' => $world['authority']->id, 'finalized_at' => '2026-12-01']);
    SeapLiveFetch::query()->create(['kind' => 'dan', 'number' => 'DAN5', 'status' => SeapLiveFetch::FAILED, 'retry_after' => Carbon::now()->subMinute()]);
    // Waiting, but not yet due.
    SeapLiveFetch::query()->create(['kind' => 'da', 'number' => 'DA1', 'status' => SeapLiveFetch::NOT_FOUND, 'retry_after' => Carbon::now()->addDay()]);
    $fetcher = fakeElicitatie([
        'GetDaAwardNoticeList' => [listed([])],
        'GetDirectAcquisitionList' => [listed([])],
        'GetCANoticeList' => [listed([])],
    ]);

    $run = app(RefreshDueLiveDetails::class)->run();

    expect($run)->toBeInstanceOf(SourceRun::class)
        ->and($run->message)->toBe('3 due: 0 found, 3 not known to e-licitatie.')
        ->and(array_map(static fn (array $request): mixed => json_decode((string) $request['body'], true)['noticeNo'] ?? json_decode((string) $request['body'], true)['uniqueIdentificationCode'] ?? json_decode((string) $request['body'], true)['number'], $fetcher->requests))
        // DAN5 waited; then one share each: the newest DA, no DAN never read, the newest CAN.
        ->toBe(['DAN5', 'DA41116398', 'CAN3']);
});

it('ends a round at the first read e-licitatie cannot answer, the run failed with how far it got', function (): void {
    procurementWorld();
    fakeElicitatie(['GetDirectAcquisitionList' => [new FetchResponse(502, '')], 'GetCANoticeList' => [listed([])]]);

    expect(fn () => app(RefreshDueLiveDetails::class)->run())->toThrow(RuntimeException::class, 'Stopped after 0 of');
});

it('leaves no run behind when reads are paused', function (): void {
    procurementWorld();
    fakeElicitatie(['GetDirectAcquisitionList' => [new FetchResponse(403, '')]]);

    try {
        app(LiveDetails::class)->read(LiveKind::DirectAcquisition, 'DA1', 0);
    } catch (ElicitatieRefused) {
    }

    expect(app(RefreshDueLiveDetails::class)->run())->toBeNull();
});
