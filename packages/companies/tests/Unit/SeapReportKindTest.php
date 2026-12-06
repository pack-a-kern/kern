<?php

declare(strict_types=1);

use Kern\Companies\Sources\DataGov\ResourceRef;
use Kern\Companies\Sources\Seap\SeapReportKind;

function seapFile(string $title, string $fileName): ResourceRef
{
    return new ResourceRef('ds', 'Achiziții publice 2026', 'r', "https://data.gov.ro/{$fileName}", 'xlsx', null, null, $fileName, $title);
}

it('tells a report by its title or its file name, whichever names it', function (string $title, string $fileName, ?SeapReportKind $kind): void {
    expect(SeapReportKind::of(seapFile($title, $fileName)))->toBe($kind);
})->with([
    'a generic file name, the title naming it' => ['Achizitii directe TIII 2026', 'achizitii.xlsx', SeapReportKind::DirectAcquisitions],
    'ADR\'s 2022 misspelling' => ['', 'raport-achiziii-directe-ti-2022.xlsx', SeapReportKind::DirectAcquisitions],
    'direct-award notifications' => ['Notificari de atribuire la cumpararea directa TI 2026', 'x.xlsx', SeapReportKind::DirectAwardNotices],
    'procedures, "intiere" as ADR misspells it' => ['Anunturi de intiere publicate TII 2026', 'x.ods', SeapReportKind::Procedures],
    'contracts' => ['Contracte TI 2026', 'raport-contracte-ti-2026.xlsx', SeapReportKind::Contracts],
    'awards without a call, not procedures' => ['Anunturi de atribuire la proceduri fara anunt de initiere TI 2026', 'x.xlsx', SeapReportKind::AwardsWithoutCall],
    'contract changes, not contracts' => ['Date din modificare contract TI 2026', 'raport-date-din-modificare-contract-ti-2026.xlsx', SeapReportKind::ContractChanges],
    'the dynamic-purchasing invitations are not read' => ['Invitatii de depunere SAD cu anunt aferent TI 2026', 'x.xlsx', null],
]);

it('loads procedures before the contracts that name them', function (): void {
    expect(SeapReportKind::Procedures->order())->toBeLessThan(SeapReportKind::Contracts->order());
});
