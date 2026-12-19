import { ArrowDownLeft, ArrowUpRight, type LucideIcon } from 'lucide-react';
import { nullableNum, nullableStr, num, obj, str, strings } from '../lib/json';

/**
 * Shapes returned by `/api/v1/subjects/{subject}/wallet/*`.
 *
 * Two conventions here are deliberate and worth knowing before reading a number off this screen.
 *
 * **Amounts are minor units** (bani, cents) as integers — never floats. A balance of 72,480.55 RON
 * is `7248055`. Money in floating point accumulates rounding error, and this data ends up on a tax
 * return; formatting happens once, at the edge, in {@link formatMinor}.
 *
 * **Totals are per currency**, keyed by code. There is no single "total balance", because adding
 * RON to EUR requires a rate, a date and a source — a fiscal decision the tax engine makes with
 * provenance, not something a dashboard may invent.
 */
/**
 * What an account additionally is, when it is a term deposit.
 *
 * On the account row rather than from a second call, because a deposit *is* an account — the
 * separate table and the separate screen it fed are what made them look like different things.
 */
export interface DepositFacts {
    /** The deposit's own currency — the source holding it may have none. */
    currencyCode: string;
    startsAt: string;
    principalMinor: number;
    maturityAt: string;
    /** The term it was bought for, in months — worked out by the server from its dates. */
    termMonths: number;
    /** The rate of the period covering today; a deposit has a series, not one rate. */
    annualRate: string | null;
    rateType: string;
    interestMethod: string;
    paymentFrequency: string;
    dayCountConvention: string;
    /** Matured and settled: its money is back where it came from, and nothing about it changes. */
    closed: boolean;
    /** Interest is on the ledger, so the terms it was computed from can no longer change. */
    interestPosted: boolean;
    /** Interest already paid into it, net; 0 until the first period is posted. */
    interestReceivedMinor: number;
    /** Which source the principal came out of; null when it came from one nobody tracks. */
    fundingAccountId: string | null;
    /** The bank it is at; null for a deposit recorded before banks were imported. */
    bankId: string | null;
    /** Gross interest over the whole term — what it will have earned by maturity, not so far. */
    interestAtMaturityMinor: number | null;
    totalDays: number;
    /** Negative once matured. */
    daysToMaturity: number;
}

/** One currency's worth of a source, summed from the transactions recorded against it. */
export interface AccountBalance {
    currencyCode: string;
    amountMinor: number;
}

export interface AccountSummary {
    id: string;
    displayName: string;
    kind: string;
    /** Where an automatic investments account keeps its money; null for any other. */
    heldAt: string | null;
    /** A default for the transaction form; null for a source that holds several currencies. */
    currencyCode: string | null;
    /**
     * One figure per currency, derived from the transactions recorded against this source.
     *
     * A list because a source is a folder: a broker holds euros and dollars, a crypto exchange
     * holds several assets. An empty list means nothing has been recorded — which is different from
     * zero, and the screen says so.
     */
    balances: AccountBalance[];
    source: string;
    /** Null for every kind of source except a term deposit. */
    deposit: DepositFacts | null;
}

export interface DepositSummary {
    id: string;
    displayName: string;
    currencyCode: string;
    principalMinor: number;
    /** The rate of the period covering today; a deposit has a series, not one rate. */
    annualRate: string | null;
    rateType: string;
    paymentFrequency: string;
    openedAt: string;
    maturityAt: string;
    closed: boolean;
    /**
     * Gross interest over the deposit's **whole term**, not the part earned so far — computed when
     * the deposit is opened, from inputs that are all fixed at that moment. `null` only when no
     * schedule exists, which is distinct from having earned nothing.
     */
    interestAtMaturityMinor: number | null;
    /** The term as bought, in days — the span the interest above was calculated over. */
    totalDays: number;
    /** Negative once matured. */
    daysToMaturity: number | null;
}

/**
 * Form options the deposits endpoint sends alongside the list, so the terms a person can pick come
 * from `config/wallet.php` rather than from literals in this bundle.
 *
 * The day-count convention is not among them. It is applied server-side from the same config: it is
 * set by the bank's contract rather than chosen by the depositor, so the form neither asks for it
 * nor echoes it back.
 */
export interface DepositFormOptions {
    /** Terms offered by the select, in months. */
    termsMonths: number[];
}

/**
 * One transaction as the screen shows it.
 *
 * `amountMinor` is signed — negative is money out. A separate direction field would let the sign
 * and the direction contradict each other.
 */
/**
 * One meaning given to part of a transaction.
 *
 * `countryCode` is null for Romania. It sits beside the category rather than inside it because
 * Declarația Unică declares foreign income in its own section, per country *and* per type — so
 * `RENT` + `DE` and `RENT` + `RO` are different rows on the form.
 */
