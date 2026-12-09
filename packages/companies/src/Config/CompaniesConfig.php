<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Kern\Companies\Enums\SourceName;

/**
 * The package's configuration, read from the environment once and validated, so a value missing or out of
 * range fails here by name rather than deep in a run (ADR 0017: no default lives in code). The provider
 * binds this as a singleton; everything else is handed the validated object.
 *
 * It grows a section per concern as the package does — the sources, the schedule, the searches — each
 * validated the same way.
 */
final readonly class CompaniesConfig
{
    public function __construct(
        public HttpConfig $http,
        public StorageConfig $storage,
        public AnafConfig $anaf,
        public PortalConfig $portal,
        public SearchConfig $search,
        public StatusConfig $status,
        public ApiConfig $api,
        public ScheduleConfig $schedule,
        public DataGovConfig $dataGov,
        public BulkSourceConfig $onrc,
        public BulkSourceConfig $siruta,
        public GeoNamesConfig $geoNames,
        public BulkSourceConfig $mfinante,
        public BulkSourceConfig $procurement,
        public ProcurementChecksConfig $procurementChecks,
        public ElicitatieConfig $elicitatie,
        public BulkSourceConfig $payers,
        /** @var list<FinancialFile> the kinds of filer read from each year's accounts, the first choosing the year */
        public array $financialFiles,
    ) {
    }

    public static function read(ConfigRepository $config): self
    {
        return new self(
            new HttpConfig(
                userAgent: self::string($config, 'companies.http.user_agent', 'COMPANIES_HTTP_USER_AGENT'),
                timeoutSeconds: self::intInRange($config, 'companies.http.timeout_seconds', 'COMPANIES_HTTP_TIMEOUT_SECONDS', 1, 600),
                downloadTimeoutSeconds: self::intInRange($config, 'companies.http.download_timeout_seconds', 'COMPANIES_HTTP_DOWNLOAD_TIMEOUT_SECONDS', 1, 7200),
                maxRedirects: self::intInRange($config, 'companies.http.max_redirects', 'COMPANIES_HTTP_MAX_REDIRECTS', 0, 10),
                maxDownloadBytes: self::intInRange($config, 'companies.http.max_download_bytes', 'COMPANIES_HTTP_MAX_DOWNLOAD_BYTES', 1, PHP_INT_MAX),
                allowedHosts: self::hostList($config, 'companies.http.allowed_hosts', 'COMPANIES_HTTP_ALLOWED_HOSTS'),
            ),
            new StorageConfig(
                disk: self::string($config, 'companies.storage.disk', 'COMPANIES_STORAGE_DISK'),
                prefix: self::dedicatedPath($config, 'companies.storage.prefix', 'COMPANIES_STORAGE_PREFIX', absolute: false),
                downloadDir: self::dedicatedPath($config, 'companies.storage.download_dir', 'COMPANIES_STORAGE_DOWNLOAD_DIR', absolute: true),
                downloadOrphanHours: self::intInRange($config, 'companies.storage.download_orphan_hours', 'COMPANIES_STORAGE_DOWNLOAD_ORPHAN_HOURS', 1, 720),
                keepCopies: self::intInRange($config, 'companies.storage.keep_copies', 'COMPANIES_STORAGE_KEEP_COPIES', 1, 50),
            ),
            new AnafConfig(
                tvaUrl: self::url($config, 'companies.anaf.tva_url', 'COMPANIES_ANAF_TVA_URL'),
                batchSize: self::positiveInt($config, 'companies.anaf.batch_size', 'COMPANIES_ANAF_BATCH_SIZE', 100),
                statusTtlDays: self::intInRange($config, 'companies.anaf.status_ttl_days', 'COMPANIES_ANAF_STATUS_TTL_DAYS', 1, 365),
                refreshPerRun: self::intInRange($config, 'companies.anaf.refresh_per_run', 'COMPANIES_ANAF_REFRESH_PER_RUN', 1, 100000),
                requestIntervalSeconds: self::intInRange($config, 'companies.anaf.request_interval_seconds', 'COMPANIES_ANAF_REQUEST_INTERVAL_SECONDS', 1, 60),
                live: self::bool($config, 'companies.anaf.live', 'COMPANIES_ANAF_LIVE'),
                liveWaitSeconds: self::intInRange($config, 'companies.anaf.live_wait_seconds', 'COMPANIES_ANAF_LIVE_WAIT_SECONDS', 0, 30),
            ),
            new PortalConfig(
                queryUrl: self::url($config, 'companies.portal.query_url', 'COMPANIES_PORTAL_QUERY_URL'),
                maxCases: self::intInRange($config, 'companies.portal.max_cases', 'COMPANIES_PORTAL_MAX_CASES', 1, 1000),
                refreshHours: self::intInRange($config, 'companies.portal.refresh_hours', 'COMPANIES_PORTAL_REFRESH_HOURS', 1, 720),
                lookupsPerMinute: self::intInRange($config, 'companies.portal.lookups_per_minute', 'COMPANIES_PORTAL_LOOKUPS_PER_MINUTE', 1, 600),
            ),
            new SearchConfig(
                maxResults: self::intInRange($config, 'companies.search.max_results', 'COMPANIES_SEARCH_MAX_RESULTS', 1, 200),
                minTermLength: self::intInRange($config, 'companies.search.min_term_length', 'COMPANIES_SEARCH_MIN_TERM_LENGTH', 1, 20),
                profileContracts: self::intInRange($config, 'companies.search.profile_contracts', 'COMPANIES_SEARCH_PROFILE_CONTRACTS', 1, 100),
            ),
            new StatusConfig(
                recentRuns: self::intInRange($config, 'companies.status.recent_runs', 'COMPANIES_STATUS_RECENT_RUNS', 1, 50),
                filesPerPage: self::intInRange($config, 'companies.status.files_per_page', 'COMPANIES_STATUS_FILES_PER_PAGE', 1, 100),
            ),
            new ApiConfig(
                failedKeysPerMinute: self::intInRange($config, 'companies.api.failed_keys_per_minute', 'COMPANIES_API_FAILED_KEYS_PER_MINUTE', 1, 10000),
            ),
            new ScheduleConfig(
                enabled: self::bool($config, 'companies.schedule.enabled', 'COMPANIES_SCHEDULE_ENABLED'),
                time: self::time($config, 'companies.schedule.time', 'COMPANIES_SCHEDULE_TIME'),
                sources: self::sourceList($config, 'companies.schedule.sources', 'COMPANIES_SCHEDULE_SOURCES'),
            ),
            new DataGovConfig(
                ckanBaseUrl: self::url($config, 'companies.datagov.ckan_base_url', 'COMPANIES_DATAGOV_CKAN_BASE_URL'),
                searchRows: self::intInRange($config, 'companies.datagov.search_rows', 'COMPANIES_DATAGOV_SEARCH_ROWS', 1, 100),
                writeChunk: self::positiveInt($config, 'companies.datagov.write_chunk', 'COMPANIES_DATAGOV_WRITE_CHUNK', 100000),
                snapshotMaxRemovedPercent: self::intInRange($config, 'companies.datagov.snapshot_max_removed_percent', 'COMPANIES_DATAGOV_SNAPSHOT_MAX_REMOVED_PERCENT', 0, 100),
            ),
            self::bulkSource($config, 'companies.onrc', 'COMPANIES_ONRC'),
            self::bulkSource($config, 'companies.siruta', 'COMPANIES_SIRUTA'),
            new GeoNamesConfig(
                countryFileUrl: self::url($config, 'companies.geonames.country_file_url', 'COMPANIES_GEONAMES_COUNTRY_FILE_URL'),
                minLocatedPercent: self::intInRange($config, 'companies.geonames.min_located_percent', 'COMPANIES_GEONAMES_MIN_LOCATED_PERCENT', 0, 100),
            ),
            self::bulkSource($config, 'companies.mfinante', 'COMPANIES_MFINANTE'),
            self::bulkSource($config, 'companies.procurement', 'COMPANIES_PROCUREMENT'),
            new ProcurementChecksConfig(
                suspectAboveLei: self::intInRange($config, 'companies.procurement.suspect_above_lei', 'COMPANIES_PROCUREMENT_SUSPECT_ABOVE_LEI', 1, 1_000_000_000_000),
                correctionDays: self::intInRange($config, 'companies.procurement.correction_days', 'COMPANIES_PROCUREMENT_CORRECTION_DAYS', 1, 365),
            ),
            new ElicitatieConfig(
                baseUrl: rtrim(self::url($config, 'companies.elicitatie.base_url', 'COMPANIES_ELICITATIE_BASE_URL'), '/'),
                userAgent: self::string($config, 'companies.elicitatie.user_agent', 'COMPANIES_ELICITATIE_USER_AGENT'),
                referer: self::url($config, 'companies.elicitatie.referer', 'COMPANIES_ELICITATIE_REFERER'),
                requestIntervalSeconds: self::intInRange($config, 'companies.elicitatie.request_interval_seconds', 'COMPANIES_ELICITATIE_REQUEST_INTERVAL_SECONDS', 1, 60),
                live: self::bool($config, 'companies.elicitatie.live', 'COMPANIES_ELICITATIE_LIVE'),
                liveWaitSeconds: self::intInRange($config, 'companies.elicitatie.live_wait_seconds', 'COMPANIES_ELICITATIE_LIVE_WAIT_SECONDS', 0, 30),
                refreshHours: self::intInRange($config, 'companies.elicitatie.refresh_hours', 'COMPANIES_ELICITATIE_REFRESH_HOURS', 1, 24 * 365),
                notFoundRetryDays: self::dayList($config, 'companies.elicitatie.not_found_retry_days', 'COMPANIES_ELICITATIE_NOT_FOUND_RETRY_DAYS'),
                pauseMinutes: self::intInRange($config, 'companies.elicitatie.pause_minutes', 'COMPANIES_ELICITATIE_PAUSE_MINUTES', 1, 7 * 24 * 60),
                maxFailures: self::intInRange($config, 'companies.elicitatie.max_failures', 'COMPANIES_ELICITATIE_MAX_FAILURES', 1, 50),
                perRun: self::intInRange($config, 'companies.elicitatie.per_run', 'COMPANIES_ELICITATIE_PER_RUN', 1, 10000),
            ),
            self::bulkSource($config, 'companies.payers', 'COMPANIES_PAYERS'),
            self::financialFiles($config, 'companies.mfinante.files', 'COMPANIES_MFINANTE_FILES'),
        );
    }

    /**
     * The Ministry of Finance files to read, as comma-separated `data:dictionary` name pairs
     * (`web_uu_an:web_uu_an,web_ir_an:web_ir_`). At least one; each half non-empty and plain — letters,
     * digits and `_` — since it is matched inside a file name.
     *
     * @return list<FinancialFile>
     */
    private static function financialFiles(ConfigRepository $config, string $key, string $var): array
    {
        $files = [];

        foreach (explode(',', self::string($config, $key, $var)) as $pair) {
            if (trim($pair) === '') {
                continue;
            }

            $parts = array_map(static fn (string $part): string => strtolower(trim($part)), explode(':', $pair));

            if (count($parts) !== 2 || preg_match('/^[a-z0-9_]+$/', $parts[0]) !== 1 || preg_match('/^[a-z0-9_]+$/', $parts[1]) !== 1) {
                throw new InvalidArgumentException("{$var} must be comma-separated data:dictionary name pairs (letters, digits, _); got '" . trim($pair) . "'.");
            }

            $files[$parts[0]] = new FinancialFile($parts[0], $parts[1]);
        }

        if ($files === []) {
            throw new InvalidArgumentException("{$var} must name at least one data:dictionary pair.");
        }

        return array_values($files);
    }

    private static function bulkSource(ConfigRepository $config, string $key, string $var): BulkSourceConfig
    {
        $nomenclature = $config->get("{$key}.nomenclature_query");

        return new BulkSourceConfig(
            datasetQuery: self::string($config, "{$key}.dataset_query", "{$var}_DATASET_QUERY"),
            formatPreference: self::formatList($config, "{$key}.format_preference", "{$var}_FORMAT_PREFERENCE"),
            delimiter: self::delimiter($config, "{$key}.delimiter", "{$var}_DELIMITER"),
            publishers: self::nameList($config, "{$key}.publishers", "{$var}_PUBLISHERS", 'publisher'),
            nomenclatureQuery: is_string($nomenclature) && trim($nomenclature) !== '' ? $nomenclature : null,
            writeChunk: $config->get("{$key}.write_chunk") === null ? null : self::positiveInt($config, "{$key}.write_chunk", "{$var}_WRITE_CHUNK", 100000),
        );
    }

    private static function string(ConfigRepository $config, string $key, string $var): string
    {
        $value = $config->get($key);

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$var} must be a non-empty string.");
        }

        return $value;
    }

    /**
     * A place that is the module's own, since `companies:purge` deletes all of it: no `.` or `..` step, not the
     * root, and — when absolute, where allowed — at least two folders deep, so never `/tmp` or `/var` itself.
     * A relative one sits under the storage directory (or disk) and needs only a name of its own.
     */
    private static function dedicatedPath(ConfigRepository $config, string $key, string $var, bool $absolute): string
    {
        $value = self::string($config, $key, $var);
        $isAbsolute = str_starts_with($value, '/');
        $steps = array_values(array_filter(explode('/', trim($value, '/')), static fn (string $step): bool => $step !== ''));

        if ($steps === []
            || array_intersect($steps, ['.', '..']) !== []
            || ($isAbsolute && (! $absolute || count($steps) < 2))) {
            throw new InvalidArgumentException(
                "{$var} must name a folder of the module's own"
                . ($absolute ? ' (relative, or absolute and at least two folders deep)' : ' (relative)')
                . ', without "." or "..": companies:purge deletes everything in it.',
            );
        }

        return $value;
    }

    private static function url(ConfigRepository $config, string $key, string $var): string
    {
        $value = self::string($config, $key, $var);

        if (! is_string(parse_url($value, PHP_URL_HOST))) {
            throw new InvalidArgumentException("{$var} must be a URL with a host.");
        }

        return $value;
    }

    /**
     * A count — at least one — no larger than `$max`.
     *
     * @return positive-int
     */
    private static function positiveInt(ConfigRepository $config, string $key, string $var, int $max): int
    {
        return max(1, self::intInRange($config, $key, $var, 1, $max));
    }

    private static function intInRange(ConfigRepository $config, string $key, string $var, int $min, int $max): int
    {
        $value = $config->get($key);

        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $int = (int) trim($value);
        } else {
            throw new InvalidArgumentException("{$var} must be a whole number.");
        }

        if ($int < $min || $int > $max) {
            throw new InvalidArgumentException("{$var} must be between {$min} and {$max}.");
        }

        return $int;
    }

    private static function bool(ConfigRepository $config, string $key, string $var): bool
    {
        $value = $config->get($key);

        if (is_bool($value)) {
            return $value;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($parsed === null) {
            throw new InvalidArgumentException("{$var} must be a boolean (true or false).");
        }

        return $parsed;
    }

    private static function time(ConfigRepository $config, string $key, string $var): string
    {
        $value = self::string($config, $key, $var);

        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw new InvalidArgumentException("{$var} must be a time of day as HH:MM (24-hour).");
        }

        return $value;
    }

    /**
     * A comma-separated list of source names, each a {@see SourceName}; empty is allowed (nothing scheduled).
     *
     * @return list<SourceName>
     */
    private static function sourceList(ConfigRepository $config, string $key, string $var): array
    {
        $raw = $config->get($key);

        if (! is_string($raw)) {
            throw new InvalidArgumentException("{$var} must be a comma-separated list of source names.");
        }

        $sources = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);

            if ($token === '') {
                continue;
            }

            $source = SourceName::tryFrom($token);

            if ($source === null) {
                throw new InvalidArgumentException("{$var} names an unknown source: {$token}.");
            }

            $sources[$source->value] = $source;
        }

        return array_values($sources);
    }

    /**
     * A comma-separated list of day counts (`1,7,30`), each from 1 to 365, in the order given; none is allowed —
     * then what is not found is not asked again.
     *
     * @return list<positive-int>
     */
    private static function dayList(ConfigRepository $config, string $key, string $var): array
    {
        $value = $config->get($key);
        $text = is_int($value) ? (string) $value : (is_string($value) ? trim($value) : null);

        if ($text === null) {
            throw new InvalidArgumentException("{$var} must be a comma-separated list of days.");
        }

        $days = [];

        foreach ($text === '' ? [] : explode(',', $text) as $part) {
            $part = trim($part);

            if (preg_match('/^\d{1,3}$/', $part) !== 1 || (int) $part < 1 || (int) $part > 365) {
                throw new InvalidArgumentException("{$var} must list days from 1 to 365, comma-separated.");
            }

            $days[] = max(1, (int) $part);
        }

        return $days;
    }

    /**
     * A comma-separated host list, lower-cased and de-duplicated, at least one host.
     *
     * @return list<string>
     */
    private static function hostList(ConfigRepository $config, string $key, string $var): array
    {
        return self::nameList($config, $key, $var, 'host');
    }

    /**
     * A comma-separated list of names — hosts, catalogue organizations — lower-cased, trimmed, de-duplicated;
     * at least one required, since an empty list would allow nothing and fail every fetch further on.
     *
     * @return list<string>
     */
    private static function nameList(ConfigRepository $config, string $key, string $var, string $noun): array
    {
        $raw = $config->get($key);
        $names = is_string($raw) ? array_values(array_unique(array_filter(array_map(
            static fn (string $name): string => strtolower(trim($name)),
            explode(',', $raw),
        ), static fn (string $name): bool => $name !== ''))) : [];

        if ($names === []) {
            throw new InvalidArgumentException("{$var} must name at least one {$noun}.");
        }

        return $names;
    }

    /**
     * A comma-separated list of file formats to prefer, in order. Only the streamable formats are allowed —
     * a preference can never name the legacy binary `.xls`, so a run can never be led into loading one whole.
     *
     * @return list<string>
     */
    private static function formatList(ConfigRepository $config, string $key, string $var): array
    {
        $allowed = ['csv', 'txt', 'xlsx', 'ods'];
        $raw = self::string($config, $key, $var);

        $formats = [];
        foreach (explode(',', $raw) as $token) {
            $token = strtolower(trim($token));

            if ($token === '') {
                continue;
            }

            if (! in_array($token, $allowed, true)) {
                throw new InvalidArgumentException("{$var} may only list " . implode(', ', $allowed) . "; got '{$token}'.");
            }

            $formats[$token] = $token;
        }

        if ($formats === []) {
            throw new InvalidArgumentException("{$var} must name at least one format.");
        }

        return array_values($formats);
    }

    /** @return non-empty-string */
    private static function delimiter(ConfigRepository $config, string $key, string $var): string
    {
        $value = self::string($config, $key, $var);

        if (strlen($value) !== 1) {
            throw new InvalidArgumentException("{$var} must be a single-character delimiter.");
        }

        return $value;
    }
}
