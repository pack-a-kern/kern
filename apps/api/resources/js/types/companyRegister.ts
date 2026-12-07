import { bool, nullableBool, nullableNum, nullableStr, num, obj, rows, str } from '../lib/json';

/**
 * Shapes of kern/companies' lookups (`/api/v1/companies…`, mounted in apps/api/routes/api.php behind
 * `companies.view`): a search, one company's public record, and public procurement. Money is in bani and in lei
 * as the source gives it; a figure the source does not give is null, never zero.
 */

type Row = Record<string, unknown>;

/** A company as a search lists it. */
export interface CompanySummary {
    cui: string;
    name: string;
    regCom: string | null;
    legalForm: string | null;
    /** `CompanyStatus`: active, dissolving, insolvent, radiated, suspended, unknown. */
    status: string | null;
    caenCode: string | null;
    countyName: string | null;
    localityName: string | null;
}

function parseSummary(row: Row): CompanySummary {
    return {
        cui: str(row, 'cui'),
        name: str(row, 'name'),
        regCom: nullableStr(row, 'reg_com'),
        legalForm: nullableStr(row, 'legal_form'),
        status: nullableStr(row, 'status'),
        caenCode: nullableStr(row, 'caen_code'),
        countyName: nullableStr(row, 'county_name'),
        localityName: nullableStr(row, 'locality_name'),
    };
}

export function parseCompanySearch(payload: unknown): CompanySummary[] {
    return rows(obj(payload).data).map(parseSummary);
}

/** One year of accounts, in lei, as the Ministry of Finance published it. */
export interface FinancialYear {
    fiscalYear: number;
    turnoverLei: number | null;
    totalRevenueLei: number | null;
    totalExpensesLei: number | null;
    netProfitLei: number | null;
    netLossLei: number | null;
    equityLei: number | null;
    liabilitiesLei: number | null;
    employees: number | null;
}

/** A party to a public contract: an authority or a supplier. */
export interface ProcurementParty {
    cui: string | null;
    name: string;
}

/** A contract or a direct acquisition, as a list shows it. */
export interface ProcurementRecord {
    /** `contract` or `direct_acquisition`. */
    kind: string;
    id: number;
    number: string | null;
    title: string | null;
    cpvCode: string | null;
    cpvLabel: string | null;
    authority: ProcurementParty | null;
    winners: ProcurementParty[];
    valueBani: number | null;
    /** The value SEAP published does not add up (a decimal lost, a sum repeated): shown, but marked. */
    valueSuspect: boolean;
    date: string | null;
}

function parseParty(row: Row): ProcurementParty {
    return { cui: nullableStr(row, 'cui'), name: str(row, 'name') };
}

function parseRecord(row: Row): ProcurementRecord {
    return {
        kind: str(row, 'kind'),
        id: num(row, 'id'),
        number: nullableStr(row, 'number'),
        title: nullableStr(row, 'title'),
        cpvCode: nullableStr(row, 'cpv_code'),
        cpvLabel: nullableStr(row, 'cpv_label'),
        authority: row.authority === null || row.authority === undefined ? null : parseParty(obj(row.authority)),
        winners: rows(row.winners).map(parseParty),
        valueBani: nullableNum(row, 'value_bani'),
        valueSuspect: bool(row, 'value_suspect'),
        date: nullableStr(row, 'date'),
    };
}

/** ANAF's answer about the company, or null if it was never asked. */
export interface TaxStatus {
    /** False: ANAF does not know the CUI, and none of the facts below is set. */
    found: boolean;
    vatPayer: boolean | null;
    vatSince: string | null;
    cashVat: boolean | null;
    splitVat: boolean | null;
    inactive: boolean | null;
    inactiveSince: string | null;
    efactura: boolean | null;
    checkedAt: string;
}

/** A company's public record in full. */
export interface CompanyProfile {
    company: CompanySummary & {
        caenLabel: string | null;
        address: string | null;
        postalCode: string | null;
        registeredAt: string | null;
        dissolvedAt: string | null;
    };
    taxStatus: TaxStatus | null;
    procurement: { contractsCount: number; totalValueBani: number | null; lastFinalizedAt: string | null } | null;
    /** Every year filed, oldest first. */
    financialYears: FinancialYear[];
    authorizedCaen: Array<{ code: string; label: string | null }>;
    courtCasesCount: number;
    recentProcurement: ProcurementRecord[];
}

export function parseCompanyProfile(payload: unknown): CompanyProfile {
    const body = obj(payload);
    const company = obj(body.company);
    const tax = body.tax_status === null || body.tax_status === undefined ? null : obj(body.tax_status);
    const procurement = body.procurement === null || body.procurement === undefined ? null : obj(body.procurement);

    return {
        company: {
            ...parseSummary(company),
            caenLabel: nullableStr(company, 'caen_label'),
            address: nullableStr(company, 'address'),
            postalCode: nullableStr(company, 'postal_code'),
            registeredAt: nullableStr(company, 'registered_at'),
            dissolvedAt: nullableStr(company, 'dissolved_at'),
        },
        taxStatus:
            tax === null
                ? null
                : {
                      found: bool(tax, 'found'),
                      vatPayer: nullableBool(tax, 'vat_payer'),
                      vatSince: nullableStr(tax, 'vat_since'),
                      cashVat: nullableBool(tax, 'cash_vat'),
                      splitVat: nullableBool(tax, 'split_vat'),
                      inactive: nullableBool(tax, 'inactive'),
                      inactiveSince: nullableStr(tax, 'inactive_since'),
                      efactura: nullableBool(tax, 'efactura'),
                      checkedAt: str(tax, 'checked_at'),
                  },
        procurement:
            procurement === null
                ? null
                : {
                      contractsCount: num(procurement, 'contracts_count'),
                      totalValueBani: nullableNum(procurement, 'total_value_bani'),
                      lastFinalizedAt: nullableStr(procurement, 'last_finalized_at'),
                  },
        financialYears: rows(body.financial_years).map((year) => ({
            fiscalYear: num(year, 'fiscal_year'),
            turnoverLei: nullableNum(year, 'turnover_lei'),
            totalRevenueLei: nullableNum(year, 'total_revenue_lei'),
            totalExpensesLei: nullableNum(year, 'total_expenses_lei'),
            netProfitLei: nullableNum(year, 'net_profit_lei'),
            netLossLei: nullableNum(year, 'net_loss_lei'),
            equityLei: nullableNum(year, 'equity_lei'),
            liabilitiesLei: nullableNum(year, 'liabilities_lei'),
            employees: nullableNum(year, 'employees'),
        })),
        authorizedCaen: rows(body.authorized_caen).map((activity) => ({
            code: str(activity, 'code'),
            label: nullableStr(activity, 'label'),
        })),
        courtCasesCount: num(body, 'court_cases_count'),
        recentProcurement: rows(body.recent_procurement).map(parseRecord),
    };
}

/** A page of procurement records, newest first. */
export interface ProcurementPage {
    total: number;
    page: number;
    perPage: number;
    records: ProcurementRecord[];
}

export function parseProcurementPage(payload: unknown): ProcurementPage {
    const body = obj(payload);

    return {
        total: num(body, 'total'),
        page: num(body, 'page'),
        perPage: num(body, 'per_page'),
        records: rows(body.data).map(parseRecord),
    };
}
