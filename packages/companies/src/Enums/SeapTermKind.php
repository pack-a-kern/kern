<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * The short lists SEAP's reports draw their labels from, each kept once in `ext_seap_terms` and pointed at
 * (ADR 0032). The labels are the reports' own words; this names which list a label belongs to.
 */
enum SeapTermKind: string
{
    case NoticeType = 'notice_type';
    case ProcedureType = 'procedure_type';
    case ProcedureStatus = 'procedure_status';
    case Legislation = 'legislation';
    case AwardMode = 'award_mode';
    case ContractType = 'contract_type';
    case AwardCriteria = 'award_criteria';
    case Framework = 'framework';
    case Currency = 'currency';
    case Programme = 'programme';
}
