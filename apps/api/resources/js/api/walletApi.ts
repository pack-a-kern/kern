import { apiRequest } from '../lib/http';
import {
    type AccountList,
    type Bank,
    type DepositCsv,
    type DepositCsvColumn,
    type DepositTermPreview,
    type DuplicateGroup,
    type TaxCategory,
    type Tag,
    type TransactionPage,
    type WalletOverview,
    parseAccounts,
    parseBanks,
    parseDepositCsv,
    parseDepositTermPreview,
    parseDuplicateGroups,
    parseTags,
    parseTaxCategories,
    parseTransactions,
    parseWalletOverview,
} from '../types/wallet';

/**
 * Wallet reads, all scoped to one tax subject.
 *
 * The subject id is a required argument rather than read from storage inside these functions: it is
 * part of the URL and therefore part of what is being asked for, and a caller that has not chosen a
 * subject should fail at its own call site rather than silently query whichever subject happened to
 * be in `localStorage`.
 */
export async function getWalletOverview(subjectId: string): Promise<WalletOverview> {
    return parseWalletOverview(
        JSON.parse(await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/overview`)),
    );
}

/**
 * `GET .../wallet/accounts` — every account, term deposits included. The automatic investments accounts only
 * on request: the transactions filter names them, nothing else lists them.
 *
 * There is no separate deposits call: a deposit *is* an account, distinguished by carrying terms.
 * The response also brings the deposit form's options, so the one add-form has one source for them.
 */
export async function listAccounts(subjectId: string): Promise<AccountList> {
    return parseAccounts(JSON.parse(await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/accounts`)));
}

/**
 * `PATCH .../wallet/accounts/{id}` — edit a source, and a deposit's terms with it.
 *
 * Every field is optional and an omitted one is left alone, so a form that sends only what changed
 * cannot blank the rest. `kind` is refused outright: it decides whether transactions may be recorded
 * against the source at all, so changing it would reinterpret what is already stored.
 *
 * Editing a deposit re-computes the interest it has not yet paid, and leaves settled periods alone.
 */
export async function updateAccount(subjectId: string, accountId: string, body: UpdateAccountRequest): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/accounts/${encodeURIComponent(accountId)}`, {
        method: 'PATCH',
        body,
    });
}

/**
 * `DELETE .../wallet/accounts/{id}` — remove an account nothing points at.
 *
 * Answers `409` when transactions or interest events still reference it, because deleting would
 * take records a past year's figures were computed from. Closing the account is the answer for one
 * that genuinely existed; deleting is for one that should never have.
 */
export async function deleteAccount(subjectId: string, accountId: string): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/accounts/${encodeURIComponent(accountId)}`, {
        method: 'DELETE',
    });
}

/**
 * `PATCH .../wallet/transactions/{id}` — corrects a transaction.
 *
 * Every field optional, and an omitted one is left alone: a form that sends only what changed
 * cannot blank the rest. The account and the currency are not editable — a transaction recorded
 * against the wrong source is a different transaction, and moving it would reinterpret a balance
 * that has already been read.
 */
export async function updateTransaction(
    subjectId: string,
    transactionId: string,
    body: {
        amount_minor?: number;
        booked_at?: string;
        description?: string;
        counterparty?: string | null;
        currency_code?: string;
        /** Null clears the bank. */
        bank_id?: string | null;
        /** The whole set of tag names, by name so a new one is made by typing it. */
        tags?: string[];
        /**
         * Or a change to the set the row holds when the server writes it — what a bulk change sends, so
         * rows fetched earlier cannot put back a tag removed since. Never with `tags`.
         */
        tags_add?: string[];
        tags_remove?: string[];
    },
): Promise<void> {
    await apiRequest(
        `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/${encodeURIComponent(transactionId)}`,
        { method: 'PATCH', body },
    );
}

/**
 * `PUT .../wallet/transactions/{id}/splits` — says what a transaction was.
 *
 * Replaces rather than appends: correcting a label means sending the splits again, and an empty list
 * returns the transaction to the unclassified worklist. The amounts must add up to the transaction
 * exactly — splits partition it, they do not annotate it, and a remainder would be income nobody has
 * an answer for.
 */
export async function classifyTransaction(
    subjectId: string,
    transactionId: string,
    splits: Array<{ amount_minor: number; category_code: string; country_code?: string | null }>,
): Promise<void> {
    await apiRequest(
        `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/${encodeURIComponent(transactionId)}/splits`,
        { method: 'PUT', body: { splits } },
    );
}

