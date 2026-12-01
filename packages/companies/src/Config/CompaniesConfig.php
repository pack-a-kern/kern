<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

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
    ) {}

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

    private static function intInRange(ConfigRepository $config, string $key, string $var, int $min, int $max): int
    {
        $value = $config->get($key);

        if (! is_numeric($value) || (int) $value != $value) {
            throw new InvalidArgumentException("{$var} must be a whole number.");
        }

        $int = (int) $value;

        if ($int < $min || $int > $max) {
            throw new InvalidArgumentException("{$var} must be between {$min} and {$max}.");
        }

        return $int;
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
}
