<?php

declare(strict_types=1);

namespace Kern\Companies;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;

/**
 * Whether the module is switched on in this installation (ADR 0033 §3). The operator sets it at the server —
 * Never the web application: in Kern it follows `KERN_WORKSPACES` (`make workspace-on|off NAME=companies`), and an
 * application that installs this package on its own sets COMPANIES_ENABLED.
 *
 * Off, the package loads no migration, registers no import command, schedules nothing and declares no
 * permission: the installation behaves as though only its data were kept. Read at boot, so it is strict there:
 * a missing or malformed value stops the boot by name rather than quietly meaning either state.
 */
final readonly class CompaniesModule
{
    /** The module's name, the prefix of its switch and of its permissions. */
    public const string NAME = 'companies';

    public const string CONFIG_KEY = self::NAME . '.enabled';

    /** The permissions the module declares, granted through SUPER_ADMIN's `*` and to no other role. */
    public const string PERMISSION_VIEW = self::NAME . '.view';

    public const string PERMISSION_MANAGE = self::NAME . '.manage';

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