export interface TransactionSplit {
    amountMinor: number;
    categoryCode: string;
    countryCode: string | null;
}

/** Which way money moves. The sign of a stored amount, chosen in a form as a toggle. */
export type MoneyDirection = 'in' | 'out';

/**
 * A person's own label for their spending — "restaurants", "fuel".
 *
 * Not a tax category: every one of these is `EXPENSE` as far as a return is concerned. Tags exist to
 * filter and to answer "what did I spend on food last year", and the name is decrypted for its owner.
 */
export interface Tag {
    id: string;
    name: string;
}

export function parseTags(payload: unknown): Tag[] {
    const body = obj(payload);

    return (Array.isArray(body.tags) ? body.tags : []).map((entry): Tag => {
        const row = obj(entry);

        return { id: str(row, 'id'), name: str(row, 'name') };
    });
}

/** A category a transaction may be said to be, from `config/reference/tax_categories.php`. */
export interface TaxCategory {
    code: string;
    /** Groups the dropdown, and says which totals it joins. Not a tax rule. */
    income: boolean;
    /** The way money filed under it can move; the server refuses any other. */
    direction: MoneyDirection | 'either';
    /** Offered already chosen when money moves in this category's only direction. */
    preselected: boolean;
}

/** The categories money moving this way can be given. */
export function categoriesFor(categories: TaxCategory[], direction: MoneyDirection): TaxCategory[] {
    return categories.filter((category) => category.direction === 'either' || category.direction === direction);
}

/**
 * The category to show once the direction is known: the one already chosen while it still fits,
 * otherwise the catalogue's preselection for that direction, otherwise none. Flipping the toggle on a
 * dividend must not leave "Dividends" selected on money going out, which the server would refuse.
 */
/** Money in and money out, as every control choosing between them marks them. */
export const DIRECTION_ICONS: Record<MoneyDirection, LucideIcon> = { in: ArrowDownLeft, out: ArrowUpRight };

export function categoryFor(categories: TaxCategory[], code: string, direction: MoneyDirection): string {
    const fitting = categoriesFor(categories, direction);

    if (fitting.some((category) => category.code === code)) {
        return code;
    }

    return fitting.find((category) => category.preselected && category.direction === direction)?.code ?? '';
}

/** Minor units in one major unit. Every currency the wallet records is kept to two places, as lei are in bani. */
export const MINOR_PER_MAJOR = 100;

/** A typed major amount and a direction as signed minor units — rounded once, so no fractional bani reach the API. */
export function signedMinor(amount: string, direction: MoneyDirection): number {
    const magnitude = Math.round(Math.abs(Number(amount)) * MINOR_PER_MAJOR);

    return direction === 'out' ? -magnitude : magnitude;
}

/** A plain amount as a person types it: digits, then at most two places after a point or a comma. */
const TYPED_AMOUNT = /^\d+(?:[.,]\d{1,2})?$/;

/**
 * A typed amount as minor units, or null when it is not one — empty, signed, or more precise than
 * the money it describes. Null rather than a guess, so a half-typed "12," narrows nothing instead
 * of narrowing by 12.
 */
export function typedMinor(amount: string): number | null {
    const trimmed = amount.trim();

    if (!TYPED_AMOUNT.test(trimmed)) {
        return null;
    }

    const minor = Math.round(Number(trimmed.replace(',', '.')) * MINOR_PER_MAJOR);

    return Number.isSafeInteger(minor) ? minor : null;
}

export interface TransactionSummary {
    id: string;
    accountId: string;
    accountName: string;
    /** The source's kind. The general source has no stored name; the screen names it by kind. */
    accountKind: string;
    /** Where an automatic investments account keeps its money, or null for any other. */
    accountHeldAt: string | null;
    bookedAt: string;
    amountMinor: number;
    currencyCode: string;
    description: string;
    counterparty: string | null;
    /** Whether this money has been matched to something that explains it. */
    classificationStatus: string;
    /** What it was said to be. Empty until someone answers. */
    splits: TransactionSplit[];
    source: string;
    /** The document it was built from. A merge keeps the document-backed row. */
    documentId: string | null;
    /** Where it happened, when it is known. The money still sits in its account. */
    bankId: string | null;
    bankName: string | null;
    /** The person's own labels. Never a tax vocabulary — see {@link Tag}. */
    tags: Tag[];
    /** The statement import that created it, for undoing a whole import. */
    importId: string | null;
    /**
     * The statement line it was made from, where there is one.
     *
     * Null for a transaction somebody typed. Carried with the row rather than fetched when a dialog
     * opens, because it is four short strings and the alternative is a request per row looked at.
     */
    sourceLine: SourceLine | null;
    /**
     * Half of a move between two of the taxpayer's accounts: the account of the other half, or null for
     * any other row. Such a row is changed only by deleting the move — both halves go together.
     */
    movedWithAccountId: string | null;
    /** A payout a move took on, or null when it was not. */
    movedBy: MovedBy | null;
}