/** `DELETE .../wallet/transactions/{id}` — remove a transaction and the splits that categorise it. */
export async function deleteTransaction(subjectId: string, transactionId: string): Promise<void> {
    await apiRequest(
        `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/${encodeURIComponent(transactionId)}`,
        { method: 'DELETE' },
    );
}

/**
 * `PUT .../wallet/display-currency` — which currency this subject's totals are added up in.
 *
 * A display preference. It changes how a dashboard sums figures, never how a tax is computed: a
 * fiscal conversion is each rule's own decision, with its own rate, date and source recorded beside
 * the result.
 */
export async function setDisplayCurrency(subjectId: string, currencyCode: string): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/display-currency`, {
        method: 'PUT',
        body: { display_currency: currencyCode },
    });
}

/** Fields the "add account" form collects. Amounts and codes only — nothing derived. */
export interface OpenAccountRequest {
    /** Every kind but a deposit, which is named after its bank instead. */
    display_name?: string;
    kind: string;
    /** A default for the transaction form; required only for a deposit, which has one by nature. */
    currency_code?: string;
    /** A deposit's own start date — the day interest begins accruing. Deposits only. */
    starts_at?: string;
    /** What a cash holding is worth, in minor units. Cash only — it *is* the source's value. */
    holding_amount_minor?: number;

    /*
     * Deposit terms. Sent only when `kind` is `TERM_DEPOSIT`, and rejected by the server for any
     * other kind — a term deposit is an account, not a separate thing, so there is one form and one
     * endpoint for both.
     *
     * `principal_minor` is an integer in minor units and `annual_rate` a decimal *string*. Neither
     * is a float: both feed an interest calculation whose result lands on a tax return, and binary
     * floating point cannot represent 5.40 exactly.
     */
    principal_minor?: number;
    /**
     * The term, in months, as a deposit is bought. The server works the maturity out from it — interest
     * is `principal x rate x days / denominator`, counted to that date, so it is decided in one place.
     */
    term_months?: number;
    annual_rate?: string;
    rate_type?: string;
    interest_method?: string;
    payment_frequency?: string;
    /**
     * Optional, and the form never sends it: the server applies the configured default. Present
     * here because the API does accept one, for a contract stating a convention other than the
     * usual Actual/365.
     */
    day_count_convention?: string;
    /** Null clears it — a deposit funded from an account this application does not track. */
    funding_account_id?: string | null;
    /** The bank a deposit is at. Deposits only, and required for one. */
    bank_id?: string;
}

/**
 * The editable half of a source.
 *
 * Structurally the same fields as opening one, minus `kind` — which the server rejects rather than
 * ignores, so a caller cannot believe a change took effect that did not.
 */
export type UpdateAccountRequest = Partial<Omit<OpenAccountRequest, 'kind'>>;

/**
 * `POST .../wallet/accounts` — the display name and IBAN are encrypted server-side under the
 * subject's own key, so both are sent as plain fields exactly once and never returned again.
 */
export async function openAccount(subjectId: string, body: OpenAccountRequest): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/accounts`, {
        method: 'POST',
        body: { ...body },
    });
}

/** How a deposit CSV is written, and which column holds which field. */
export interface DepositCsvReading {
    separator: string;
    dateFormat: string;
    decimalSeparator: string;
    mapping: Partial<Record<DepositCsvColumn, string>>;
}

/**
 * `POST .../wallet/deposits/csv` — the file's columns and its lines read under the mapping. The file
 * is read and dropped by the server; nothing is stored, so this is sent again whenever the mapping
 * changes rather than referred to by an id.
 */
