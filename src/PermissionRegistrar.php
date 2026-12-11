<?php

namespace Spatie\Permission;

use Closure;
use DateInterval;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\PermissionsTeamResolver;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Models\Permission as PermissionModel;

class PermissionRegistrar
{
    protected Repository $cache;

    protected CacheManager $cacheManager;

    protected string $permissionClass;

    protected string $roleClass;

    protected ?string $teamClass = null;

    protected Collection|array|null $permissions = null;

    public string $pivotRole;

    public string $pivotPermission;

    public DateInterval|int $cacheExpirationTime;

    public bool $teams;

    protected PermissionsTeamResolver $teamResolver;

    public string $teamsKey;

    public string $cacheKey;

    private array $cachedRoles = [];

    private array $alias = [];

    private array $except = [];

    private array $wildcardPermissionsIndex = [];

    /** @var array<string, array<string, array<int|string, int>>> */
    private array $permissionsLookupIndex = [];

    /** @var array<int, array{Model, array<string, mixed>}> */
    private array $returnedPermissions = [];

    private bool $isLoadingPermissions = false;

    public function __construct(CacheManager $cacheManager)
    {
        $this->permissionClass = config('permission.models.permission');
        $this->roleClass = config('permission.models.role');
        $this->teamClass = config('permission.models.team');
        $this->teamResolver = new (config('permission.team_resolver', DefaultTeamResolver::class));

        $this->cacheManager = $cacheManager;
        $this->initializeCache();
    }

    public function initializeCache(): void
    {
        $this->cacheExpirationTime = config('permission.cache.expiration_time') ?: DateInterval::createFromDateString('24 hours');

        $this->teams = config('permission.teams', false);
        $this->teamsKey = config('permission.column_names.team_foreign_key', 'team_id');

        $this->cacheKey = config('permission.cache.key');

        $this->pivotRole = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $this->pivotPermission = config('permission.column_names.permission_pivot_key') ?: 'permission_id';

        // Re-resolve the cache manager from the container on every call, rather than
        // trusting the instance captured in the constructor. Long-lived registrars
        // (Octane, or apps that rebind the 'cache' singleton on tenant switch, e.g.
        // spatie/laravel-multitenancy's PrefixCacheTask) would otherwise keep asking
        // a stale CacheManager for a store and get one memoised under the previous
        // cache prefix.
        $this->cacheManager = app('cache');
        $this->cache = $this->getCacheStoreFromConfig();

        // Discard any in-memory permissions/roles loaded under the previous cache config,
        // so a subsequent call rebuilds them from the new cache/tenant.
        $this->clearPermissionsCollection();
        $this->cachedRoles = [];
    }

    protected function getCacheStoreFromConfig(): Repository
    {
        // the 'default' fallback here is from the permission.php config file,
        // where 'default' means to use config(cache.default)
        $cacheDriver = config('permission.cache.store', 'default');

        // when 'default' is specified, no action is required since we already have the default instance
        if ($cacheDriver === 'default') {
            return $this->cacheManager->store();
        }

        // if an undefined cache store is specified, fallback to 'array' which is Laravel's closest equiv to 'none'
        if (! array_key_exists($cacheDriver, config('cache.stores'))) {
            $cacheDriver = 'array';
        }

        return $this->cacheManager->store($cacheDriver);
    }

    public function setPermissionsTeamId(int|string|Model|null $id): void
    {
        $this->teamResolver->setPermissionsTeamId($id);
    }

    public function getPermissionsTeamId(): int|string|null
    {
        return $this->teamResolver->getPermissionsTeamId();
    }

    /**
     * Register the permission check method on the gate.
     * We resolve the Gate fresh here, for benefit of long-running instances.
     */
    public function registerPermissions(Gate $gate): bool
    {
        $gate->before(function (Authorizable $user, string $ability, array &$args = []) {
            if (is_string($args[0] ?? null) && ! class_exists($args[0])) {
                $guard = array_shift($args);
            }
            if (method_exists($user, 'checkPermissionTo')) {
                return $user->checkPermissionTo($ability, $guard ?? null) ?: null;
            }
        });

        return true;
    }

    /**
     * Flush the cache.
     */
    public function forgetCachedPermissions(): bool
    {
        $this->permissions = null;
        $this->permissionsLookupIndex = [];
        $this->returnedPermissions = [];
        $this->forgetWildcardPermissionIndex();

        return $this->cache->forget($this->cacheKey);
    }

    public function forgetWildcardPermissionIndex(?Model $record = null): void
    {
        if ($record) {
            unset($this->wildcardPermissionsIndex[$record::class][$record->getKey()]);

            return;
        }

        $this->wildcardPermissionsIndex = [];
    }

