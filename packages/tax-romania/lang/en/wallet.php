<?php

declare(strict_types=1);

// The wallet: accounts, transactions and the partners money moves between.
return [
    'counterparty_not_found' => 'One of the counterparties could not be found.',
    // The name of the money account a holding's payments arrive in, one per place held and currency.
    'holding_account' => ':place · :currency',
    'held_at' => ['TREASURY' => 'Treasury', 'BANK' => 'Bank', 'BROKER' => 'Broker', 'EXCHANGE' => 'Crypto exchange'],
    'source_missing' => 'The selected source does not exist.',
    // Moving money out of an investments account into another of the taxpayer's own.
    'move_from_investments' => 'Money is moved out of an investments account.',
    'move_currency' => 'That account keeps another currency.',
    'deposit_already_matured' => 'A deposit with this start and term has already matured.',
    'deposit_csv' => [
        'not_utf8' => 'The file is not UTF-8. Save it from the spreadsheet as "CSV UTF-8".',
        'empty' => 'The file has no deposits under its header line.',
        'too_many' => 'The file has more than :max deposits. Split it into smaller files.',
        'no_such_column' => 'The file has no column with this name.',
    ],
];
