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
 * It grows a section per concern as the package does — the sources, the schedule, the read endpoints —
 * each validated the same way.
 */
final readonly class CompaniesConfig
{
    public function __construct(
        public HttpConfig $http,
        public StorageConfig $storage,
        public ELicitatieConfig $elicitatie,
        public AnafConfig $anaf,
        public PortalConfig $portal,
        public SearchConfig $search,
        public ScheduleConfig $schedule,
        public ReferenceConfig $reference,
        public DataGovConfig $dataGov,
        public BulkSourceConfig $onrc,
        public BulkSourceConfig $siruta,
        public BulkSourceConfig $mfinante,
        public BulkSourceConfig $procurement,
        public EndpointsConfig $endpoints,
    ) {
    }

    public static function read(ConfigRepository $config): self
    {
        return new self(
            new HttpConfig(
                userAgent: self::string($config, 'companies.http.user_agent', 'COMPANIES_HTTP_USER_AGENT'),
                timeoutSeconds: self::intInRange($config, 'companies.http.timeout_seconds', 'COMPANIES_HTTP_TIMEOUT_SECONDS', 1, 600),
                allowedHosts: self::hostList($config, 'companies.http.allowed_hosts', 'COMPANIES_HTTP_ALLOWED_HOSTS'),
            ),
            new StorageConfig(
                disk: self::string($config, 'companies.storage.disk', 'COMPANIES_STORAGE_DISK'),
                prefix: self::string($config, 'companies.storage.prefix', 'COMPANIES_STORAGE_PREFIX'),
            ),
            new ELicitatieConfig(
                baseUrl: self::url($config, 'companies.elicitatie.base_url', 'COMPANIES_ELICITATIE_BASE_URL'),
                historicBaseUrl: self::url($config, 'companies.elicitatie.historic_base_url', 'COMPANIES_ELICITATIE_HISTORIC_BASE_URL'),
                pageSize: self::intInRange($config, 'companies.elicitatie.page_size', 'COMPANIES_ELICITATIE_PAGE_SIZE', 1, 2000),
                writeChunk: self::intInRange($config, 'companies.elicitatie.write_chunk', 'COMPANIES_ELICITATIE_WRITE_CHUNK', 1, 5000),
            ),
            new AnafConfig(
                tvaUrl: self::url($config, 'companies.anaf.tva_url', 'COMPANIES_ANAF_TVA_URL'),
                batchSize: self::intInRange($config, 'companies.anaf.batch_size', 'COMPANIES_ANAF_BATCH_SIZE', 1, 100),
                statusTtlDays: self::intInRange($config, 'companies.anaf.status_ttl_days', 'COMPANIES_ANAF_STATUS_TTL_DAYS', 1, 365),
            ),
            new PortalConfig(
                queryUrl: self::url($config, 'companies.portal.query_url', 'COMPANIES_PORTAL_QUERY_URL'),
                maxCases: self::intInRange($config, 'companies.portal.max_cases', 'COMPANIES_PORTAL_MAX_CASES', 1, 1000),
            ),
            new SearchConfig(
                maxResults: self::intInRange($config, 'companies.search.max_results', 'COMPANIES_SEARCH_MAX_RESULTS', 1, 200),
                profileContracts: self::intInRange($config, 'companies.search.profile_contracts', 'COMPANIES_SEARCH_PROFILE_CONTRACTS', 1, 100),
            ),
            new ScheduleConfig(
                enabled: self::bool($config, 'companies.schedule.enabled', 'COMPANIES_SCHEDULE_ENABLED'),
                time: self::time($config, 'companies.schedule.time', 'COMPANIES_SCHEDULE_TIME'),
                sources: self::sourceList($config, 'companies.schedule.sources', 'COMPANIES_SCHEDULE_SOURCES'),
            ),
            new ReferenceConfig(
                loadChunk: self::intInRange($config, 'companies.reference.load_chunk', 'COMPANIES_REFERENCE_LOAD_CHUNK', 1, 10000),
            ),
            new DataGovConfig(
                ckanBaseUrl: self::url($config, 'companies.datagov.ckan_base_url', 'COMPANIES_DATAGOV_CKAN_BASE_URL'),
                searchRows: self::intInRange($config, 'companies.datagov.search_rows', 'COMPANIES_DATAGOV_SEARCH_ROWS', 1, 100),
                writeChunk: self::intInRange($config, 'companies.datagov.write_chunk', 'COMPANIES_DATAGOV_WRITE_CHUNK', 1, 10000),
            ),
            self::bulkSource($config, 'companies.onrc', 'COMPANIES_ONRC'),
            self::bulkSource($config, 'companies.siruta', 'COMPANIES_SIRUTA'),
            self::bulkSource($config, 'companies.mfinante', 'COMPANIES_MFINANTE'),
            self::bulkSource($config, 'companies.procurement', 'COMPANIES_PROCUREMENT'),
            new EndpointsConfig(
                enabled: self::bool($config, 'companies.endpoints.enabled', 'COMPANIES_ENDPOINTS_ENABLED'),
                prefix: self::string($config, 'companies.endpoints.prefix', 'COMPANIES_ENDPOINTS_PREFIX'),
                middleware: self::pipeList($config, 'companies.endpoints.middleware', 'COMPANIES_ENDPOINTS_MIDDLEWARE'),
            ),
        );
    }

    private static function bulkSource(ConfigRepository $config, string $key, string $var): BulkSourceConfig
    {
        $nomenclature = $config->get("{$key}.nomenclature_query");

        return new BulkSourceConfig(
            datasetQuery: self::string($config, "{$key}.dataset_query", "{$var}_DATASET_QUERY"),
            formatPreference: self::formatList($config, "{$key}.format_preference", "{$var}_FORMAT_PREFERENCE"),
            delimiter: self::delimiter($config, "{$key}.delimiter", "{$var}_DELIMITER"),
            nomenclatureQuery: is_string($nomenclature) && trim($nomenclature) !== '' ? $nomenclature : null,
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

    private static function url(ConfigRepository $config, string $key, string $var): string
    {
        $value = self::string($config, $key, $var);

        if (! is_string(parse_url($value, PHP_URL_HOST))) {
            throw new InvalidArgumentException("{$var} must be a URL with a host.");
        }

        return $value;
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
     * A comma-separated host list, lower-cased and de-duplicated, at least one host.
     *
     * @return list<string>
     */
    private static function hostList(ConfigRepository $config, string $key, string $var): array
    {
        $raw = $config->get($key);

        if (! is_string($raw) || trim($raw) === '') {
            throw new InvalidArgumentException("{$var} must name at least one host.");
        }

        $hosts = array_values(array_unique(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', $raw),
        ), static fn (string $host): bool => $host !== '')));

        if ($hosts === []) {
            throw new InvalidArgumentException("{$var} must name at least one host.");
        }

        return $hosts;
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

    /**
     * A pipe-separated list of strings, trimmed, empties dropped; an empty list is allowed (the middleware
     * stack may legitimately be none). The separator is a pipe, not a comma, because a middleware string
     * carries its own commas — `throttle:60,1`.
     *
     * @return list<string>
     */
    private static function pipeList(ConfigRepository $config, string $key, string $var): array
    {
        $raw = $config->get($key);

        if (! is_string($raw)) {
            throw new InvalidArgumentException("{$var} must be a pipe-separated list.");
        }

        return array_values(array_filter(array_map(
            static fn (string $item): string => trim($item),
            explode('|', $raw),
        ), static fn (string $item): bool => $item !== ''));
    }

    private static function delimiter(ConfigRepository $config, string $key, string $var): string
    {
        $value = self::string($config, $key, $var);

        if (strlen($value) !== 1) {
            throw new InvalidArgumentException("{$var} must be a single-character delimiter.");
        }

        return $value;
    }
}
