<?php

declare(strict_types=1);

namespace Kern\Platform\Access\Services;

use Closure;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use RuntimeException;

/**
 * Reads `config/access.php` — the declared set of platform roles and permissions.
 *
 * The database rows created by `kern:access:sync` are a projection of this file, never the other
 * way round: a permission that exists only in the database is reported by the sync command as
 * undeclared rather than silently honoured, because an authorization set that can be edited
 * without review is not one you can reason about.
 */
final class AccessCatalogue
{
    /** The guard every declared role and permission is created under. */
    public const string GUARD = 'web';

    /** @var (Closure(string): bool)|null */
    private ?Closure $shownProvider = null;

    public function __construct(private readonly ConfigRepository $config)
    {
    }

    /**
     * A package adds its own group of permissions, from its service provider's `boot()` — after every `register()`,
     * so after this file is merged, which would otherwise replace it. A package that is not installed declares
     * nothing, so its permissions are not created and no role is given them (ADR 0034).
     *
     * `$roles` gives roles some of these permissions; a role not in `config/access.php` is created, and belongs to
     * the packages that created it ({@see self::rolesOwnedBy()}).
     *
     * @param  class-string  $owner  the declaring package's service provider: who the group is removed with
     * @param  list<string>  $permissions
     * @param  list<string>  $notEnforced  those of them no route checks yet (`isEnforced()`)
     * @param  array<string, list<string>>  $roles  role => the permissions of this group it holds
     */
    public static function declare(ConfigRepository $config, string $owner, string $group, array $permissions, array $notEnforced = [], array $roles = []): void
    {
        $groups = $config->get('access.permissions');

        if (! is_array($groups)) {
            throw new RuntimeException('access.permissions is missing or is not an array.');
        }

        if (array_key_exists($group, $groups)) {
            throw new RuntimeException("The permission group {$group} is declared twice.");
        }

        if (array_diff($notEnforced, $permissions) !== []) {
            throw new RuntimeException("The permission group {$group} marks as not enforced a permission it does not declare.");
        }

        foreach ($roles as $role => $granted) {
            if (array_diff($granted, $permissions) !== []) {
                throw new RuntimeException("The permission group {$group} gives the role {$role} a permission it does not declare.");
            }
        }

        $config->set("access.permissions.{$group}", $permissions);
        $config->set("access.owners.{$group}", $owner);

        foreach ($roles as $role => $granted) {
            $held = $config->get("access.roles.{$role}");
            $createdBy = $config->get("access.role_owners.{$role}");

            // A role the file declares is the core's, whatever a package adds to it; one a package created belongs
            // to every package that adds to it.
            if (! is_array($held) || is_array($createdBy)) {
                $config->set("access.role_owners.{$role}", array_values(array_unique([...(is_array($createdBy) ? array_filter($createdBy, is_string(...)) : []), $owner])));
            }

            $config->set("access.roles.{$role}", [...(is_array($held) ? $held : []), ...$granted]);
        }

        $unenforced = $config->get('access.not_enforced', []);
        $config->set('access.not_enforced', [...(is_array($unenforced) ? $unenforced : []), ...$notEnforced]);
    }

