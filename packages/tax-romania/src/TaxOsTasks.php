<?php

declare(strict_types=1);

namespace Kern\TaxRomania;

use Kern\Legislation\Legislatie\ImportableTypes;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskArgument;

/**
 * The background tasks TaxOS declares (`TaxRomaniaServiceProvider`): its own, and those of `kern/legislation`
 * and `kern/investments`, which are installed only as part of it. Each names its command and the config value
 * holding its timing; neither is ever read from a table or a form ({@see OperationTask}).
 */
final class TaxOsTasks
{
    /** @return list<OperationTask> */
    public static function all(): array
    {
        return [
            // BLUEPRINT.md §7.2 — the daily BNR reference rates.
            new OperationTask(key: 'fx.import_daily', command: 'kern:fx:import-daily', schedule: 'tax_romania.schedule.fx_import_daily'),
            // BLUEPRINT.md §7.3 — one year from the BNR yearly archive. Manual: it is a recovery action, and a
            // year of BNR's files does not finish on the sixty-second queue.
            new OperationTask(
                key: 'fx.backfill_year',
                command: 'kern:fx:backfill',
                arguments: static fn (): array => [
                    TaskArgument::integer('year', 'year', config()->integer('tax_romania.fx_backfill.min_year'), (int) date('Y')),
                ],
                long: true,
            ),
            // Rebuild `ext_source_sections` and the retrieval chunk index from already-stored bytes. Every law at once:
            // long, past the default queue's sixty seconds.
            new OperationTask(key: 'legislation.reindex', command: 'kern:legislation:reindex', long: true),
            // BLUEPRINT.md §9 — read one law and every consolidation it has had, dated and parsed. Named by its
            // type, number and year, never by an address: only `legislatie.just.ro` is ever asked. Started from
            // the legislation page, where the act is found first, so the Tasks tab does not list it.
            new OperationTask(
                key: 'legislation.ingest',
                command: 'kern:legislation:sync',
                arguments: static fn (): array => [
                    TaskArgument::choice('act_type', 'type', app(ImportableTypes::class)->types()),
                    TaskArgument::integer('act_number', 'number', 1, 99_999),
                    TaskArgument::integer('act_year', 'year', config()->integer('legislation.form.min_year'), (int) date('Y')),
                    TaskArgument::date('from', '--from'),
                    // Where several acts share the type and number that year: the one a search result named.
                    TaskArgument::integer('portal_id', '--portal-id', 1, 99_999_999, required: false),
                ],
                listed: false,
                // The portal is asked for the act and the list of its consolidations, with pauses when it stalls.
                long: true,
            ),
            // New consolidations of every law already read. Weekly: the portal adds them as amendments pass. Long:
            // the portal is asked for each law's list in turn, which took past the default queue's sixty seconds —
            // the reading itself is queued, one job per consolidation, on the legislation queue.
            new OperationTask(key: 'legislation.sync', command: 'kern:legislation:sync', schedule: 'legislation.schedule.sync', long: true),
            // Settle deposits: post the interest that has accrued and return a matured deposit's money to the
            // account that funded it. Daily, because maturity is a date passing rather than an action.
            new OperationTask(key: 'deposit.post_interest', command: 'kern:wallet:post-deposit-interest', schedule: 'tax_romania.schedule.deposit_post_interest'),
            // The bank list a deposit's bank is chosen from: the ECB's institutions, GLEIF's BICs. Scheduled,
            // because both lists change without anyone here knowing — a merger, a new licence.
            new OperationTask(key: 'banks.import', command: 'kern:banks:import', schedule: 'tax_romania.schedule.banks_import'),
            // The banks that closed or merged before the first import, from the ECB's archived lists — one list a
            // month since 2017. Manual: run once after the first import, and again only to reach further back.
            new OperationTask(key: 'banks.backfill', command: 'kern:banks:backfill', long: true),
            // Ask a model what the counterparties nobody has answered are. Scheduled rather than done at import:
            // a name is answered once and reused every month afterwards, and nobody should wait for it.
            new OperationTask(key: 'counterparties.classify', command: 'kern:counterparties:classify', schedule: 'tax_romania.schedule.counterparties_classify'),
            // Close the SPV sessions whose browsers the worker has already thrown away, so no listing offers to
            // read an inbox it cannot reach.
            new OperationTask(key: 'spv.close_expired_sessions', command: 'kern:spv:close-expired-sessions', schedule: 'tax_romania.schedule.spv_close_expired_sessions'),
            // Deposits nearing maturity and holdings nearing a coupon or a repayment, once per distance in
            // `wallet.deposit.reminder_days`. After the interest task, so "it matures today" is still said.
            new OperationTask(key: 'wallet.maturity_reminders', command: 'kern:wallet:remind-maturities', schedule: 'tax_romania.schedule.wallet_maturity_reminders'),
            // Every law watch that is due: each new act a watched search finds is read as a law. Each watch runs
            // on its own clock, so a run with none due does nothing. Long: a due watch searches the portal for
            // minutes, past the default queue's sixty seconds, which ended it part-way.
            new OperationTask(key: 'legislation.watch', command: 'kern:legislation:watch', schedule: 'legislation.schedule.watch', long: true),
            // Credit holdings the coupons, dividends and repayments their instruments have paid (ADR 0025 §9).
            new OperationTask(key: 'holdings.post_payouts', command: 'kern:wallet:post-holding-payouts', schedule: 'tax_romania.schedule.holdings_post_payouts'),
            // The Ministry of Finance's subscription lists, and any order a law never read for its issues
            // (ADR 0025 §5); the orders themselves arrive through the law watches.
            new OperationTask(key: 'investments.import_government_bonds', command: 'kern:investments:import-government-bonds', schedule: 'investments.schedule.import_government_bonds'),
            // BVB's shares, bonds, dividends and the day's prices.
            new OperationTask(key: 'investments.import_bvb', command: 'kern:investments:import-bvb', schedule: 'investments.schedule.import_bvb'),
            // The coins CoinGecko lists by market value, daily; every known coin's price, hourly. Long: a keyless
            // run spaces its calls to stay within CoinGecko's budget, past the default queue's sixty seconds.
            new OperationTask(key: 'investments.import_coingecko_listing', command: 'kern:investments:import-coingecko-listing', schedule: 'investments.schedule.import_coingecko_listing', long: true),
            new OperationTask(key: 'investments.import_coingecko_prices', command: 'kern:investments:import-coingecko-prices', schedule: 'investments.schedule.import_coingecko_prices', long: true),
            // The browsers' User-Agents the Browser card offers. Weekly, the day after the list is published.
            new OperationTask(key: 'sources.user_agents', command: 'kern:sources:user-agents', schedule: 'legislation.schedule.user_agents'),
        ];
    }
}
