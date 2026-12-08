<?php

declare(strict_types=1);

namespace App\Workspaces;

use InvalidArgumentException;

/**
 * The workspaces this installation runs — `KERN_WORKSPACES`, e.g. `taxos,companies` (ADR 0034 §1).
 *
 * Read strictly, once, at boot: at least one, each a known workspace, none twice. There is no default — an
 * installation that does not say what it runs does not start, rather than starting as something it may not be.
 */
final readonly class InstalledWorkspaces
{
    public const string VARIABLE = 'KERN_WORKSPACES';

    /** @param list<Workspace> $workspaces in the order they were listed, which is the order they are offered in */
    private function __construct(public array $workspaces)
    {
    }

    public static function parse(mixed $value): self
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(self::VARIABLE . ' must list the workspaces this installation runs: taxos, companies, or both (taxos,companies).');
        }

        $workspaces = [];

        foreach (explode(',', $value) as $name) {
            $workspace = Workspace::tryFrom(trim($name));

            if ($workspace === null) {
                throw new InvalidArgumentException(self::VARIABLE . ' names "' . trim($name) . '", which is not a workspace: taxos or companies.');
            }

            if (in_array($workspace, $workspaces, true)) {
                throw new InvalidArgumentException(self::VARIABLE . ' names ' . $workspace->value . ' twice.');
            }

            $workspaces[] = $workspace;
        }

        return new self($workspaces);
    }

    public function has(Workspace $workspace): bool
    {
        return in_array($workspace, $this->workspaces, true);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (Workspace $workspace): string => $workspace->value, $this->workspaces);
    }
}
