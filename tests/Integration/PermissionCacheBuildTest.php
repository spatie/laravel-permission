<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * getPermissionsWithRoles() hydrates each role once instead of eager loading one Role
 * and one Pivot model per role_has_permissions row. The cache it produces must be
 * exactly the one the plain eager load produced.
 */

class EagerLoadingPermissionRegistrar extends PermissionRegistrar
{
    protected function getPermissionsWithRoles(): Collection
    {
        return $this->permissionClass::select()->with('roles')->get();
    }
}

class PermissionWithConstrainedRoles extends Spatie\Permission\Models\Permission
{
    protected $table = 'permissions';

    public function roles(): BelongsToMany
    {
        return parent::roles()
            ->where('roles.name', '!=', 'auditor')
            ->orderByDesc('roles.name');
    }
}

class PermissionWithAfterQueryRoles extends Spatie\Permission\Models\Permission
{
    protected $table = 'permissions';

    public function roles(): BelongsToMany
    {
        return parent::roles()->afterQuery(
            fn ($roles) => $roles->reject(fn ($role) => $role->name === 'writer')->values()
        );
    }
}

class RoleWithEagerLoadedPermissions extends Spatie\Permission\Models\Role
{
    protected $table = 'roles';

    protected $with = ['permissions'];
}

class RoleWithCustomHydration extends Spatie\Permission\Models\Role
{
    protected $table = 'roles';

    public function newFromBuilder($attributes = [], $connection = null)
    {
        $role = parent::newFromBuilder($attributes, $connection);
        $role->name = 'hydrated-'.$role->name;

        return $role;
    }
}

beforeEach(function () {
    $this->registeredScopes = [];

    $this->snapshot = function (PermissionRegistrar $registrar): array {
        $registrar->forgetCachedPermissions();
        $registrar->getPermissions();

        return $registrar->getCacheRepository()->get($registrar->cacheKey);
    };

    $this->expectSameCacheAsEagerLoading = function (): void {
        $snapshot = ($this->snapshot)(new PermissionRegistrar(app('cache')));
        $eagerLoaded = ($this->snapshot)(new EagerLoadingPermissionRegistrar(app('cache')));

        expect(serialize($snapshot))->toBe(serialize($eagerLoaded));
    };

    $this->addScope = function (string $contract, string $name, Closure $scope): void {
        $model = app($contract)::class;
        $model::addGlobalScope($name, $scope);

        $this->registeredScopes[] = [$model, $name];
    };

    // Overlapping links in mixed order, a permission without roles and a role without permissions.
    $this->seedLinks = function (array $roleAttributes = []): void {
        $roles = [];
        foreach (['writer', 'editor', 'reviewer', 'auditor', 'unused'] as $name) {
            $roles[$name] = app(Role::class)->create(['name' => $name] + $roleAttributes);
        }

        foreach (['publish', 'review', 'audit'] as $name) {
            app(Permission::class)->create(['name' => $name]);
        }

        $roles['reviewer']->givePermissionTo(['review', 'edit-articles']);
        $roles['writer']->givePermissionTo(['edit-articles', 'edit-news', 'publish']);
        $roles['editor']->givePermissionTo(['publish', 'edit-articles', 'review']);
        $roles['auditor']->givePermissionTo(['audit', 'edit-news']);
    };
});

afterEach(function () {
    $scopes = Model::getAllGlobalScopes();

    foreach ($this->registeredScopes as [$model, $name]) {
        unset($scopes[$model][$name]);
    }

    Model::setAllGlobalScopes($scopes);
});

it('builds the same cache as eager loading the roles', function () {
    ($this->seedLinks)();

    ($this->expectSameCacheAsEagerLoading)();
});

it('builds the same cache as eager loading the roles with teams', function () {
    $this->setUpTeams();

    ($this->seedLinks)(['team_test_id' => 1]);
    app(Role::class)->create(['name' => 'global', 'team_test_id' => null])->givePermissionTo('publish');
    setPermissionsTeamId(2);
    app(Role::class)->create(['name' => 'writer', 'team_test_id' => 2])->givePermissionTo('publish');

    ($this->expectSameCacheAsEagerLoading)();
});

it('builds the same cache as eager loading the roles with uuid keys and soft deletes', function () {
    $this->setUpCustomModels();

    ($this->seedLinks)();
    app(Role::class)->findByName('reviewer')->delete();
    app(Permission::class)->findByName('audit')->delete();

    ($this->expectSameCacheAsEagerLoading)();
});

it('builds the same cache as eager loading the roles with global scopes', function () {
    ($this->seedLinks)();

    ($this->addScope)(Role::class, 'hide-editor', fn ($query) => $query->where('name', '!=', 'editor'));
    ($this->addScope)(Permission::class, 'hide-review', fn ($query) => $query->where('name', '!=', 'review'));

    ($this->expectSameCacheAsEagerLoading)();
});

it('builds the same cache as eager loading when no role has a permission', function () {
    ($this->expectSameCacheAsEagerLoading)();
});

it('hydrates each role once while building the cache', function () {
    ($this->seedLinks)();

    $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
        ->invoke(new PermissionRegistrar(app('cache')));

    $editorInstances = $permissions
        ->flatMap(fn ($permission) => $permission->roles->where('name', 'editor')->all())
        ->map(fn ($role) => spl_object_id($role))
        ->unique();

    expect($editorInstances)->toHaveCount(1);
    expect($permissions->firstWhere('name', 'publish')->roles->pluck('name')->sort()->values()->all())
        ->toBe(['editor', 'writer']);
});

