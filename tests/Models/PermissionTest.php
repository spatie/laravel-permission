<?php

use Illuminate\Support\Facades\DB;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Exceptions\PermissionAlreadyExists;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;
use Spatie\Permission\Tests\Models\TestPermissionEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

it('gets user models using with', function () {
    $this->testUser->givePermissionTo($this->testUserPermission);

    $permission = app(Permission::class)::with('users')
        ->where($this->testUserPermission->getKeyName(), $this->testUserPermission->getKey())
        ->first();

    expect($this->testUserPermission->getKey())->toEqual($permission->getKey());
    expect($permission->users)->toHaveCount(1);
    expect($this->testUser->id)->toEqual($permission->users[0]->id);
});

it('can be created', function (string|BackedEnum $name, string $expected) {
    $permission = app(Permission::class)->create(['name' => $name]);
    expect($permission->name)->toEqual($expected);
})->with([
    'string' => ['test-permission', 'test-permission'],
    'enum' => [TestPermissionEnum::TestPermission, TestPermissionEnum::TestPermission->value],
]);

it('can find by name', function (string|BackedEnum $name, string $expected) {
    app(Permission::class)->create(['name' => $name]);
    $permission = app(Permission::class)->findByName($name);
    expect($permission->name)->toEqual($expected);
})->with([
    'string' => ['test-permission', 'test-permission'],
    'enum' => [TestPermissionEnum::TestPermission, TestPermissionEnum::TestPermission->value],
]);

it('can find or create by name', function (string|BackedEnum $name, string $expected) {
    $permission = app(Permission::class)->findOrCreate($name);
    expect($permission->name)->toEqual($expected);
})->with([
    'string' => ['test-permission', 'test-permission'],
    'enum' => [TestPermissionEnum::TestPermission, TestPermissionEnum::TestPermission->value],
]);

it('throws an exception when the permission already exists', function (string|BackedEnum $name) {
    app(Permission::class)->create(['name' => $name]);
    expect(fn () => app(Permission::class)->create(['name' => $name]))
        ->toThrow(PermissionAlreadyExists::class);
})->with([
    'string' => ['test-permission'],
    'enum' => [TestPermissionEnum::TestPermission],
]);

it('belongs to a guard', function () {
    $permission = app(Permission::class)->create(['name' => 'can-edit', 'guard_name' => 'admin']);

    expect($permission->guard_name)->toEqual('admin');
});

it('belongs to the default guard by default', function () {
    expect($this->testUserPermission->guard_name)->toEqual(
        $this->app['config']->get('auth.defaults.guard')
    );
});

it('has user models of the right class', function () {
    $this->testAdmin->givePermissionTo($this->testAdminPermission);

    $this->testUser->givePermissionTo($this->testUserPermission);

    expect($this->testUserPermission->users)->toHaveCount(1);
    expect($this->testUserPermission->users->first()->is($this->testUser))->toBeTrue();
    expect($this->testUserPermission->users->first())->toBeInstanceOf(User::class);
});

it('is retrievable by id', function () {
    $permission_by_id = app(Permission::class)->findById($this->testUserPermission->id);

    expect($permission_by_id->id)->toEqual($this->testUserPermission->id);
});

it('can delete hydrated permissions', function () {
    $this->reloadPermissions();

    $permission = app(Permission::class)->findByName($this->testUserPermission->name);
    $permission->delete();

    expect(app(Permission::class)->where($this->testUserPermission->getKeyName(), $this->testUserPermission->getKey())->get())->toHaveCount(0);
});

it('does not treat string "0" as empty when giving permission', function () {
    app(Permission::class)->create(['name' => '0']);

    $this->testUser->givePermissionTo('0');

    expect($this->testUser->hasPermissionTo('0'))->toBeTrue();
});

it('only returns users assigned in the current team', function () {
    $this->setUpTeams();

    $teamOneUser = User::create(['email' => 'permission-team-one@test.com']);
    $teamTwoUser = User::create(['email' => 'permission-team-two@test.com']);

    setPermissionsTeamId(1);
    $teamOneUser->givePermissionTo($this->testUserPermission);

    setPermissionsTeamId(2);
    $teamTwoUser->givePermissionTo($this->testUserPermission);
    $teamOneUser->givePermissionTo($this->testUserPermission);

    setPermissionsTeamId(1);
    expect($this->testUserPermission->users->modelKeys())->toBe([$teamOneUser->getKey()])
        ->and($this->testUserPermission->users()->count())->toBe(1);

    setPermissionsTeamId(2);
    expect($this->testUserPermission->fresh()->users->modelKeys())
        ->toEqualCanonicalizing([$teamOneUser->getKey(), $teamTwoUser->getKey()]);
});

it('detaches users from all teams when deleting a permission', function () {
    $this->setUpTeams();

    $teamOneUser = User::create(['email' => 'permission-delete-team-one@test.com']);
    $teamTwoUser = User::create(['email' => 'permission-delete-team-two@test.com']);

    setPermissionsTeamId(1);
    $teamOneUser->givePermissionTo($this->testUserPermission);

    setPermissionsTeamId(2);
    $teamTwoUser->givePermissionTo($this->testUserPermission);

    setPermissionsTeamId(1);
    $this->testUserPermission->delete();

    expect(DB::table(Config::modelHasPermissionsTable())
        ->where(app(PermissionRegistrar::class)->pivotPermission, $this->testUserPermission->getKey())
        ->count())->toBe(0);
});