/**
 * The move a payout went with: its outgoing half — what undoing it deletes, the incoming half with it —
 * the account the money went to, and the day.
 */
export interface MovedBy {
    transactionId: string;
    accountId: string;
    bookedAt: string;
}

function parseMovedBy(raw: unknown): MovedBy | null {
    if (typeof raw !== 'object' || raw === null) {
        return null;
    }

    const row = raw as Record<string, unknown>;
    const transactionId = nullableStr(row, 'transaction_id');
    const accountId = nullableStr(row, 'account_id');
    const bookedAt = nullableStr(row, 'booked_at');

    return transactionId === null || accountId === null || bookedAt === null
        ? null
        : { transactionId, accountId, bookedAt };
}

/** What the bank's own file said, before anything was made of it. */
export interface SourceLine {
    importId: string;
    fileName: string | null;
    documentId: string | null;
    rowNumber: number;
    description: string | null;
    counterparty: string | null;
    reference: string | null;
    /**
     * Every field the file named for this line, under the file's own column names, in its order —
     * the bank's row as the bank wrote it. Personal identifiers were never kept. Empty for a line
     * imported before these were.
     */
    fields: Array<{ name: string; value: string }>;
}

/** Lookalike transactions gathered for a person to merge or keep. */
export interface DuplicateGroup {
    /** The row a merge keeps — decided on the server by the same rule the merge applies. */
    survivorId: string;
    transactions: TransactionSummary[];
}

export interface TransactionPage {
    transactions: TransactionSummary[];
    /** Rows matching the filters, across every page — what the pager counts. */
    total: number;
    page: number;
    perPage: number;
    /** The vocabulary the classification dialog offers; the server validates against the same list. */
    categories: TaxCategory[];
    /**
     * The banks reachable under the other filters in force — what the bank *filter* offers.
     *
     * Narrowed by every filter except the bank itself, so filtering by a tag leaves only the banks
     * that tag appears at, while choosing a bank never reduces the list to that one bank. The form
     * that *assigns* a bank offers every bank instead: you have to be able to record the first
     * transaction at a bank you have never used.
     */
    bankIdsInUse: string[];
    /**
     * The sources those rows are on — what the account *filter* offers.
     *
     * Narrowed the same way, and for a sharper reason: a cash holding's rows are never listed at
     * all, and a term deposit's are not listed until interest has been posted to it, so both were
     * choices that answered "no transactions". The form that *records* a transaction offers the
     * stream sources instead — a holding cannot receive one.
     */
    accountIdsInUse: string[];
    /** The currencies those rows are in — what the currency filter offers, narrowed the same way. */
    currenciesInUse: string[];
    /**
     * How the amounts under the other filters are spread, in buckets on a 1-2-5 scale, ascending —
     * what the amount filter draws and slides on. Empty for no rows.
     */
    amountHistogram: AmountBucket[];
}

/** One bar of the amount histogram: how many amounts are at least `from` and under `to`, in minor units. */
export interface AmountBucket {
    from: number;
    to: number;
    count: number;
}

/**
 * Everything the subject holds, added into one currency for display.
 *
 * `rates` and `rateDate` come with it because a single number without them is a claim nobody can
 * check — the screen shows the rate and the day it was published beside the figure.
 *
 * `complete` is false when a currency had no published rate and was left out. A total that quietly
 * omits a currency reads as smaller wealth rather than as missing data, so the screen says so.
 *
 * Never a fiscal figure: a tax conversion is each rule's own decision, with its own provenance.
 */
export interface NetWorth {
    currencyCode: string;
    amountMinor: number;
    /** Per source currency: the per-unit rate used and the date it was published. */
    rates: Record<string, { rate: string; rateDate: string; source: string }>;
    /** Currencies excluded for want of a rate. */
    missing: string[];
    complete: boolean;
}

/** One part of where the money is, and its share of the whole as a decimal ("0.4235"). */
export interface HoldingGroup extends Holding {
    group: (typeof HOLDING_GROUPS)[number];
    share: string;
}

const HOLDING_GROUPS = ['deposits', 'general', 'cash', 'other', 'investments'] as const;

/** Amounts per currency, and the same amounts in the display currency. */
export interface Holding {
    amounts: Record<string, number>;
    converted: NetWorth;
}