    /**
     * Every declared permission name, flattened.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        $names = [];

        foreach ($this->groups() as $group) {
            foreach ($group as $permission) {
                $names[] = $permission;
            }
        }

        return $names;
    }

    /**
     * The groups the given packages declared, with their permissions — what a package takes away with it.
     *
     * @param  list<class-string>  $owners  service providers
     * @return array<string, list<string>>
     */
    public function groupsOwnedBy(array $owners): array
    {
        $declaredBy = $this->config->get('access.owners', []);
        $declaredBy = is_array($declaredBy) ? $declaredBy : [];

        return array_filter(
            $this->groups(),
            static fn (string $group): bool => in_array($declaredBy[$group] ?? null, $owners, true),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * The roles only the given packages created — what they take away with them. A role `config/access.php` declares
     * is never one of them, whatever a package gave it.
     *
     * @param  list<class-string>  $owners  service providers
     * @return list<string>
     */
    public function rolesOwnedBy(array $owners): array
    {
        $createdBy = $this->config->get('access.role_owners', []);
        $owned = [];

        foreach (is_array($createdBy) ? $createdBy : [] as $role => $packages) {
            if (is_string($role) && is_array($packages) && array_diff(array_filter($packages, is_string(...)), $owners) === []) {
                $owned[] = $role;
            }
        }

        return $owned;
    }

    /**
     * What the screens show where a person is (ADR 0034 §5), by the service provider that declared it: a group of
     * another workspace's, or a role only another workspace's packages created, is not listed or granted there. Set
     * for a request by the application; until then — and for the core's own — everything is shown.
     *
     * @param  Closure(string): bool  $providers
     */
    public function showOnly(Closure $providers): void
    {
        $this->shownProvider = $providers;
    }

    /** @return list<string> the roles shown here — the core's always */
    public function shownRoles(): array
    {
        $createdBy = $this->config->get('access.role_owners', []);
        $createdBy = is_array($createdBy) ? $createdBy : [];

        return array_values(array_filter($this->roles(), function (string $role) use ($createdBy): bool {
            $owners = $createdBy[$role] ?? null;

            return ! is_array($owners) || array_filter($owners, $this->shows(...)) !== [];
        }));
    }

    /** @return array<string, list<string>> the groups shown here, with their permissions — the core's always */
    public function shownGroups(): array
    {
        $declaredBy = $this->config->get('access.owners', []);
        $declaredBy = is_array($declaredBy) ? $declaredBy : [];

        return array_filter(
            $this->groups(),
            fn (string $group): bool => ! is_string($declaredBy[$group] ?? null) || $this->shows($declaredBy[$group]),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function shows(mixed $provider): bool
    {
        return $this->shownProvider === null || (is_string($provider) && ($this->shownProvider)($provider));
    }

    /**
     * Permissions keyed by their display group, in declaration order.
     *
     * @return array<string, list<string>>
     */
    public function groups(): array
    {
        $groups = $this->config->get('access.permissions');

        if (! is_array($groups)) {
            throw new RuntimeException('access.permissions is missing or is not an array.');
        }

        $result = [];

        foreach ($groups as $name => $permissions) {
            if (! is_string($name) || ! is_array($permissions)) {
                throw new RuntimeException('Each access.permissions group must be a named list.');
            }

            $result[$name] = array_values(array_filter($permissions, is_string(...)));
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return array_keys($this->roleDefinitions());
    }

    /**
     * A role's permissions among those declared — `*` is every one of them. A role may name a package's permission whether or not the package
     * is installed: where it is not, the role simply does not hold it.
     *
     * @return list<string>
     */
    public function permissionsFor(string $role): array
    {
        $declared = $this->roleDefinitions()[$role] ?? [];
        $permissions = $this->permissions();

        return in_array('*', $declared, true) ? $permissions : array_values(array_intersect($declared, $permissions));
    }

    /** True when nothing in the application actually checks this permission yet. */
    public function isEnforced(string $permission): bool
    {
        $unenforced = $this->config->get('access.not_enforced');

        return ! (is_array($unenforced) && in_array($permission, $unenforced, true));
    }

    /**
     * @return array<string, list<string>>
     */
    private function roleDefinitions(): array
    {
        $roles = $this->config->get('access.roles');

        if (! is_array($roles)) {
            throw new RuntimeException('access.roles is missing or is not an array.');
        }

        $definitions = [];

        foreach ($roles as $name => $permissions) {
            if (is_string($name) && is_array($permissions)) {
                $definitions[$name] = array_values(array_filter($permissions, is_string(...)));
            }
        }

        return $definitions;
    }
}
