<?php

declare(strict_types=1);

namespace Kern\Companies;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

/**
 * Whether the module is switched on in this installation (ADR 0033 §3). The operator sets it at the server —
 * `make companies` and `make companies-off` write COMPANIES_ENABLED — and never the web application.
 *
 * Off, the package loads no migration, registers no import command, schedules nothing and declares no
 * permission: the installation behaves as though only its data were kept. Read at boot, so it is strict there:
 * a missing or malformed value stops the boot by name rather than quietly meaning either state.
 */
final readonly class CompaniesModule
{
    public const string CONFIG_KEY = 'companies.enabled';

    /** The permissions the module declares, granted through SUPER_ADMIN's `*` and to no other role. */
    public const string PERMISSION_VIEW = 'companies.view';

    public const string PERMISSION_MANAGE = 'companies.manage';

    public function __construct(public bool $enabled)
    {
    }

    public static function read(ConfigRepository $config): self
    {
        $value = $config->get(self::CONFIG_KEY);

        if (! is_bool($value)) {
            throw new InvalidArgumentException('COMPANIES_ENABLED must be true or false.');
        }

        return new self($value);
    }
}