export interface WalletTotals {
    /** Everything added together in the display currency — an indication, never a fiscal figure. */
    netWorth: NetWorth;
    holdings: {
        /** Recorded in General — below zero while its earlier records are not imported. */
        general: Holding;
        /**
         * Moved out of a tracked account as the taxpayer's own transfer, landing somewhere this
         * application does not hold. Shown with General rather than beside it: it is money in an
         * account, and which account is a detail the taxpayer did not record.
         */
        internal: Holding;
        /** Running principal, plus interest paid into a deposit and not yet settled. */
        deposits: Holding;
        cash: Holding;
        /** Broker, crypto and other accounts, recorded the same way as General. */
        other: Holding;
        /** The live value of bonds and shares held — valued on read, never a balance. */
        investments: Holding;
        /** What can be spent today: General, cash and the accounts held elsewhere. */
        available: Holding;
    };
    /**
     * Where the money is, as the dashboard draws it — deposits, General with the accounts held elsewhere,
     * cash, and other accounts once there is one — each with its share of them all, worked out by the server.
     */
    breakdown: HoldingGroup[];
    depositCount: number;
    /** What the running deposits will have earned by maturity — gross, a forecast. */
    interestAtMaturity: Holding;
    /** Interest already paid, net. */
    interestReceived: Holding;
    /** Lent and not yet paid back. Beside what the taxpayer has, never part of it. */
    owedToMe: Holding;
    /**
     * The first day recorded in an account that ends below zero — what it held before then is not
     * imported. Null when every account adds up.
     */
    recordsShortFrom: string | null;
}

/** The running deposits at one bank. */
export interface BankDeposits {
    /** Null, with `name` and `code`, for deposits recorded before banks were imported. */
    bankId: string | null;
    name: string | null;
    code: string | null;
    /** Where this installation serves the bank's logo, or null. */
    logoUrl: string | null;
    depositCount: number;
    principal: Record<string, number>;
    interestAtMaturity: Record<string, number>;
    converted: NetWorth;
    nextMaturityAt: string;
    /** Its principal's share of every running deposit's, as a decimal — worked out by the server. */
    share: string;
}

export interface WalletOverview {
    totals: WalletTotals;
    banks: BankDeposits[];
    maturing: DepositSummary[];
    maturingTotal: number;
}

/**
 * The enum cases the add-account form offers, in the order they appear.
 *
 * Mirrors `Kern\TaxRomania\Wallet\Enums\AccountKind`; `WalletLabelCoverageTest` asserts every case has
 * a label, and the server re-validates with `Rule::enum`, so a stale entry here is rejected rather
 * than stored.
 */
/**
 * The kinds a source can be, in the order a form offers them.
 *
 * `GENERAL` is created with the taxpayer and never chosen from a form, so it is listed for labelling
 * but filtered out of the "new source" select — see `STREAM_KINDS` for the split that decides where
 * a transaction may be recorded.
 */
export const ACCOUNT_KINDS = ['GENERAL', 'CASH', 'TERM_DEPOSIT', 'INVESTMENTS', 'BROKER', 'CRYPTO', 'OTHER'] as const;

/**
 * Sources that receive transactions: typed by hand or parsed out of a statement.
 *
 * The others — cash, term deposits and investments — are a single declared value or movements
 * computed from declared terms, so posting an arbitrary transaction into them detaches the ledger
 * from the thing it describes. The form offers only these; the server enforces the same rule where a form cannot.
 */
export const STREAM_KINDS = ['GENERAL', 'BROKER', 'CRYPTO', 'OTHER'] as const;

/**
 * The kinds the Accounts screen lists, and filters by.
 *
 * `GENERAL` is not among them: it is created with the taxpayer and there is exactly one. Nor is
 * `INVESTMENTS`: a holding opens the account its payments arrive in, and the screen leaves it off.
 */
export const LISTED_KINDS = ACCOUNT_KINDS.filter((kind) => kind !== 'GENERAL' && kind !== 'INVESTMENTS');

/**
 * The kinds a person can open: those listed, but for `CRYPTO` — a coin is held, from the market, as a
 * share is. A crypto account opened before stays, and is listed and edited as it was.
 */
export const OPENABLE_KINDS = LISTED_KINDS.filter((kind) => kind !== 'CRYPTO');

/** Whether transactions may be recorded against a source of this kind. */
export function isStreamKind(kind: string): boolean {
    return (STREAM_KINDS as readonly string[]).includes(kind);
}

/**
 * The account a new transaction starts on, out of those the form offers: General — the source
 * every taxpayer has and everything lands on unless told otherwise — and, failing that, the first.
 */
export function entryAccount<T extends { kind: string }>(offered: T[]): T | undefined {
    return offered.find((account) => account.kind === 'GENERAL') ?? offered[0];
}