    public function getWildcardPermissionIndex(Model $record): array
    {
        if (isset($this->wildcardPermissionsIndex[$record::class][$record->getKey()])) {
            return $this->wildcardPermissionsIndex[$record::class][$record->getKey()];
        }

        return $this->wildcardPermissionsIndex[$record::class][$record->getKey()] = app($record->getWildcardClass(), ['record' => $record])->getIndex();
    }

    /**
     * Clear already-loaded permissions collection.
     * This is only intended to be called by the PermissionServiceProvider on boot,
     * so that long-running instances like Octane or Swoole don't keep old data in memory.
     */
    public function clearPermissionsCollection(): void
    {
        $this->permissions = null;
        $this->permissionsLookupIndex = [];
        $this->returnedPermissions = [];
        $this->wildcardPermissionsIndex = [];
        $this->isLoadingPermissions = false;
    }

    /**
     * Load permissions from cache
     * And turns permissions array into a \Illuminate\Database\Eloquent\Collection
     *
     * Thread-safe implementation to prevent race conditions in concurrent environments
     * (e.g., Laravel Octane, Swoole, parallel requests)
     */
    private function loadPermissions(int $retries = 0): void
    {
        // First check (without lock) - fast path for already loaded permissions
        if ($this->permissions) {
            return;
        }

        // Prevent concurrent loading using a flag-based lock
        // This protects against cache stampede and duplicate database queries
        if ($this->isLoadingPermissions && $retries < 10) {
            // Another thread is loading, wait and retry
            usleep(10000); // Wait 10ms
            $retries++;

            // After wait, recursively check again if permissions were loaded
            $this->loadPermissions($retries);

            return;
        }

        // Set loading flag to prevent concurrent loads
        $this->isLoadingPermissions = true;

        try {
            $this->permissions = $this->cache->remember(
                $this->cacheKey, $this->cacheExpirationTime, fn () => $this->getSerializedPermissionsForCache()
            );

            $this->alias = $this->permissions['alias'];

            $this->hydrateRolesCache();

            $this->permissions = $this->getHydratedPermissionCollection();

            $this->indexPermissionsForLookup();

            $this->cachedRoles = $this->alias = $this->except = [];
        } finally {
            // Always release the loading flag, even if an exception occurs
            $this->isLoadingPermissions = false;
        }
    }

    /**
     * Get the permissions based on the passed params.
     */
    public function getPermissions(array $params = [], bool $onlyOne = false): Collection
    {
        $this->loadPermissions();

        if ($onlyOne && ($indexed = $this->getIndexedPermission($params)) !== false) {
            if ($indexed) {
                $this->rememberReturnedPermission($indexed);
            }

            return new Collection($indexed ? [$indexed] : []);
        }

        $method = $onlyOne ? 'first' : 'filter';

        $permissions = $this->permissions->$method(static function ($permission) use ($params) {
            return array_all($params, fn ($value, $attr) => $permission->getAttribute($attr) == $value);

        });

        if ($onlyOne) {
            $permissions = new Collection($permissions ? [$permissions] : []);
        }

        if ($this->permissionsLookupIndex) {
            foreach ($permissions as $permission) {
                $this->rememberReturnedPermission($permission);
            }
        }

        return $permissions;
    }

    private function indexPermissionsForLookup(): void
    {
        $this->permissionsLookupIndex = [];
        $this->returnedPermissions = [];
        $index = ['name' => [], 'id' => []];

        if (! array_is_list($this->permissions->all())) {
            return;
        }

        foreach ($this->permissions as $position => $permission) {
            // Custom accessors and casts may depend on state outside the model.
            if ($permission::class !== PermissionModel::class || $permission->getCasts() !== ['id' => 'int']) {
                return;
            }

            $attributes = $permission->getAttributes();

            if (! is_string($attributes['name'] ?? null) || ! is_string($attributes['guard_name'] ?? null)) {
                return;
            }

            if (! isset($attributes['id']) || ! is_int($permission->getKey())) {
                return;
            }

            $guardName = $attributes['guard_name'];

            $index['name'][$guardName][$attributes['name']] ??= $position;
            $index['id'][$guardName][$permission->getKey()] ??= $position;
        }

        $this->permissionsLookupIndex = $index;
    }