it('builds the same cache as eager loading through a customised roles relation', function () {
    ($this->seedLinks)();

    app(PermissionRegistrar::class)->setPermissionClass(PermissionWithConstrainedRoles::class);

    ($this->expectSameCacheAsEagerLoading)();

    $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
        ->invoke(new PermissionRegistrar(app('cache')));

    expect($permissions->firstWhere('name', 'audit')->roles)->toBeEmpty();
    expect($permissions->firstWhere('name', 'publish')->roles->pluck('name')->all())->toBe(['writer', 'editor']);
});

it('builds the same cache as eager loading when the roles relation has after query callbacks', function () {
    ($this->seedLinks)();

    app(PermissionRegistrar::class)->setPermissionClass(PermissionWithAfterQueryRoles::class);

    ($this->expectSameCacheAsEagerLoading)();

    $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
        ->invoke(new PermissionRegistrar(app('cache')));

    expect($permissions->firstWhere('name', 'publish')->roles->pluck('name')->all())->toBe(['editor']);
});

// Laravel only runs after-query callbacks registered on the relation, not ones a global scope adds.
it('builds the same cache as eager loading when a role global scope adds an after query callback', function () {
    ($this->seedLinks)();

    ($this->addScope)(Role::class, 'hide-writer', fn ($query) => $query->afterQuery(
        fn ($roles) => $roles->reject(fn ($role) => $role->name === 'writer')->values()
    ));

    ($this->expectSameCacheAsEagerLoading)();

    $permissions = (new ReflectionMethod(PermissionRegistrar::class, 'getPermissionsWithRoles'))
        ->invoke(new PermissionRegistrar(app('cache')));

    expect($permissions->firstWhere('name', 'publish')->roles->pluck('name')->all())->toBe(['writer', 'editor']);
});

it('builds the same cache as eager loading when the role model eager loads relations', function () {
    ($this->seedLinks)();

    app(PermissionRegistrar::class)->setRoleClass(RoleWithEagerLoadedPermissions::class);

    ($this->expectSameCacheAsEagerLoading)();
});

it('preserves role retrieved observers and their cached attributes', function (bool $wildcard) {
    ($this->seedLinks)();

    $retrieved = [];
    $observe = function ($role) use (&$retrieved): void {
        $retrieved[] = $role->getKey();
        $role->name = 'observed-'.$role->name;
    };

    if ($wildcard) {
        Event::listen('eloquent.retrieved: *', function ($event, $models) use ($observe): void {
            if ($models[0] instanceof Spatie\Permission\Models\Role) {
                $observe($models[0]);
            }
        });
    } else {
        Spatie\Permission\Models\Role::retrieved($observe);
    }

    $registrar = new PermissionRegistrar(app('cache'));
    $registrar->forgetCachedPermissions();
    $permissions = $registrar->getPermissions();

    expect($retrieved)->toHaveCount(10);
    expect($permissions->firstWhere('name', 'publish')->roles->pluck('name')->all())
        ->toBe(['observed-writer', 'observed-editor']);

    ($this->expectSameCacheAsEagerLoading)();
})->with([false, true]);

it('preserves custom role hydration in the cache', function () {
    ($this->seedLinks)();

    app(PermissionRegistrar::class)->setRoleClass(RoleWithCustomHydration::class);

    ($this->expectSameCacheAsEagerLoading)();
});

it('preserves pivot data for custom registrars calling the parent loader', function () {
    ($this->seedLinks)();

    $registrar = new class(app('cache')) extends PermissionRegistrar
    {
        public function getPermissionsWithRoles(): Collection
        {
            return parent::getPermissionsWithRoles();
        }
    };

    $permission = $registrar->getPermissionsWithRoles()->firstWhere('name', 'publish');

    expect($permission->roles->first()->pivot->getAttribute($registrar->pivotPermission))
        ->toBe($permission->getKey());
});

it('preserves wildcard authorization after rebuilding and reloading the cache', function (bool $teams) {
    if ($teams) {
        $this->setUpTeams();
    }

    config()->set('permission.enable_wildcard_permission', true);
    app(Permission::class)->create(['name' => 'posts.*']);
    $role = app(Role::class)->create(['name' => 'publisher']);
    $role->givePermissionTo('posts.*');
    $this->testUser->assignRole($role);
    ($this->expectSameCacheAsEagerLoading)();

    $registrar = app(PermissionRegistrar::class);
    $registrar->forgetCachedPermissions();

    foreach (['cold', 'warm'] as $state) {
        $registrar->clearPermissionsCollection();
        $this->testUser->unsetRelation('roles')->unsetRelation('permissions');

        $permission = $registrar->getPermissions(['name' => 'posts.*', 'guard_name' => 'web'])->sole();

        expect($permission->roles->pluck('name')->all())->toBe(['publisher']);
        expect($this->testUser->hasPermissionTo($permission))->toBeTrue();
        expect($this->testUser->hasPermissionTo('posts.edit'))->toBeTrue();
        expect($this->testUser->hasPermissionTo('users.edit'))->toBeFalse();
    }
})->with([false, true]);