/**
 * What to call a source on screen.
 *
 * `GENERAL` is the system's own source — created with the taxpayer, never named by anyone — so it
 * carries no stored name and the screen supplies one. Everything else is called what its owner
 * called it.
 */
export interface NamedSource {
    kind: string;
    displayName: string;
    heldAt?: string | null;
    currencyCode?: string | null;
}

/** A transaction's account, as `sourceName` names it. */
export function transactionSource(transaction: {
    accountKind: string;
    accountName: string;
    accountHeldAt: string | null;
    currencyCode: string;
}): NamedSource {
    return {
        kind: transaction.accountKind,
        displayName: transaction.accountName,
        heldAt: transaction.accountHeldAt,
        currencyCode: transaction.currencyCode,
    };
}

export function sourceName(account: NamedSource, generalLabel: string, heldAtLabels: Record<string, string>): string {
    if (account.kind === 'GENERAL') {
        return generalLabel;
    }

    // An investments account is opened by a holding and named for its place and currency; its stored name is
    // in the server's language, so the screen words it in the person's own.
    const place = account.heldAt == null ? undefined : heldAtLabels[account.heldAt];

    return place === undefined || account.currencyCode == null
        ? account.displayName
        : `${place} · ${account.currencyCode}`;
}

/**
 * The currency this product is denominated in, which no setting can remove.
 *
 * Mirrors `Kern\Platform\Money\CurrencyCode::BASE`. A list of *offered*
 * currencies is a setting and comes from `useCurrencies()`; this is the one code that is not a
 * choice, and it is here so a default never has to reach for a list it does not have — a form
 * builder outside a component cannot call a hook.
 */
export const BASE_CURRENCY = 'RON';

/** Mirrors `Kern\TaxRomania\Wallet\Enums\RateType`. */
export const RATE_TYPES = ['FIXED', 'VARIABLE'] as const;

/** Mirrors `Kern\TaxRomania\Wallet\Enums\InterestMethod`. */
export const INTEREST_METHODS = ['SIMPLE', 'COMPOUND'] as const;

/** Mirrors `Kern\TaxRomania\Wallet\Enums\PaymentFrequency`. */
export const PAYMENT_FREQUENCIES = ['MONTHLY', 'QUARTERLY', 'SEMI_ANNUAL', 'ANNUAL', 'AT_MATURITY'] as const;

/*
 * There is deliberately no `DAY_COUNTS` constant beside these. The convention is not offered as a
 * choice: it is set by the bank's contract, and picking the wrong one moves the interest by about
 * 1.4% (365 against 360 as the denominator) with nothing about the result looking wrong. The
 * deposits endpoint sends the configured default, which the form shows read-only. The labels for
 * every case still live in the dictionaries, because that value has to be rendered.
 */

function money(value: unknown): Record<string, number> {
    const source = obj(value);
    const out: Record<string, number> = {};

    for (const [code, amount] of Object.entries(source)) {
        if (typeof amount === 'number') {
            out[code] = amount;
        }
    }

    return out;
}

function parseNetWorth(payload: unknown): NetWorth {
    const row = obj(payload);
    const rates: NetWorth['rates'] = {};

    for (const [currency, detail] of Object.entries(obj(row.rates))) {
        const entry = obj(detail);

        rates[currency] = {
            rate: str(entry, 'rate'),
            rateDate: str(entry, 'rate_date'),
            source: str(entry, 'source'),
        };
    }

    return {
        currencyCode: str(row, 'currency_code'),
        amountMinor: num(row, 'amount_minor'),
        rates,
        missing: (Array.isArray(row.missing) ? row.missing : []).filter(
            (code): code is string => typeof code === 'string',
        ),
        // Absent means incomplete rather than complete: a total is only trustworthy when the server
        // said so, and defaulting the other way would hide exactly the case this flag exists for.
        complete: row.complete === true,
    };
}

function parseAccount(payload: unknown): AccountSummary {
    const row = obj(payload);

    return {
        id: str(row, 'id'),
        displayName: str(row, 'display_name'),
        kind: str(row, 'kind'),
        heldAt: nullableStr(row, 'held_at'),
        currencyCode: nullableStr(row, 'currency_code'),
        balances: (Array.isArray(row.balances) ? row.balances : []).map((entry): AccountBalance => {
            const balance = obj(entry);

            return {
                currencyCode: str(balance, 'currency_code'),
                amountMinor: num(balance, 'amount_minor'),
            };
        }),
        source: str(row, 'source'),
        deposit: parseDepositFacts(row.deposit),
    };
}

