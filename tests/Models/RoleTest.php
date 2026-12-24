<?php

use Illuminate\Support\Facades\DB;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Exceptions\GuardDoesNotMatch;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Exceptions\RoleAlreadyExists;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;
use Spatie\Permission\Tests\Models\TestRoleEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\Admin;
use Spatie\Permission\Tests\TestSupport\TestModels\RuntimeRole;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

beforeEach(function () {
    Permission::create(['name' => 'other-permission']);
    Permission::create(['name' => 'wrong-guard-permission', 'guard_name' => 'admin']);
});

it('get user models using with', function () {
    $this->testUser->assignRole($this->testUserRole);

    $role = app(Role::class)::with('users')
        ->where($this->testUserRole->getKeyName(), $this->testUserRole->getKey())->first();

    expect($role->getKey())->toEqual($this->testUserRole->getKey());
    expect($role->users)->toHaveCount(1);
    expect($role->users[0]->id)->toEqual($this->testUser->id);
});

it('has user models of the right class', function () {
    $this->testAdmin->assignRole($this->testAdminRole);
    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUserRole->users)->toHaveCount(1);
    expect($this->testUserRole->users->first()->is($this->testUser))->toBeTrue();
    expect($this->testUserRole->users->first())->toBeInstanceOf(User::class);

    expect($this->testAdminRole->users)->toHaveCount(1);
    expect($this->testAdminRole->users->first()->is($this->testAdmin))->toBeTrue();
    expect($this->testAdminRole->users->first())->toBeInstanceOf(Admin::class);
});

it('can be created', function (string|BackedEnum $name, string $expected) {
    $role = app(Role::class)->create(['name' => $name]);
    expect($role->name)->toEqual($expected);
})->with([
    'string' => ['test-role', 'test-role'],
    'enum' => [TestRoleEnum::TestRole, TestRoleEnum::TestRole->value],
]);

it('throws an exception when the role already exists', function (string|BackedEnum $name) {
    app(Role::class)->create(['name' => $name]);

    expect(fn () => app(Role::class)->create(['name' => $name]))
        ->toThrow(RoleAlreadyExists::class);
})->with([
    'string' => ['test-role'],
    'enum' => [TestRoleEnum::TestRole],
]);

it('can be given a permission', function () {
    $this->testUserRole->givePermissionTo('edit-articles');

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeTrue();
});

it('throws an exception when given a permission that does not exist', function () {
    expect(fn () => $this->testUserRole->givePermissionTo('create-evil-empire'))
        ->toThrow(PermissionDoesNotExist::class);
});

it('throws an exception when given a permission that belongs to another guard', function () {
    expect(fn () => $this->testUserRole->givePermissionTo('admin-permission'))
        ->toThrow(PermissionDoesNotExist::class);

    expect(fn () => $this->testUserRole->givePermissionTo($this->testAdminPermission))
        ->toThrow(GuardDoesNotMatch::class);
});

it('can be given multiple permissions using an array', function () {
    $this->testUserRole->givePermissionTo(['edit-articles', 'edit-news']);

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeTrue();
    expect($this->testUserRole->hasPermissionTo('edit-news'))->toBeTrue();
});

it('can be given multiple permissions using multiple arguments', function () {
    $this->testUserRole->givePermissionTo('edit-articles', 'edit-news');

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeTrue();
    expect($this->testUserRole->hasPermissionTo('edit-news'))->toBeTrue();
});

it('can sync permissions', function () {
    $this->testUserRole->givePermissionTo('edit-articles');

    $this->testUserRole->syncPermissions('edit-news');

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeFalse();
    expect($this->testUserRole->hasPermissionTo('edit-news'))->toBeTrue();
});

it('throws an exception when syncing permissions that do not exist', function () {
    $this->testUserRole->givePermissionTo('edit-articles');

    expect(fn () => $this->testUserRole->syncPermissions('permission-does-not-exist'))
        ->toThrow(PermissionDoesNotExist::class);
});

it('throws an exception when syncing permissions that belong to a different guard', function () {
    $this->testUserRole->givePermissionTo('edit-articles');

    expect(fn () => $this->testUserRole->syncPermissions('admin-permission'))
        ->toThrow(PermissionDoesNotExist::class);

    expect(fn () => $this->testUserRole->syncPermissions($this->testAdminPermission))
        ->toThrow(GuardDoesNotMatch::class);
});

it('will remove all permissions when passing an empty array to sync permissions', function () {
    $this->testUserRole->givePermissionTo('edit-articles');
    $this->testUserRole->givePermissionTo('edit-news');

    $this->testUserRole->syncPermissions([]);

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeFalse();
    expect($this->testUserRole->hasPermissionTo('edit-news'))->toBeFalse();
});

test('sync permission error does not detach permissions', function () {
    $this->testUserRole->givePermissionTo('edit-news');

    expect(fn () => $this->testUserRole->syncPermissions('edit-articles', 'permission-that-does-not-exist'))
        ->toThrow(PermissionDoesNotExist::class);

    expect($this->testUserRole->fresh()->hasDirectPermission('edit-news'))->toBeTrue();
});

it('can revoke a permission', function () {
    $this->testUserRole->givePermissionTo('edit-articles');

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeTrue();

    $this->testUserRole->revokePermissionTo('edit-articles');

    $this->testUserRole = $this->testUserRole->fresh();

    expect($this->testUserRole->hasPermissionTo('edit-articles'))->toBeFalse();
});

it('can be given a permission using objects', function () {
    $this->testUserRole->givePermissionTo($this->testUserPermission);

    expect($this->testUserRole->hasPermissionTo($this->testUserPermission))->toBeTrue();
});

