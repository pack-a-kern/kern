<?php

declare(strict_types=1);

/*
 * Statement layouts this installation recognises, and how each is read.
 *
 * A bank whose PDF is laid out like a printed page — no grid, columns held apart by position, each
 * payment a line with its details under it — cannot be read as a table, and a model asked to convert
 * one drops lines. A layout here describes such a file instead: the reader finds it by its header
 * line, reads it by where the words sit, and checks every running balance. The form then comes from
 * here as well, so nothing is guessed and nothing leaves the installation.
 *
 * Data, not code: a bank that changes its PDF, or a second bank, is an edit to this file. Each entry:
 *
 *  - `bank`     — the BIC of the bank in the banks list (`ext_banks`) that issues it.
 *  - `reading`  — what the processing service looks for (`apps/processing/.../layout.py`): where the
 *                 first page's masthead ends (it must name `bank`, by BIC or IBAN, for the file to be
 *                 this layout) and the column the holder's name sits left of, the header
 *                 line's phrases, the title a section's currency is printed in, the lines that end a
 *                 table, the lines that open a section with its own balance, and the columns the
 *                 balance is checked from. The currency becomes a column of its own, after the header's.
 *  - `form`     — the statement form (`StatementForm`) the rows are read with, as a person would
 *                 confirm it on the mapping screen. Column indexes count the header's phrases, then
 *                 the currency column.
 *  - `own_money`— lines whose description starts so are the taxpayer's own money moving, not income
 *                 or spending: imported under `category` while the screen's box is ticked, left out
 *                 when it is not.
 *
 * Checked when read (`StatementLayouts`); a malformed entry stops the import that needs it, loudly.
 */

return [

    'revolut' => [
        'bank' => 'REVOROBB',

        'reading' => [
            // The masthead — the bank's block atop the first page — ends where the summary begins.
            'masthead_ends' => ['Balance summary'],
            // The holder's name is printed beside their account, left of the IBAN.
            'holder_left_of' => 'IBAN',
            'header' => ['Date', 'Description', 'Money out', 'Money in', 'Balance'],
            'currency_title' => '{currency} Statement',
            'currency_column' => 'Currency',
            // Payments that were reversed are listed after the statement's own, and are not payments.
            'table_ends' => ['Reverted from'],
            // Each account of the statement — the current account, a savings one — runs its own balance.
            'sections' => ['Account transactions from'],
            'balance' => [
                'balance' => 'Balance',
                'debit' => 'Money out',
                'credit' => 'Money in',
                'decimal_separator' => '.',
                'thousands_separator' => ',',
            ],
        ],

        'form' => [
            'layout' => 'block',
            'date' => ['type' => 'index', 'value' => 0, 'format' => 'MONTH D, YYYY'],
            'currency' => ['type' => 'index', 'value' => 5],
            'amounts' => [
                'mode' => 'debit_credit',
                'debit' => ['type' => 'index', 'value' => 2],
                'credit' => ['type' => 'index', 'value' => 3],
                'decimal_separator' => '.',
                'thousands_separator' => ',',
            ],
            'description' => [['type' => 'index', 'value' => 1]],
            // Who was paid is the line under a payment, and who paid is the one under money in.
            'counterparty' => [
                'debit' => [['type' => 'label', 'value' => 'To']],
                'credit' => [['type' => 'label', 'value' => 'From']],
            ],
            // The bank's own id of each payment: what tells two equal payments on one day apart.
            'reference' => [
                'debit' => [['type' => 'label', 'value' => 'Transaction Id']],
                'credit' => [['type' => 'label', 'value' => 'Transaction Id']],
            ],
            // A card number is never read into the ledger.
            'identity_labels' => ['Card'],
            // `To: name, account` and `name, city`: the payee is the part before the last comma.
            'counterparty_ends_at' => ',',
            // The bank's own charges name no payee: the bank is it.
            'bank_lines' => ['Premium plan fee'],
        ],

        'own_money' => [
            // A top-up from the taxpayer's own card, and an exchange between their own currencies.
            'lines' => ['Apple Pay deposit', 'Exchanged to'],
            'category' => 'TRANSFER',
        ],
    ],

];