function parseDepositFacts(payload: unknown): DepositFacts | null {
    if (payload === null || payload === undefined) {
        return null;
    }

    const row = obj(payload);

    return {
        currencyCode: str(row, 'currency_code'),
        startsAt: str(row, 'starts_at'),
        principalMinor: num(row, 'principal_minor'),
        maturityAt: str(row, 'maturity_at'),
        termMonths: num(row, 'term_months'),
        annualRate: nullableStr(row, 'annual_rate'),
        rateType: str(row, 'rate_type'),
        interestMethod: str(row, 'interest_method'),
        paymentFrequency: str(row, 'payment_frequency'),
        dayCountConvention: str(row, 'day_count_convention'),
        closed: row.closed === true,
        interestPosted: row.interest_posted === true,
        interestReceivedMinor: num(row, 'interest_received_minor'),
        fundingAccountId: nullableStr(row, 'funding_account_id'),
        bankId: nullableStr(row, 'bank_id'),
        interestAtMaturityMinor: nullableNum(row, 'interest_at_maturity_minor'),
        totalDays: num(row, 'total_days'),
        daysToMaturity: num(row, 'days_to_maturity'),
    };
}

function parseDeposit(payload: unknown): DepositSummary {
    const row = obj(payload);

    return {
        id: str(row, 'id'),
        displayName: str(row, 'display_name'),
        currencyCode: str(row, 'currency_code'),
        principalMinor: num(row, 'principal_minor'),
        annualRate: nullableStr(row, 'annual_rate'),
        rateType: str(row, 'rate_type'),
        paymentFrequency: str(row, 'payment_frequency'),
        openedAt: str(row, 'opened_at'),
        maturityAt: str(row, 'maturity_at'),
        closed: row.closed === true,
        interestAtMaturityMinor: nullableNum(row, 'interest_at_maturity_minor'),
        totalDays: num(row, 'total_days'),
        daysToMaturity: nullableNum(row, 'days_to_maturity'),
    };
}

export interface AccountList {
    accounts: AccountSummary[];
    /** The deposit form's options, served with accounts because a deposit *is* an account. */
    formOptions: DepositFormOptions;
}

export function parseAccounts(payload: unknown): AccountList {
    const body = obj(payload);
    const options = obj(body.form_options);

    return {
        accounts: (Array.isArray(body.accounts) ? body.accounts : []).map(parseAccount),
        formOptions: {
            termsMonths: (Array.isArray(options.terms_months) ? options.terms_months : []).filter(
                (months): months is number => typeof months === 'number' && Number.isInteger(months) && months > 0,
            ),
        },
    };
}

/** One catalogue entry, from `ShowTaxCategoriesController` or the transactions list. */
function parseCategory(entry: unknown): TaxCategory {
    const category = obj(entry);

    const direction = str(category, 'direction');

    return {
        code: str(category, 'code'),
        income: category.income === true,
        // An unknown value reads as the narrowest answer rather than as "either": offering a category
        // nowhere is a missing option, offering it everywhere is a refused save.
        direction: direction === 'in' || direction === 'out' || direction === 'either' ? direction : 'in',
        preselected: category.preselected === true,
    };
}

/** A bank a deposit can be opened at, from the imported ECB list. */
export interface Bank {
    id: string;
    /** Built from the registered name — "Banca Transilvania", not "BANCA TRANSILVANIA S.A.". */
    name: string;
    /** The 4-letter code from the bank's BIC, or null where none is mapped. */
    code: string | null;
    countryCode: string;
    /** False for a bank that has closed or merged — listed only where an old statement needs it. */
    active: boolean;
    /** The group it belongs to — "Erste Group Bank" for BCR — or null. */
    group: string | null;
    /** Where this installation serves the bank's logo, or null: draw its initials. */
    logoUrl: string | null;
}

export function parseBanks(payload: unknown): Bank[] {
    const body = obj(payload);

    return (Array.isArray(body.banks) ? body.banks : []).map((entry): Bank => {
        const row = obj(entry);

        return {
            id: str(row, 'id'),
            name: str(row, 'name'),
            code: nullableStr(row, 'code'),
            countryCode: str(row, 'country_code'),
            active: row.active !== false,
            group: nullableStr(row, 'group'),
            logoUrl: nullableStr(row, 'logo_url'),
        };
    });
}

/**
 * How a bank reads in a list: its name, its code beside it where it has one, and — for a list that
 * includes them — `closedLabel` after a bank that no longer exists.
 */
export function bankLabel(bank: Bank, closedLabel?: string): string {
    const label = bank.code === null ? bank.name : `${bank.name} · ${bank.code}`;

    return bank.active || closedLabel === undefined ? label : `${label} (${closedLabel})`;
}

export function parseTaxCategories(payload: unknown): TaxCategory[] {
    const body = obj(payload);

    return (Array.isArray(body.categories) ? body.categories : []).map(parseCategory);
}