    /**
     * Return false when the lookup needs the original loose-comparison filter.
     */
    private function getIndexedPermission(array $params): Model|null|false
    {
        if (count($params) !== 2 || ! array_key_exists('guard_name', $params)) {
            return false;
        }

        $attribute = array_key_first(array_diff_key($params, ['guard_name' => true]));

        if (! isset($this->permissionsLookupIndex[$attribute])) {
            return false;
        }

        if (! is_string($params['guard_name']) || is_numeric($params['guard_name'])) {
            return false;
        }

        $value = $params[$attribute];

        if ($attribute === 'name' && (! is_string($value) || is_numeric($value))) {
            return false;
        }

        if ($attribute === 'id' && ! is_int($value)) {
            if (! is_string($value) || (string) (int) $value !== $value) {
                return false;
            }
        }

        $position = $this->permissionsLookupIndex[$attribute][$params['guard_name']][$value] ?? null;

        // An early hit needs fewer model reads through the original filter.
        if ($position !== null && $position < count($this->returnedPermissions)) {
            return false;
        }

        // Returned models are shared and mutable, even after syncOriginal().
        // Checking only the candidate would miss an earlier model renamed to match it.
        foreach ($this->returnedPermissions as [$permission, $attributes]) {
            if ($permission->getCasts() !== ['id' => 'int'] || $permission->getAttributes() !== $attributes) {
                $this->permissionsLookupIndex = $this->returnedPermissions = [];

                return false;
            }
        }

        return $position === null ? null : $this->permissions[$position];
    }

    private function rememberReturnedPermission(Model $permission): void
    {
        $this->returnedPermissions[spl_object_id($permission)] ??= [
            $permission, $permission->getAttributes(),
        ];
    }

    public function getPermissionClass(): string
    {
        return $this->permissionClass;
    }

    public function setPermissionClass(string $permissionClass): static
    {
        $this->permissionClass = $permissionClass;
        config()->set('permission.models.permission', $permissionClass);
        app()->bind(Permission::class, $permissionClass);

        return $this;
    }

    public function getRoleClass(): string
    {
        return $this->roleClass;
    }

    public function setRoleClass(string $roleClass): static
    {
        $this->roleClass = $roleClass;
        config()->set('permission.models.role', $roleClass);
        app()->bind(Role::class, $roleClass);

        return $this;
    }

    public function getTeamClass(): ?string
    {
        return $this->teamClass;
    }

    public function setTeamClass(?string $teamClass): static
    {
        $this->teamClass = $teamClass;
        config()->set('permission.models.team', $teamClass);

        return $this;
    }

    public function getCacheRepository(): Repository
    {
        return $this->cache;
    }

    public function getCacheStore(): Store
    {
        return $this->cache->getStore();
    }

    /**
     * Load every permission with its roles, like `->with('roles')`, but hydrate each
     * role once. A plain eager load creates one Role and one Pivot model for every
     * row in role_has_permissions, which runs out of memory with thousands of roles.
     */
    protected function getPermissionsWithRoles(): Collection
    {
        $permissions = $this->permissionClass::select()->get();

        if ($permissions->isEmpty()) {
            return $permissions;
        }

        /** @var BelongsToMany $relation */
        $relation = Relation::noConstraints(fn () => $permissions->first()->roles());
        $relation->addEagerConstraints($permissions->all());

        // Build the same query BelongsToMany::get() runs, but read it as plain rows.
        $query = $relation->getQuery()->applyScopes();

        // After-query callbacks expect the hydrated models, so keep the plain eager load for them.
        if ($this->hasAfterQueryCallbacks($query)) {
            return $permissions->load('roles');
        }

        $pivotColumns = array_unique([
            $relation->getForeignPivotKeyName(),
            $relation->getRelatedPivotKeyName(),
            ...$relation->getPivotColumns(),
        ]);
        $query->addSelect([
            ...($query->getQuery()->columns ? [] : [$relation->getRelated()->qualifyColumn('*')]),
            ...array_map(fn ($column) => $relation->qualifyPivotColumn($column).' as pivot_'.$column, $pivotColumns),
        ]);

        $roleInstance = $relation->getRelated()->newInstance([], true);
        $permissionKeyColumn = 'pivot_'.$relation->getForeignPivotKeyName();
        $rolesByKey = [];
        $rolesByPermission = [];

        foreach ($query->getQuery()->cursor() as $row) {
            $attributes = (array) $row;
            $permissionKey = (string) $attributes[$permissionKeyColumn];

            // Pivot columns are not role attributes, as in BelongsToMany::migratePivotAttributes().
            foreach (array_keys($attributes) as $column) {
                if (str_starts_with($column, 'pivot_')) {
                    unset($attributes[$column]);
                }
            }

            $role = (clone $roleInstance)->setRawAttributes($attributes, true);
            $rolesByPermission[$permissionKey][] = $rolesByKey[(string) $role->getKey()] ??= $role;
        }

        $parentKey = $relation->getParentKeyName();

        foreach ($permissions as $permission) {
            $permission->setRelation('roles', $relation->getRelated()->newCollection(
                $rolesByPermission[(string) $permission->getAttribute($parentKey)] ?? []
            ));
        }

        return $permissions;
    }