export async function readDepositCsv(subjectId: string, file: File, reading: DepositCsvReading): Promise<DepositCsv> {
    const body = new FormData();
    body.append('file', file);
    body.append('separator', reading.separator);
    body.append('date_format', reading.dateFormat);
    body.append('decimal_separator', reading.decimalSeparator);

    for (const [field, column] of Object.entries(reading.mapping)) {
        body.append(`mapping[${field}]`, column);
    }

    return parseDepositCsv(
        JSON.parse(
            await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/deposits/csv`, {
                method: 'POST',
                body,
            }),
        ),
    );
}

/** One deposit exactly as the account form sends it — the bulk endpoint checks it by the same rules. */
export type DepositRequest = Required<
    Pick<
        OpenAccountRequest,
        | 'bank_id'
        | 'currency_code'
        | 'starts_at'
        | 'principal_minor'
        | 'term_months'
        | 'annual_rate'
        | 'rate_type'
        | 'interest_method'
        | 'payment_frequency'
    >
> &
    Pick<OpenAccountRequest, 'funding_account_id'>;

/** `POST .../wallet/deposits` — opens every deposit, or none of them when one is refused. */
export async function openDeposits(subjectId: string, deposits: DepositRequest[]): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/deposits`, {
        method: 'POST',
        body: { deposits },
    });
}

/** `GET .../wallet/transactions` — recent activity, newest first, capped. */
/** `GET wallet/transactions/duplicates` — lookalike transactions, grouped for a person to settle. */
export async function listDuplicateTransactions(subjectId: string): Promise<DuplicateGroup[]> {
    return parseDuplicateGroups(
        JSON.parse(
            await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/duplicates`),
        ) as unknown,
    );
}

/** Combine lookalikes into one. The server picks the survivor and folds their documents together. */
export async function mergeDuplicateTransactions(subjectId: string, transactionIds: string[]): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/duplicates/merge`, {
        method: 'POST',
        body: { transaction_ids: transactionIds },
    });
}

/** These lookalikes are genuinely separate payments — stop raising them. */
export async function keepDuplicateTransactions(subjectId: string, transactionIds: string[]): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/duplicates/keep`, {
        method: 'POST',
        body: { transaction_ids: transactionIds },
    });
}

/** `GET wallet/categories` — the vocabulary a transaction can be classified with. */
/** `GET .../wallet/banks` — the banks a deposit can be opened at, from the imported ECB list. */
/**
 * The banks to choose from: the current ones, or with `includeClosed` also those that have closed or
 * merged — for a statement or transaction from before, never for opening a new deposit.
 */
export async function listBanks(subjectId: string, options: { includeClosed?: boolean } = {}): Promise<Bank[]> {
    const query = options.includeClosed === true ? '?include_closed=1' : '';

    return parseBanks(
        JSON.parse(await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/banks${query}`)),
    );
}

/** This taxpayer's own tags, for the filter and the chips input. */
export async function listTags(subjectId: string): Promise<Tag[]> {
    return parseTags(JSON.parse(await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/tags`)));
}

export async function renameTag(subjectId: string, tagId: string, name: string): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/tags/${encodeURIComponent(tagId)}`, {
        method: 'PATCH',
        body: { name },
    });
}

/** Folds `tagId` into `intoTagId`, which survives with both tags' transactions and rules. */
export async function mergeTags(subjectId: string, tagId: string, intoTagId: string): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/tags/${encodeURIComponent(tagId)}/merge`, {
        method: 'POST',
        body: { into_tag_id: intoTagId },
    });
}

export async function deleteTag(subjectId: string, tagId: string): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/tags/${encodeURIComponent(tagId)}`, {
        method: 'DELETE',
    });
}