/** One transaction row — shared by the list and the duplicates view, so they read it identically. */
function parseTransactionRow(entry: unknown): TransactionSummary {
    const row = obj(entry);

    return {
        id: str(row, 'id'),
        accountId: str(row, 'account_id'),
        accountName: str(row, 'account_name'),
        accountKind: str(row, 'account_kind'),
        accountHeldAt: nullableStr(row, 'account_held_at'),
        movedWithAccountId: nullableStr(row, 'moved_with_account_id'),
        movedBy: parseMovedBy(row.moved_by),
        bookedAt: str(row, 'booked_at'),
        amountMinor: num(row, 'amount_minor'),
        currencyCode: str(row, 'currency_code'),
        description: str(row, 'description'),
        counterparty: nullableStr(row, 'counterparty'),
        classificationStatus: str(row, 'classification_status'),
        splits: (Array.isArray(row.splits) ? row.splits : []).map((splitEntry): TransactionSplit => {
            const split = obj(splitEntry);

            return {
                amountMinor: num(split, 'amount_minor'),
                categoryCode: str(split, 'category_code'),
                countryCode: nullableStr(split, 'country_code'),
            };
        }),
        source: str(row, 'source'),
        documentId: nullableStr(row, 'document_id'),
        bankId: nullableStr(row, 'bank_id'),
        bankName: nullableStr(row, 'bank_name'),
        tags: (Array.isArray(row.tags) ? row.tags : []).map((tagEntry): Tag => {
            const tag = obj(tagEntry);

            return { id: str(tag, 'id'), name: str(tag, 'name') };
        }),
        importId: nullableStr(row, 'import_id'),
        sourceLine: ((): SourceLine | null => {
            const line = row.source_line;

            if (typeof line !== 'object' || line === null) {
                return null;
            }

            const source = obj(line);

            return {
                importId: str(source, 'import_id'),
                fileName: nullableStr(source, 'file_name'),
                documentId: nullableStr(source, 'document_id'),
                rowNumber: typeof source.row_number === 'number' ? source.row_number : 0,
                description: nullableStr(source, 'description'),
                counterparty: nullableStr(source, 'counterparty'),
                reference: nullableStr(source, 'reference'),
                fields: Object.entries(
                    typeof source.fields === 'object' && source.fields !== null && !Array.isArray(source.fields)
                        ? source.fields
                        : {},
                ).flatMap(([name, value]) => (typeof value === 'string' ? [{ name, value }] : [])),
            };
        })(),
    };
}

export function parseDuplicateGroups(payload: unknown): DuplicateGroup[] {
    const body = obj(payload);

    return (Array.isArray(body.groups) ? body.groups : []).map((entry): DuplicateGroup => {
        const group = obj(entry);

        return {
            survivorId: str(group, 'survivor_id'),
            transactions: (Array.isArray(group.transactions) ? group.transactions : []).map(parseTransactionRow),
        };
    });
}

export function parseTransactions(payload: unknown): TransactionPage {
    const body = obj(payload);

    return {
        transactions: (Array.isArray(body.transactions) ? body.transactions : []).map(parseTransactionRow),
        total: num(body, 'total'),
        page: num(body, 'page'),
        perPage: num(body, 'per_page'),
        categories: parseTaxCategories(payload),
        bankIdsInUse: strings(body.bank_ids_in_use),
        accountIdsInUse: strings(body.account_ids_in_use),
        currenciesInUse: strings(body.currencies_in_use),
        amountHistogram: (Array.isArray(body.amount_histogram) ? body.amount_histogram : []).flatMap(
            (entry): AmountBucket[] => {
                const bucket = obj(entry);
                const from = bucket.from;
                const to = bucket.to;
                const count = bucket.count;

                return Number.isSafeInteger(from) && Number.isSafeInteger(to) && Number.isSafeInteger(count)
                    ? [{ from: from as number, to: to as number, count: count as number }]
                    : [];
            },
        ),
    };
}

function parseHolding(payload: unknown): Holding {
    const row = obj(payload);

    return { amounts: money(row.amounts), converted: parseNetWorth(row.converted) };
}

