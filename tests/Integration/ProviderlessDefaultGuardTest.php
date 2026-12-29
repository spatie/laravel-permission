<?php

use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\Tests\TestSupport\TestModels\Admin;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

class SanctumGuardUser extends User
{
    protected $table = 'users';

    protected $guard_name = 'sanctum';
}

class SanctumGuardAdmin extends Admin
{
    protected $table = 'admins';

    protected $guard_name = 'sanctum';
}

beforeEach(function () {
    // Sanctum registers its guard without a provider, and `auth:sanctum` makes it the default guard.
    config()->set('auth.guards.sanctum', ['driver' => 'sanctum', 'provider' => null]);
});

it('gives new roles and permissions the guard users resolve to when the default guard has no provider', function () {
    config()->set('auth.defaults.guard', 'sanctum');

    $role = app(Role::class)->create(['name' => 'admin']);
    $permission = app(Permission::class)->create(['name' => 'manage-users']);
    $role->givePermissionTo($permission);

    $this->testUser->assignRole('admin');

    expect($role->guard_name)->toBe('web')
        ->and($permission->guard_name)->toBe('web')
        ->and($this->testUser->fresh()->can('manage-users'))->toBeTrue();
});

it('finds roles and permissions created outside the request when the default guard has no provider', function () {
    $role = app(Role::class)->create(['name' => 'admin']);
    app(Permission::class)->create(['name' => 'manage-users']);

    config()->set('auth.defaults.guard', 'sanctum');

    expect(app(Role::class)->findByName('admin')->is($role))->toBeTrue()
        ->and(app(Permission::class)->findByName('manage-users')->guard_name)->toBe('web')
        ->and(app(Role::class)->findOrCreate('admin')->is($role))->toBeTrue();
});

it('keeps the sanctum guard when the user model declares it', function () {
    config()->set('auth.providers.users.model', SanctumGuardUser::class);
    config()->set('auth.defaults.guard', 'sanctum');

    $role = app(Role::class)->create(['name' => 'admin']);
    $user = SanctumGuardUser::create(['email' => 'sanctum@example.com']);
    $user->assignRole('admin');

    expect($role->guard_name)->toBe('sanctum')
        ->and($user->fresh()->hasRole('admin'))->toBeTrue();
});

it('keeps the sanctum guard when another user model declares it', function () {
    config()->set('auth.providers.admins.model', SanctumGuardAdmin::class);
    config()->set('auth.defaults.guard', 'sanctum');

    $role = app(Role::class)->create(['name' => 'admin']);
    $admin = SanctumGuardAdmin::create(['email' => 'admin@example.com']);
    $admin->assignRole('admin');

    expect($role->guard_name)->toBe('sanctum')
        ->and($admin->fresh()->hasRole('admin'))->toBeTrue();
});

it('keeps an explicit guard name', function () {
    config()->set('auth.defaults.guard', 'sanctum');

    expect(app(Role::class)->create(['name' => 'admin', 'guard_name' => 'sanctum'])->guard_name)->toBe('sanctum')
        ->and(app(Role::class)->findByName('admin', 'sanctum')->guard_name)->toBe('sanctum')
        ->and(fn () => app(Role::class)->findByName('admin', 'web'))->toThrow(RoleDoesNotExist::class);
});

it('still finds roles and permissions that older versions created with the sanctum guard', function () {
    config()->set('auth.defaults.guard', 'sanctum');

    // Rows an API admin screen created before this change.
    $role = app(Role::class)->create(['name' => 'editor', 'guard_name' => 'sanctum']);
    $permission = app(Permission::class)->create(['name' => 'publish', 'guard_name' => 'sanctum']);

    expect(app(Role::class)->findByName('editor')->is($role))->toBeTrue()
        ->and(app(Role::class)->findById($role->getKey())->is($role))->toBeTrue()
        ->and(app(Role::class)->findOrCreate('editor')->is($role))->toBeTrue()
        ->and(app(Permission::class)->findByName('publish')->getKey())->toBe($permission->getKey())
        ->and(app(Permission::class)->findById($permission->getKey())->getKey())->toBe($permission->getKey())
        ->and(app(Permission::class)->findOrCreate('publish')->getKey())->toBe($permission->getKey())
        ->and(app(Role::class)->where('name', 'editor')->count())->toBe(1)
        ->and(app(Permission::class)->where('name', 'publish')->count())->toBe(1);
});

it('prefers the user guard when a role exists under both guards', function () {
    $webRole = app(Role::class)->create(['name' => 'editor']);
    app(Role::class)->create(['name' => 'editor', 'guard_name' => 'sanctum']);

    config()->set('auth.defaults.guard', 'sanctum');

    expect(app(Role::class)->findByName('editor')->is($webRole))->toBeTrue();
});

it('does not fall back to another guard when the default guard has a provider', function () {
    app(Role::class)->create(['name' => 'editor', 'guard_name' => 'sanctum']);

    expect(fn () => app(Role::class)->findByName('editor'))->toThrow(RoleDoesNotExist::class);
});

it('uses the default guard when it has a provider', function () {
    config()->set('auth.defaults.guard', 'api');

    expect(app(Role::class)->create(['name' => 'admin'])->guard_name)->toBe('api');
});

it('falls back to the user guard when the default guard is not defined', function () {
    config()->set('auth.defaults.guard', 'missing');

    expect(app(Role::class)->create(['name' => 'admin'])->guard_name)->toBe('web');
});