it('returns false if it does not have the permission', function () {
    expect($this->testUserRole->hasPermissionTo('other-permission'))->toBeFalse();
});

it('throws an exception if the permission does not exist', function () {
    expect(fn () => $this->testUserRole->hasPermissionTo('doesnt-exist'))
        ->toThrow(PermissionDoesNotExist::class);
});

it('can be found by name', function (string|BackedEnum $name, string $expected) {
    app(Role::class)->create(['name' => $name]);
    $role = app(Role::class)->findByName($name);
    expect($role->name)->toEqual($expected);
})->with([
    'string' => ['test-role', 'test-role'],
    'enum' => [TestRoleEnum::TestRole, TestRoleEnum::TestRole->value],
]);

it('returns false when checking permission via role on a role instance directly', function () {
    $method = new ReflectionMethod($this->testUserRole, 'hasPermissionViaRole');
    $method->setAccessible(true);

    expect($method->invoke($this->testUserRole, $this->testUserPermission))->toBeFalse();
});

it('returns false if it does not have a permission object', function () {
    $permission = app(Permission::class)->findByName('other-permission');

    expect($this->testUserRole->hasPermissionTo($permission))->toBeFalse();
});

it('creates permission object with findOrCreate if it does not have a permission object', function () {
    $permission = app(Permission::class)->findOrCreate('another-permission');

    expect($this->testUserRole->hasPermissionTo($permission))->toBeFalse();

    $this->testUserRole->givePermissionTo($permission);

    $this->testUserRole = $this->testUserRole->fresh();

    expect($this->testUserRole->hasPermissionTo('another-permission'))->toBeTrue();
});

it('creates a role with findOrCreate if the named role does not exist', function (string|BackedEnum $name, string $expected) {
    expect(fn () => app(Role::class)->findByName($name))
        ->toThrow(RoleDoesNotExist::class);

    $role = app(Role::class)->findOrCreate($name);
    expect($role->name)->toEqual($expected);
})->with([
    'string' => ['test-role', 'test-role'],
    'enum' => [TestRoleEnum::TestRole, TestRoleEnum::TestRole->value],
]);

it('throws an exception when a role with the given id does not exist', function () {
    expect(fn () => app(Role::class)::findById(456789, 'web'))
        ->toThrow(RoleDoesNotExist::class);
});

it('throws an exception when a permission of the wrong guard is passed in', function () {
    $permission = app(Permission::class)->findByName('wrong-guard-permission', 'admin');

    expect(fn () => $this->testUserRole->hasPermissionTo($permission))
        ->toThrow(GuardDoesNotMatch::class);
});

it('belongs to a guard', function () {
    $role = app(Role::class)->create(['name' => 'admin', 'guard_name' => 'admin']);

    expect($role->guard_name)->toEqual('admin');
});

it('belongs to the default guard by default', function () {
    expect($this->testUserRole->guard_name)->toEqual(
        $this->app['config']->get('auth.defaults.guard')
    );
});

it('can change role class on runtime', function () {
    $role = app(Role::class)->create(['name' => 'test-role-old']);
    expect($role)->not->toBeInstanceOf(RuntimeRole::class);

    $role->givePermissionTo('edit-articles');

    app('config')->set('permission.models.role', RuntimeRole::class);
    app()->bind(Role::class, RuntimeRole::class);
    app(PermissionRegistrar::class)->setRoleClass(RuntimeRole::class);

    $permission = app(Permission::class)->findByName('edit-articles');
    expect($permission->roles[0])->toBeInstanceOf(RuntimeRole::class);
    expect($permission->roles[0]->name)->toBe('test-role-old');

    $role = app(Role::class)->create(['name' => 'test-role']);
    expect($role)->toBeInstanceOf(RuntimeRole::class);

    $this->testUser->assignRole('test-role');
    expect($this->testUser->hasRole('test-role'))->toBeTrue();
    expect($this->testUser->roles[0])->toBeInstanceOf(RuntimeRole::class);
    expect($this->testUser->roles[0]->name)->toBe('test-role');
});

it('does not treat string "0" as empty when assigning role', function () {
    app(Role::class)->create(['name' => '0']);

    $this->testUser->assignRole('0');

    expect($this->testUser->hasRole('0'))->toBeTrue();
});

it('only returns users assigned in the current team', function () {
    $this->setUpTeams();

    $teamOneUser = User::create(['email' => 'role-team-one@test.com']);
    $teamTwoUser = User::create(['email' => 'role-team-two@test.com']);

    setPermissionsTeamId(1);
    $teamOneUser->assignRole($this->testUserRole);

    setPermissionsTeamId(2);
    $teamTwoUser->assignRole($this->testUserRole);
    $teamOneUser->assignRole($this->testUserRole);

    setPermissionsTeamId(1);
    expect($this->testUserRole->users->modelKeys())->toBe([$teamOneUser->getKey()])
        ->and($this->testUserRole->users()->count())->toBe(1);

    setPermissionsTeamId(2);
    expect($this->testUserRole->fresh()->users->modelKeys())
        ->toEqualCanonicalizing([$teamOneUser->getKey(), $teamTwoUser->getKey()]);
});

it('detaches users from all teams when deleting a role', function () {
    $this->setUpTeams();

    $teamOneUser = User::create(['email' => 'role-delete-team-one@test.com']);
    $teamTwoUser = User::create(['email' => 'role-delete-team-two@test.com']);

    setPermissionsTeamId(1);
    $teamOneUser->assignRole($this->testUserRole);

    setPermissionsTeamId(2);
    $teamTwoUser->assignRole($this->testUserRole);

    setPermissionsTeamId(1);
    $this->testUserRole->delete();

    expect(DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->count())->toBe(0);
});