export function parseWalletOverview(payload: unknown): WalletOverview {
    const body = obj(payload);
    const totals = obj(body.totals);
    const holdings = obj(totals.holdings);

    return {
        totals: {
            netWorth: parseNetWorth(totals.net_worth),
            holdings: {
                general: parseHolding(holdings.general),
                internal: parseHolding(holdings.internal),
                deposits: parseHolding(holdings.deposits),
                cash: parseHolding(holdings.cash),
                other: parseHolding(holdings.other),
                investments: parseHolding(holdings.investments),
                available: parseHolding(holdings.available),
            },
            breakdown: (Array.isArray(totals.breakdown) ? totals.breakdown : []).map((entry): HoldingGroup => {
                const row = obj(entry);
                const group = HOLDING_GROUPS.find((known) => known === row.group);

                if (group === undefined) {
                    throw new TypeError(`Unknown holding group: ${String(row.group)}`);
                }

                return { ...parseHolding(row), group, share: str(row, 'share') };
            }),
            depositCount: num(totals, 'deposit_count'),
            interestAtMaturity: parseHolding(totals.interest_at_maturity),
            interestReceived: parseHolding(totals.interest_received),
            owedToMe: parseHolding(totals.owed_to_me),
            recordsShortFrom: nullableStr(totals, 'records_short_from'),
        },
        banks: (Array.isArray(body.banks) ? body.banks : []).map((entry): BankDeposits => {
            const row = obj(entry);

            return {
                bankId: nullableStr(row, 'bank_id'),
                name: nullableStr(row, 'name'),
                code: nullableStr(row, 'code'),
                logoUrl: nullableStr(row, 'logo_url'),
                depositCount: num(row, 'deposit_count'),
                principal: money(row.principal),
                interestAtMaturity: money(row.interest_at_maturity),
                converted: parseNetWorth(row.converted),
                nextMaturityAt: str(row, 'next_maturity_at'),
                share: str(row, 'share'),
            };
        }),
        maturing: (Array.isArray(body.maturing) ? body.maturing : []).map(parseDeposit),
        maturingTotal: num(body, 'maturing_total'),
    };
}

/** The deposit fields a CSV column can be named for; everything else is one answer for the file. */
export const DEPOSIT_CSV_COLUMNS = [
    'starts_at',
    'principal',
    'annual_rate',
    'term_months',
    'bank',
    'currency',
] as const;

export type DepositCsvColumn = (typeof DEPOSIT_CSV_COLUMNS)[number];

/** What one mapped cell read as: `value` null when the cell is not what its column promised. */
export interface DepositCsvCell<T> {
    value: T | null;
    cell: string;
}

/** One line of the file, read under the mapping — absent fields are the ones no column was named for. */
export interface DepositCsvRow {
    line: number;
    startsAt: DepositCsvCell<string> | null;
    principalMinor: DepositCsvCell<number> | null;
    annualRate: DepositCsvCell<string> | null;
    termMonths: DepositCsvCell<number> | null;
    bankId: DepositCsvCell<string> | null;
    currencyCode: DepositCsvCell<string> | null;
}

/** `POST wallet/deposits/csv` — the file's columns, its first lines, and every line read. */
export interface DepositCsv {
    headers: string[];
    sample: string[][];
    rows: DepositCsvRow[];
}

function csvCell<T>(raw: unknown, read: (value: unknown) => T | null): DepositCsvCell<T> | null {
    if (raw === null || raw === undefined) {
        return null;
    }

    const row = obj(raw);

    return { value: read(row.value), cell: str(row, 'cell') };
}

const asString = (value: unknown): string | null => (typeof value === 'string' ? value : null);
const asNumber = (value: unknown): number | null => (typeof value === 'number' ? value : null);

export function parseDepositCsv(payload: unknown): DepositCsv {
    const body = obj(payload);
    const strings = (value: unknown): string[] =>
        Array.isArray(value) ? value.map((entry) => (typeof entry === 'string' ? entry : '')) : [];

    return {
        headers: strings(body.headers),
        sample: Array.isArray(body.sample) ? body.sample.map(strings) : [],
        rows: (Array.isArray(body.rows) ? body.rows : []).map((entry): DepositCsvRow => {
            const row = obj(entry);
            const values = obj(row.values);

            return {
                line: num(row, 'line'),
                startsAt: csvCell(values.starts_at, asString),
                principalMinor: csvCell(values.principal_minor, asNumber),
                annualRate: csvCell(values.annual_rate, asString),
                termMonths: csvCell(values.term_months, asNumber),
                bankId: csvCell(values.bank_id, asString),
                currencyCode: csvCell(values.currency_code, asString),
            };
        }),
    };
}

/**
 * `GET .../wallet/deposits/term` — what a term makes of a start, worked out by the server: the maturity,
 * whether a weekend moved it to the Monday after, and the days interest runs over.
 */
export interface DepositTermPreview {
    maturityAt: string;
    movedFromWeekend: boolean;
    days: number;
}

export function parseDepositTermPreview(payload: unknown): DepositTermPreview {
    const row = obj(payload);

    return {
        maturityAt: str(row, 'maturityAt'),
        movedFromWeekend: row.movedFromWeekend === true,
        days: num(row, 'days'),
    };
}