export async function listTaxCategories(subjectId: string): Promise<TaxCategory[]> {
    return parseTaxCategories(
        JSON.parse(await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/categories`)) as unknown,
    );
}

export interface TransactionFilters {
    accountId?: string;
    bankId?: string;
    tagId?: string;
    /**
     * Part of a counterparty's name, as typed.
     *
     * Matched on the server against its decrypted directory rather than in SQL — a fragment cannot
     * be compared with a ciphertext, nor with the hash of a whole name. Every counterparty it
     * matches narrows the list, which is what makes "lukoil" find all five spellings of it.
     */
    counterparty?: string;
    /** `CLASSIFIED` or `UNCLASSIFIED`; anything else means every row. */
    classification?: string;
    /** One tax category code, as the catalogue spells it. Matches a row with a split in it. */
    categoryCode?: string;
    /** `IN` or `OUT`. */
    direction?: string;
    /** Three capital letters, as the transaction was recorded in. */
    currencyCode?: string;
    /**
     * The size of the amount, in minor units, whichever way the money went — the sign is
     * `direction`'s to narrow. Both ends inclusive; compared in each row's own currency.
     */
    amountMinMinor?: number;
    amountMaxMinor?: number;
    from?: string;
    to?: string;
    page?: number;
    perPage?: number;
}

/**
 * The ledger, narrowed and paged by the server.
 *
 * Every filter is sent rather than applied to what came back: one imported statement is more rows
 * than any window would hold, and a filter over a window answers about the window rather than about
 * the taxpayer's transactions.
 */
export async function listTransactions(subjectId: string, filters: TransactionFilters = {}): Promise<TransactionPage> {
    const params = new URLSearchParams();

    for (const [key, value] of [
        ['account_id', filters.accountId],
        ['bank_id', filters.bankId],
        ['tag_id', filters.tagId],
        ['counterparty', filters.counterparty],
        ['classification', filters.classification],
        ['category_code', filters.categoryCode],
        ['direction', filters.direction],
        ['currency_code', filters.currencyCode],
        ['amount_min_minor', filters.amountMinMinor === undefined ? undefined : String(filters.amountMinMinor)],
        ['amount_max_minor', filters.amountMaxMinor === undefined ? undefined : String(filters.amountMaxMinor)],
        ['from', filters.from],
        ['to', filters.to],
        ['page', filters.page === undefined ? undefined : String(filters.page)],
        ['per_page', filters.perPage === undefined ? undefined : String(filters.perPage)],
    ] as const) {
        if (value !== undefined && value !== '') {
            params.set(key, value);
        }
    }

    const query = params.toString();

    return parseTransactions(
        JSON.parse(
            await apiRequest(
                `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions${query === '' ? '' : `?${query}`}`,
            ),
        ),
    );
}

export interface RecordTransactionRequest {
    account_id: string;
    /** Signed minor units — negative is money out. */
    amount_minor: number;
    currency_code: string;
    booked_at: string;
    description: string;
    counterparty?: string;
    /** What it was, answered while typing. Optional — the worklist can answer it later. */
    category_code?: string;
    /** ISO 3166-1 alpha-2. Omitted means Romania. */
    country_code?: string;
    /** Where it happened — a label, never a second account. */
    bank_id?: string;
    /** Tag names; one that does not exist yet is created. */
    tags?: string[];
}

export async function recordTransaction(subjectId: string, body: RecordTransactionRequest): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions`, {
        method: 'POST',
        body: { ...body },
    });
}

/** What {@link moveMoney} sends: out of an investments account, into another of the taxpayer's. */
export interface MoveMoneyRequest {
    fromAccountId: string;
    toAccountId: string;
    /** Positive minor units — the direction is out of `fromAccountId`. */
    amountMinor: number;
    /** `YYYY-MM-DD`, today or before. */
    bookedAt: string;
    /** The payouts the money came in by, shown as moved once it is. */
    transactionIds: string[];
}

/**
 * `POST wallet/transactions/moves` — money taken out of an investments account into another of the
 * taxpayer's: two rows, each naming the other. Refused with `MOVE_EXCEEDS_BALANCE` when the account does
 * not hold that much from that day on.
 */
export async function moveMoney(subjectId: string, move: MoveMoneyRequest): Promise<void> {
    await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/transactions/moves`, {
        method: 'POST',
        body: {
            from_account_id: move.fromAccountId,
            to_account_id: move.toAccountId,
            amount_minor: move.amountMinor,
            booked_at: move.bookedAt,
            transaction_ids: move.transactionIds,
        },
    });
}

/**
 * `GET wallet/counterparties/suggestions?q=` — names already used that hold what is typed: a shortlist
 * the server cuts, the name typed already left out.
 */
export async function suggestCounterparties(subjectId: string, typed: string): Promise<string[]> {
    const query = new URLSearchParams({ q: typed });
    const body: unknown = JSON.parse(
        await apiRequest(
            `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/counterparties/suggestions?${query.toString()}`,
        ),
    );
    const names = typeof body === 'object' && body !== null ? (body as { names?: unknown }).names : null;

    return Array.isArray(names) ? names.filter((name): name is string => typeof name === 'string') : [];
}

/** `GET .../wallet/deposits/term` — the maturity and days a term makes of a start, for the form. */
export async function previewDepositTerm(
    subjectId: string,
    startsAt: string,
    termMonths: number,
): Promise<DepositTermPreview> {
    const query = new URLSearchParams({ starts_at: startsAt, term_months: String(termMonths) });

    return parseDepositTermPreview(
        JSON.parse(
            await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/wallet/deposits/term?${query.toString()}`),
        ),
    );
}