    private function hasAfterQueryCallbacks(Builder $query): bool
    {
        $eloquentCallbacks = Closure::bind(static fn (Builder $query): array => $query->afterQueryCallbacks, null, Builder::class);
        $baseCallbacks = Closure::bind(static fn (QueryBuilder $query): array => $query->afterQueryCallbacks, null, QueryBuilder::class);

        return $eloquentCallbacks($query) !== [] || $baseCallbacks($query->getQuery()) !== [];
    }

    /**
     * Changes array keys with alias
     */
    private function aliasedArray(array|Model $model): array
    {
        return collect(is_array($model) ? $model : $model->getAttributes())->except($this->except)
            ->keyBy(fn ($value, $key) => $this->alias[$key] ?? $key)
            ->all();
    }

    /**
     * Array for cache alias
     */
    private function aliasModelFields(Model $newKeys): void
    {
        $i = 0;
        $alphas = ! count($this->alias) ? range('a', 'h') : range('j', 'p');

        foreach (array_keys($newKeys->getAttributes()) as $value) {
            if (! isset($this->alias[$value])) {
                $this->alias[$value] = $alphas[$i++] ?? $value;
            }
        }

        $this->alias = array_diff_key($this->alias, array_flip($this->except));
    }

    /*
     * Make the cache smaller using an array with only required fields
     */
    private function getSerializedPermissionsForCache(): array
    {
        $this->except = config('permission.cache.column_names_except', ['created_at', 'updated_at', 'deleted_at']);

        $permissions = $this->getPermissionsWithRoles()
            ->map(function ($permission) {
                if (! $this->alias) {
                    $this->aliasModelFields($permission);
                }

                return $this->aliasedArray($permission) + $this->getSerializedRoleRelation($permission);
            })->all();
        $roles = array_values($this->cachedRoles);
        $this->cachedRoles = [];

        return ['alias' => array_flip($this->alias)] + compact('permissions', 'roles');
    }

    private function getSerializedRoleRelation(Model $permission): array
    {
        if (! $permission->roles->count()) {
            return [];
        }

        if (! isset($this->alias['roles'])) {
            $this->alias['roles'] = 'r';
            $this->aliasModelFields($permission->roles[0]);
        }

        return [
            'r' => $permission->roles->map(function ($role) {
                if (! isset($this->cachedRoles[$role->getKey()])) {
                    $this->cachedRoles[$role->getKey()] = $this->aliasedArray($role);
                }

                return $role->getKey();
            })->all(),
        ];
    }

    private function getHydratedPermissionCollection(): Collection
    {
        $permissionInstance = (new ($this->getPermissionClass())())->newInstance([], true);

        return Collection::make(array_map(
            fn ($item) => (clone $permissionInstance)
                ->setRawAttributes($this->aliasedArray(array_diff_key($item, ['r' => 0])), true)
                ->setRelation('roles', $this->getHydratedRoleCollection($item['r'] ?? [])),
            $this->permissions['permissions']
        ));
    }

    private function getHydratedRoleCollection(array $roles): Collection
    {
        return Collection::make(array_values(
            array_intersect_key($this->cachedRoles, array_flip($roles))
        ));
    }

    private function hydrateRolesCache(): void
    {
        $roleInstance = (new ($this->getRoleClass())())->newInstance([], true);

        array_map(function ($item) use ($roleInstance) {
            $role = (clone $roleInstance)
                ->setRawAttributes($this->aliasedArray($item), true);
            $this->cachedRoles[$role->getKey()] = $role;
        }, $this->permissions['roles']);

        $this->permissions['roles'] = [];
    }

    public static function isUid(mixed $value): bool
    {
        if (! is_string($value) || empty(trim($value))) {
            return false;
        }

        // check if is UUID/GUID
        $uid = preg_match('/^[\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12}$/iD', $value) > 0;
        if ($uid) {
            return true;
        }

        // check if is ULID
        $ulid = strlen($value) === 26 && strspn($value, '0123456789ABCDEFGHJKMNPQRSTVWXYZabcdefghjkmnpqrstvwxyz') === 26 && $value[0] <= '7';
        if ($ulid) {
            return true;
        }

        return false;
    }
}
