<?php

declare(strict_types=1);

/**
 * Importing a bank's own statement into transactions.
 *
 * Every value here is an engineering limit or a service address — none is fiscal, so none needs a
 * source section. They are configuration rather than constants because the right ceiling depends on
 * the installation: a person importing five years of history needs a different row limit from one
 * importing last month, and neither should need a deployment to change it.
 *
 * See `docs/handoff/045-statement-import.md` for the design these values serve.
 */

return [

    /*
     * The reader. Statement files are parsed in the processing plane, next to the PDF text
     * extraction, for three reasons: the bytes are untrusted, that container holds no database
     * credentials, and the PHP image has no `zip` extension for `.xlsx` (`docker/php/Dockerfile`).
     */
    'parser' => [
        // The address and token are `services.processing`. Generous next to a document read: a
        // workbook with thousands of rows is slow to open, and this runs in a queue job rather than
        // in front of a person waiting on a request.
        'timeout_seconds' => (int) env('STATEMENT_PARSE_TIMEOUT_SECONDS', 120),

        /*
         * The pauses before each retry when the reader cannot be reached, in seconds — one entry per
         * retry, so the list's length is how many there are.
         *
         * Growing, because a reader that is down for a restart is back in seconds and one that is
         * down for longer will not be helped by being asked every second. These are counted apart
         * from the antivirus wait (`scan_wait`), so a slow scan cannot use up the reader's retries.
         * When the last one fails, the import is marked failed with READER_UNAVAILABLE.
         */
        'retry_seconds' => array_values(array_map(
            'intval',
            array_filter(explode(',', (string) env('STATEMENT_PARSE_RETRY_SECONDS', '10,30,60,120,300')), 'is_numeric'),
        )),
    ],

    /*
     * The optional payee-cleaning pre-step. Before the suggestions model is asked anything, a person
     * may run the statement's counterparty names through the processing plane's rule engine, which
     * canonicalises merchants and unifies person spellings so the model — and the ledger — see tidy
     * names. The address and token are `services.processing`; only names are sent.
     */
    'payees' => [
        'timeout_seconds' => (int) env('STATEMENT_PAYEE_CLEAN_TIMEOUT_SECONDS', 60),
    ],

    /*
     * How long a freshly uploaded statement is waited on while the antivirus scans it.
     *
     * The job checks, and if the file is still in quarantine puts itself back for
     * `seconds_between_checks`, up to `checks` times — about five minutes by default. Long enough for
     * ClamAV reloading its signatures; past that, a scan is stuck rather than slow, and the import
     * fails honestly instead of waiting forever.
     */
    'scan_wait' => [
        'seconds_between_checks' => (int) env('STATEMENT_IMPORT_SCAN_WAIT_SECONDS', 15),
        'checks' => (int) env('STATEMENT_IMPORT_SCAN_WAIT_CHECKS', 20),
    ],

    /*
     * What a statement may be.
     *
     * The list is checked at upload, so a format that is turned off here is refused before anything
     * reads it. MT940 and CAMT.053 are deliberately absent: they are exact formats that need no
     * column matching at all, and they belong to their own reader rather than to this one.
     */
    'formats' => ['CSV', 'XLSX', 'XLS', 'PDF'],

    /*
     * Which fields of the form may name more than one place to look.
     *
     * A field is normally one answer — the date is in column 0 — but two of them are not, because a
     * statement is not written by one machine: a card payment names its payee in a column and a
     * transfer names it on a detail line, and a reference column is sometimes the payee's name
     * again. Those fields take an ordered chain of places, tried until one has a value.
     *
     * Named here rather than decided in the screen, so the validator, the form and the mapping
     * screen cannot disagree about it — and so a statement shape nobody has met yet costs a line
     * here rather than a release. Anything not named takes exactly one place.
     */
    'multi_source_fields' => ['counterparty', 'reference', 'description'],

    /*
     * How many places one such field may name.
     *
     * A ceiling rather than a preference: a form is a description of how a statement is written, and
     * a person naming a fourth place is no longer describing one. Read by the validator that refuses
     * a longer chain and by the screen, which stops offering another and says "3 of 3" instead — so
     * the two agree, and neither the button nor the menu lets a person past it.
     */
    'max_source_places' => 3,

    'limits' => [
        /*
         * The largest file the upload accepts, checked before a byte is stored.
         *
         * The reader has ceilings of its own — rows, pages, bytes — and they are the ones that
         * decide whether a file can be read (`STATEMENT_PARSE_*`, set on the python-api container).
         * This one exists earlier in the story: it stops an upload that could never be read from
         * being scanned, encrypted and stored first.
         */
        'max_file_bytes' => (int) env('STATEMENT_IMPORT_MAX_FILE_BYTES', 10_485_760),
        // Rows shown while a person confirms which column is which.
        'preview_rows' => (int) env('STATEMENT_IMPORT_PREVIEW_ROWS', 20),
        /*
         * Transactions rebuilt from those rows and shown as the form is filled in.
         *
         * Two or three is the useful number: enough to see a detail line folded into the line above
         * and the two directions read differently, few enough to take in at a glance.
         */
        'preview_transactions' => (int) env('STATEMENT_IMPORT_PREVIEW_TRANSACTIONS', 3),
        /*
         * How much of the file a mapping has to actually read before it can be used.
         *
         * A mapping that parses four rows in five is not a mapping, it is a guess that happens to
         * fit the top of the file — and the rows it cannot read would arrive as transactions with no
         * date or no amount. Refused, with the count shown, so the person fixes the column rather
         * than importing a fifth of a statement.
         */
        'parse_threshold' => (float) env('STATEMENT_IMPORT_PARSE_THRESHOLD', 0.95),
        // Rows saved per database transaction by the commit job.
        'commit_chunk' => (int) env('STATEMENT_IMPORT_COMMIT_CHUNK', 500),
        'max_tags_per_row' => (int) env('STATEMENT_IMPORT_MAX_TAGS_PER_ROW', 3),
    ],

    /*
     * The commit job that writes a reviewed statement into the ledger (`WriteStatementRows`).
     *
     * Each row is sealed field by field and blind-indexed for search, so a large statement takes far
     * longer than the sixty seconds the default queue's worker allows — it was stopped part-way. It
     * runs on its own queue with a timeout to match. This one value is read in three places that must
     * agree: the job's own `$timeout`, the Horizon supervisor watching the queue, and the queue
     * connection's `retry_after`, which is set a minute above it so a slow write is never handed to a
     * second worker — which would write a transaction twice.
     */
    'commit' => [
        'queue' => env('STATEMENT_IMPORT_COMMIT_QUEUE', 'statement-import'),
        'timeout_seconds' => (int) env('STATEMENT_IMPORT_COMMIT_TIMEOUT_SECONDS', 1800),
    ],

    /*
     * How often a taxpayer's imports may ask the model again — for the form, or for the rows still
     * unanswered. Each ask is a round of calls to a provider that may bill for them, and nothing about
     * a person reading a review screen needs more than a few a minute.
     */
    'rate_limits' => [
        'model_per_subject' => [
            'max_attempts' => (int) env('STATEMENT_IMPORT_MODEL_RATE_LIMIT_MAX_ATTEMPTS', 10),
            'decay_seconds' => (int) env('STATEMENT_IMPORT_MODEL_RATE_LIMIT_DECAY_SECONDS', 60),
        ],
    ],

];
