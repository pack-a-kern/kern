<?php

declare(strict_types=1);

namespace Kern\Platform\Settings\Services;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\Platform\Settings\Enums\SettingGroup;
use Kern\Platform\Settings\Enums\SettingKey;

/**
 * The settings this installation has, and those shown where a person is (ADR 0034).
 *
 * **Has:** those whose config path a loaded package defines. `SettingKey` names every setting any package reads,
 * but an installation loads only the packages of its workspaces — a Companies-only one has no `fx`, `spv` or
 * `documents` config, and no code that would read them. Shown anyway, such a setting could be saved and would do
 * nothing, which is worse than missing: nothing tells it from one that works. Taken once, at boot, before the
 * stored values are put over the config — after that, a saved row for a missing package would make its path look
 * defined ({@see StoredSettingsOverlay}).
 *
 * **Shown:** of those, the ones that belong where the person is — set for a request by the application (another
 * workspace's settings are not this one's to change). Every setting it has still applies; this decides only what
 * the screen lists and accepts.
 */
final class InstalledSettings
{
    /** @var (Closure(SettingKey): bool)|null */
    private ?Closure $shown = null;

    /** @var (Closure(string): bool)|null */
    private ?Closure $shownProvider = null;

    /** @param  list<SettingKey>  $keys */
    private function __construct(private readonly array $keys)
    {
    }

    public static function from(ConfigRepository $config): self
    {
        return new self(array_values(array_filter(
            SettingKey::cases(),
            static fn (SettingKey $key): bool => $config->has($key->configPath()),
        )));
    }

    /** @return list<SettingKey> every setting this installation has, shown here or not */
    public function keys(): array
    {
        return $this->keys;
    }

    public function has(SettingKey $key): bool
    {
        return in_array($key, $this->keys, true);
    }

    /**
     * @param  Closure(SettingKey): bool  $settings
     * @param  Closure(string): bool  $providers  by a package's service provider: whose AI tasks are listed
     */
    public function showOnly(Closure $settings, Closure $providers): void
    {
        $this->shown = $settings;
        $this->shownProvider = $providers;
    }

    /** @param  string  $provider  a package's service provider */
    public function showsProvider(string $provider): bool
    {
        return $this->shownProvider === null || ($this->shownProvider)($provider);
    }

    /** @return list<SettingKey> the settings shown here — every one it has until {@see self::showOnly()} */
    public function shown(): array
    {
        $shown = $this->shown;

        return $shown === null ? $this->keys : array_values(array_filter($this->keys, $shown));
    }

    /** @return list<SettingKey> the settings of one group shown here */
    public function inGroup(SettingGroup $group): array
    {
        return array_values(array_filter($this->shown(), static fn (SettingKey $key): bool => $key->group() === $group));
    }

    /**
     * The groups with at least one setting shown here; a group left empty is not shown at all.
     *
     * @return list<SettingGroup>
     */
    public function groups(): array
    {
        return array_values(array_filter(SettingGroup::cases(), fn (SettingGroup $group): bool => $this->inGroup($group) !== []));
    }
}
