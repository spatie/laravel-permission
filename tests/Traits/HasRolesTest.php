<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Contracts\Role;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Exceptions\GuardDoesNotMatch;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Tests\TestSupport\TestModels\Admin;
use Spatie\Permission\Tests\TestSupport\TestModels\SoftDeletingUser;
use Spatie\Permission\Tests\TestSupport\TestModels\TestRoleIdEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\TestRolePermissionsEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\User;
use Spatie\Permission\Tests\TestSupport\TestModels\UserWithoutHasRoles;
use Spatie\Permission\Traits\HasRoles;

class HasRolesCustomPivot extends MorphPivot {}

class HasRolesCustomPivotUser extends UserWithoutHasRoles
{
    use HasRoles {
        roles as traitRoles;
    }

    public function roles(): BelongsToMany
    {
        return $this->traitRoles()->using(HasRolesCustomPivot::class);
    }
}

it('can determine that the user does not have a role', function () {
    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    $role = app(Role::class)->findOrCreate('testRoleInWebGuard', 'web');

    expect($this->testUser->hasRole($role))->toBeFalse();

    $this->testUser->assignRole($role);
    expect($this->testUser->hasRole($role))->toBeTrue();
    expect($this->testUser->hasRole($role->name))->toBeTrue();
    expect($this->testUser->hasRole($role->name, $role->guard_name))->toBeTrue();
    expect($this->testUser->hasRole([$role->name, 'fakeRole'], $role->guard_name))->toBeTrue();
    expect($this->testUser->hasRole($role->getKey(), $role->guard_name))->toBeTrue();
    expect($this->testUser->hasRole([$role->getKey(), 'fakeRole'], $role->guard_name))->toBeTrue();

    expect($this->testUser->hasRole($role->name, 'fakeGuard'))->toBeFalse();
    expect($this->testUser->hasRole([$role->name, 'fakeRole'], 'fakeGuard'))->toBeFalse();
    expect($this->testUser->hasRole($role->getKey(), 'fakeGuard'))->toBeFalse();
    expect($this->testUser->hasRole([$role->getKey(), 'fakeRole'], 'fakeGuard'))->toBeFalse();

    $role = app(Role::class)->findOrCreate('testRoleInWebGuard2', 'web');
    expect($this->testUser->hasRole($role))->toBeFalse();
});

it('can assign and remove a role using enums', function () {
    $enum1 = TestRolePermissionsEnum::UserManager;
    $enum2 = TestRolePermissionsEnum::Writer;
    $enum3 = TestRolePermissionsEnum::CastedEnum1;
    $enum4 = TestRolePermissionsEnum::CastedEnum2;

    app(Role::class)->findOrCreate($enum1->value, 'web');
    app(Role::class)->findOrCreate($enum2->value, 'web');
    app(Role::class)->findOrCreate($enum3->value, 'web');
    app(Role::class)->findOrCreate($enum4->value, 'web');

    expect($this->testUser->hasRole($enum1))->toBeFalse();
    expect($this->testUser->hasRole($enum2))->toBeFalse();
    expect($this->testUser->hasRole($enum3))->toBeFalse();
    expect($this->testUser->hasRole($enum4))->toBeFalse();
    expect($this->testUser->hasRole('user-manager'))->toBeFalse();
    expect($this->testUser->hasRole('writer'))->toBeFalse();
    expect($this->testUser->hasRole('casted_enum-1'))->toBeFalse();
    expect($this->testUser->hasRole('casted_enum-2'))->toBeFalse();

    $this->testUser->assignRole($enum1);
    $this->testUser->assignRole($enum2);
    $this->testUser->assignRole($enum3);
    $this->testUser->assignRole($enum4);

    expect($this->testUser->hasRole($enum1))->toBeTrue();
    expect($this->testUser->hasRole($enum2))->toBeTrue();
    expect($this->testUser->hasRole($enum3))->toBeTrue();
    expect($this->testUser->hasRole($enum4))->toBeTrue();

    expect($this->testUser->hasRole([$enum1, 'writer']))->toBeTrue();
    expect($this->testUser->hasRole([$enum3, 'casted_enum-2']))->toBeTrue();

    expect($this->testUser->hasAllRoles([$enum1, $enum2, $enum3, $enum4]))->toBeTrue();
    expect($this->testUser->hasAllRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2']))->toBeTrue();
    expect($this->testUser->hasAllRoles([$enum1, $enum2, $enum3, $enum4, 'not exist']))->toBeFalse();
    expect($this->testUser->hasAllRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2', 'not exist']))->toBeFalse();

    expect($this->testUser->hasExactRoles([$enum4, $enum3, $enum2, $enum1]))->toBeTrue();
    expect($this->testUser->hasExactRoles(['user-manager', 'writer', 'casted_enum-1', 'casted_enum-2']))->toBeTrue();

    $this->testUser->removeRole($enum1);

    expect($this->testUser->hasRole($enum1))->toBeFalse();
});

it('can check a role using int backed enums', function () {
    $enum1 = TestRoleIdEnum::TestRole;
    $enum2 = TestRoleIdEnum::TestRole2;

    $this->testUser->assignRole($enum1);

    expect($this->testUser->hasRole($enum1))->toBeTrue();
    expect($this->testUser->hasRole($enum1, 'web'))->toBeTrue();
    expect($this->testUser->hasRole($enum1, 'admin'))->toBeFalse();
    expect($this->testUser->hasRole($enum2))->toBeFalse();
    expect($this->testUser->hasAnyRole($enum2, $enum1))->toBeTrue();
    expect($this->testUser->hasAllRoles($enum1))->toBeTrue();
    expect($this->testUser->hasAllRoles([$enum1, 'testRole']))->toBeTrue();
    expect($this->testUser->hasAllRoles([$enum1, $enum2]))->toBeFalse();
    expect($this->testUser->hasAllRoles([$enum1], 'admin'))->toBeFalse();
    expect($this->testUser->hasExactRoles($enum1))->toBeTrue();
    expect($this->testUser->hasExactRoles([$enum1]))->toBeTrue();

    $this->testUser->assignRole($enum2);

    expect($this->testUser->hasAllRoles([$enum1, $enum2]))->toBeTrue();
    expect($this->testUser->hasExactRoles([$enum2, $enum1]))->toBeTrue();
});

it('can scope a role using enums', function () {
    $enum1 = TestRolePermissionsEnum::UserManager;
    $enum2 = TestRolePermissionsEnum::Writer;
    $role1 = app(Role::class)->findOrCreate($enum1->value, 'web');
    $role2 = app(Role::class)->findOrCreate($enum2->value, 'web');

    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);

    // assign only one user to a role
    $user2->assignRole($enum1);
    expect($user2->hasRole($enum1))->toBeTrue();
    expect($user2->hasRole($enum2))->toBeFalse();

    $scopedUsers1 = User::role($enum1)->get();
    $scopedUsers2 = User::role($enum2)->get();
    $scopedUsers3 = User::withoutRole($enum2)->get();

    expect($scopedUsers1->count())->toEqual(1);
    expect($scopedUsers2->count())->toEqual(0);
    expect($scopedUsers3->count())->toEqual(3);
});

it('can convert pipe strings to arrays, stripping only matched surrounding quotes', function () {
    $convert = function (string $pipeString) {
        $method = new ReflectionMethod($this->testUser, 'convertPipeToArray');

        return $method->invoke($this->testUser, $pipeString);
    };

    // Unquoted input splits on the pipe.
    expect($convert('writer|admin'))->toBe(['writer', 'admin']);

    // Matched surrounding quotes are stripped before splitting.
    expect($convert("'writer|admin'"))->toBe(['writer', 'admin']);
    expect($convert('"writer|admin"'))->toBe(['writer', 'admin']);

    // Mismatched quotes (leading quote only) must NOT be stripped: the leading
    // quote is part of the first value. The previous self-comparison bug made
    // this guard dead and incorrectly stripped the quote.
    expect($convert("'writer|admin"))->toBe(["'writer", 'admin']);

    // Matching surrounding characters that aren't quotes must NOT be stripped.
    expect($convert('xwriter|adminx'))->toBe(['xwriter', 'adminx']);

    // Very short strings are just stripped of pipes and returned as a single value.
    expect($convert('a|'))->toBe(['a']);
    expect($convert('|'))->toBe(['']);
});

it('can check exact roles using a pipe-delimited string', function () {
    $this->testUser->assignRole('testRole', 'testRole2');

    expect($this->testUser->hasExactRoles('testRole|testRole2'))->toBeTrue();
    expect($this->testUser->hasExactRoles('testRole|testRole2|testRole3'))->toBeFalse();
});

it('can assign and remove a role', function () {
    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    $this->testUser->assignRole('testRole');

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    $this->testUser->removeRole('testRole');

    expect($this->testUser->hasRole('testRole'))->toBeFalse();
});

it('can remove a role when using a custom pivot class without teams', function () {
    config()->set('auth.providers.users.model', HasRolesCustomPivotUser::class);

    $user = HasRolesCustomPivotUser::create(['email' => 'custom-pivot-without-teams@test.com']);

    $user->assignRole('testRole', 'testRole2');

    expect($user->getRoleNames()->sort()->values())
        ->toEqual(collect(['testRole', 'testRole2']));

    $user->removeRole('testRole');

    expect($user->getRoleNames()->sort()->values())
        ->toEqual(collect(['testRole2']));

    $user->syncRoles([]);

    expect($user->getRoleNames())->toBeEmpty();
});

it('removes a role and returns roles', function () {
    $this->testUser->assignRole('testRole');

    $this->testUser->assignRole('testRole2');

    expect($this->testUser->hasRole(['testRole', 'testRole2']))->toBeTrue();

    $roles = $this->testUser->removeRole('testRole');

    expect($roles->hasRole('testRole'))->toBeFalse();

    expect($roles->hasRole('testRole2'))->toBeTrue();
});

it('can assign and remove a role on a permission', function () {
    $this->testUserPermission->assignRole('testRole');

    expect($this->testUserPermission->hasRole('testRole'))->toBeTrue();

    $this->testUserPermission->removeRole('testRole');

    expect($this->testUserPermission->hasRole('testRole'))->toBeFalse();
});

it('can assign and remove a role using an object', function () {
    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->hasRole($this->testUserRole))->toBeTrue();

    $this->testUser->removeRole($this->testUserRole);

    expect($this->testUser->hasRole($this->testUserRole))->toBeFalse();
});

it('can assign and remove a role using an id', function () {
    $this->testUser->assignRole($this->testUserRole->getKey());

    expect($this->testUser->hasRole($this->testUserRole))->toBeTrue();

    $this->testUser->removeRole($this->testUserRole->getKey());

    expect($this->testUser->hasRole($this->testUserRole))->toBeFalse();
});

it('can assign and remove multiple roles at once', function () {
    $this->testUser->assignRole($this->testUserRole->getKey(), 'testRole2');

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();

    $this->testUser->removeRole($this->testUserRole->getKey(), 'testRole2');

    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    expect($this->testUser->hasRole('testRole2'))->toBeFalse();
});

it('can assign and remove multiple roles using an array', function () {
    $this->testUser->assignRole([$this->testUserRole->getKey(), 'testRole2']);

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();

    $this->testUser->removeRole([$this->testUserRole->getKey(), 'testRole2']);

    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    expect($this->testUser->hasRole('testRole2'))->toBeFalse();
});

it('does not remove already associated roles when assigning new roles', function () {
    $this->testUser->assignRole($this->testUserRole->getKey());

    $this->testUser->assignRole('testRole2');

    expect($this->testUser->fresh()->hasRole('testRole'))->toBeTrue();
});

it('does not throw an exception when assigning a role that is already assigned', function () {
    $this->testUser->assignRole($this->testUserRole->getKey());

    $this->testUser->assignRole($this->testUserRole->getKey());

    expect($this->testUser->fresh()->hasRole('testRole'))->toBeTrue();
});

it('throws an exception when assigning a role that does not exist', function () {
    expect(fn () => $this->testUser->assignRole('evil-emperor'))->toThrow(RoleDoesNotExist::class);
});

it('can only assign roles from the correct guard', function () {
    expect(fn () => $this->testUser->assignRole('testAdminRole'))->toThrow(RoleDoesNotExist::class);
});

it('throws an exception when assigning a role from a different guard', function () {
    expect(fn () => $this->testUser->assignRole($this->testAdminRole))->toThrow(GuardDoesNotMatch::class);
});

it('ignores null roles when syncing', function () {
    $this->testUser->assignRole('testRole');

    $this->testUser->syncRoles('testRole2', null);

    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();
});

it('can sync roles from a string', function () {
    $this->testUser->assignRole('testRole');

    $this->testUser->syncRoles('testRole2');

    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();
});

it('can sync roles from a string on a permission', function () {
    $this->testUserPermission->assignRole('testRole');

    $this->testUserPermission->syncRoles('testRole2');

    expect($this->testUserPermission->hasRole('testRole'))->toBeFalse();

    expect($this->testUserPermission->hasRole('testRole2'))->toBeTrue();
});

it('can avoid sync duplicated roles', function () {
    $this->testUser->syncRoles('testRole', 'testRole', 'testRole2');

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();
});

it('can avoid detach on role that does not exist sync', function () {
    $this->testUser->syncRoles('testRole');

    expect(fn () => $this->testUser->syncRoles('role-does-not-exist'))->toThrow(RoleDoesNotExist::class);

    expect($this->testUser->hasRole('testRole'))->toBeTrue();
    expect($this->testUser->hasRole('role-does-not-exist'))->toBeFalse();
});

it('can sync multiple roles', function () {
    $this->testUser->syncRoles('testRole', 'testRole2');

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();
});

it('can sync multiple roles from an array', function () {
    $this->testUser->syncRoles(['testRole', 'testRole2']);

    expect($this->testUser->hasRole('testRole'))->toBeTrue();

    expect($this->testUser->hasRole('testRole2'))->toBeTrue();
});

it('will remove all roles when an empty array is passed to sync roles', function () {
    $this->testUser->assignRole('testRole');

    $this->testUser->assignRole('testRole2');

    $this->testUser->syncRoles([]);

    expect($this->testUser->hasRole('testRole'))->toBeFalse();

    expect($this->testUser->hasRole('testRole2'))->toBeFalse();
});

it('sync roles error does not detach roles', function () {
    $this->testUser->assignRole('testRole');

    expect(fn () => $this->testUser->syncRoles('testRole2', 'role-that-does-not-exist'))->toThrow(RoleDoesNotExist::class);

    expect($this->testUser->fresh()->hasRole('testRole'))->toBeTrue();
});

it('will sync roles to a model that is not persisted', function () {
    $user = new User(['email' => 'test@user.com']);
    $user->syncRoles([$this->testUserRole]);
    $user->save();
    $user->save(); // test save same model twice

    expect($user->hasRole($this->testUserRole))->toBeTrue();

    $user->syncRoles([$this->testUserRole]);
    expect($user->hasRole($this->testUserRole))->toBeTrue();
    expect($user->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('does not run unnecessary sqls when assigning new roles', function () {
    $role2 = app(Role::class)->where('name', ['testRole2'])->first();

    DB::enableQueryLog();
    $this->testUser->syncRoles($this->testUserRole, $role2);
    DB::disableQueryLog();

    $necessaryQueriesCount = 2;

    // Teams reloads relation, adding an extra query
    if (app(PermissionRegistrar::class)->teams) {
        $necessaryQueriesCount++;
    }

    expect(DB::getQueryLog())->toHaveCount($necessaryQueriesCount);
});

it('calling syncRoles before saving object doesnt interfere with other objects', function () {
    $user = new User(['email' => 'test@user.com']);
    $user->syncRoles('testRole');
    $user->save();

    $user2 = new User(['email' => 'admin@user.com']);
    $user2->syncRoles('testRole2');

    DB::enableQueryLog();
    $user2->save();
    DB::disableQueryLog();

    expect($user->fresh()->hasRole('testRole'))->toBeTrue();
    expect($user->fresh()->hasRole('testRole2'))->toBeFalse();

    expect($user2->fresh()->hasRole('testRole2'))->toBeTrue();
    expect($user2->fresh()->hasRole('testRole'))->toBeFalse();
    expect(count(DB::getQueryLog()))->toBe(3);
});

it('calling assignRole before saving object doesnt interfere with other objects', function () {
    $user = new User(['email' => 'test@user.com']);
    $user->assignRole('testRole');
    $user->save();

    $admin_user = new User(['email' => 'admin@user.com']);
    $admin_user->assignRole('testRole2');

    DB::enableQueryLog();
    $admin_user->save();
    DB::disableQueryLog();

    expect($user->fresh()->hasRole('testRole'))->toBeTrue();
    expect($user->fresh()->hasRole('testRole2'))->toBeFalse();

    expect($admin_user->fresh()->hasRole('testRole2'))->toBeTrue();
    expect($admin_user->fresh()->hasRole('testRole'))->toBeFalse();
    expect(count(DB::getQueryLog()))->toBe(3);
});

it('can assign the same role twice before saving the model', function () {
    $user = new User(['email' => 'test@user.com']);
    $user->assignRole('testRole');
    $user->assignRole('testRole');
    $user->save();

    expect($user->fresh()->hasRole('testRole'))->toBeTrue()
        ->and(DB::table('model_has_roles')
            ->where(config('permission.column_names.model_morph_key'), $user->id)
            ->count())->toBe(1);
});

it('throws an exception when syncing a role from another guard', function () {
    expect(fn () => $this->testUser->syncRoles('testRole', 'testAdminRole'))->toThrow(RoleDoesNotExist::class);

    expect(fn () => $this->testUser->syncRoles('testRole', $this->testAdminRole))->toThrow(GuardDoesNotMatch::class);
});

it('deletes pivot table entries when deleting models', function () {
    $user = User::create(['email' => 'user@test.com']);

    $user->assignRole('testRole');
    $user->givePermissionTo('edit-articles');

    $this->assertDatabaseHas('model_has_permissions', [config('permission.column_names.model_morph_key') => $user->id]);
    $this->assertDatabaseHas('model_has_roles', [config('permission.column_names.model_morph_key') => $user->id]);

    $user->delete();

    $this->assertDatabaseMissing('model_has_permissions', [config('permission.column_names.model_morph_key') => $user->id]);
    $this->assertDatabaseMissing('model_has_roles', [config('permission.column_names.model_morph_key') => $user->id]);
});

it('can scope users using a string', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole2');

    $scopedUsers = User::role('testRole')->get();

    expect($scopedUsers->count())->toEqual(1);
});

it('can withoutscope users using a string', function () {
    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole2');
    $user3->assignRole('testRole2');

    $scopedUsers = User::withoutRole('testRole2')->get();

    expect($scopedUsers->count())->toEqual(1);
});

it('can scope users using an array', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');

    $scopedUsers1 = User::role([$this->testUserRole])->get();
    $scopedUsers2 = User::role(['testRole', 'testRole2'])->get();

    expect($scopedUsers1->count())->toEqual(1);
    expect($scopedUsers2->count())->toEqual(2);
});

it('can withoutscope users using an array', function () {
    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');
    $user3->assignRole('testRole2');

    $scopedUsers1 = User::withoutRole([$this->testUserRole])->get();
    $scopedUsers2 = User::withoutRole([$this->testUserRole->name, 'testRole2'])->get();

    expect($scopedUsers1->count())->toEqual(2);
    expect($scopedUsers2->count())->toEqual(0);
});

it('can scope users using an array of ids and names', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');

    $firstAssignedRoleName = $this->testUserRole->name;
    $secondAssignedRoleId = app(Role::class)->findByName('testRole2')->getKey();

    $scopedUsers = User::role([$firstAssignedRoleName, $secondAssignedRoleId])->get();

    expect($scopedUsers->count())->toEqual(2);
});

it('can withoutscope users using an array of ids and names', function () {
    app(Role::class)->create(['name' => 'testRole3']);

    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');
    $user3->assignRole('testRole2');

    $firstAssignedRoleName = $this->testUserRole->name;
    $unassignedRoleId = app(Role::class)->findByName('testRole3')->getKey();

    $scopedUsers = User::withoutRole([$firstAssignedRoleName, $unassignedRoleId])->get();

    expect($scopedUsers->count())->toEqual(2);
});

it('can scope users using a collection', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');

    $scopedUsers1 = User::role([$this->testUserRole])->get();
    $scopedUsers2 = User::role(collect(['testRole', 'testRole2']))->get();

    expect($scopedUsers1->count())->toEqual(1);
    expect($scopedUsers2->count())->toEqual(2);
});

it('can withoutscope users using a collection', function () {
    app(Role::class)->create(['name' => 'testRole3']);

    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole');
    $user3->assignRole('testRole2');

    $scopedUsers1 = User::withoutRole([$this->testUserRole])->get();
    $scopedUsers2 = User::withoutRole(collect(['testRole', 'testRole3']))->get();

    expect($scopedUsers1->count())->toEqual(1);
    expect($scopedUsers2->count())->toEqual(1);
});

it('can scope users using an object', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');

    $scopedUsers1 = User::role($this->testUserRole)->get();
    $scopedUsers2 = User::role([$this->testUserRole])->get();
    $scopedUsers3 = User::role(collect([$this->testUserRole]))->get();

    expect($scopedUsers1->count())->toEqual(1);
    expect($scopedUsers2->count())->toEqual(1);
    expect($scopedUsers3->count())->toEqual(1);
});

it('can withoutscope users using an object', function () {
    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole($this->testUserRole);
    $user2->assignRole('testRole2');
    $user3->assignRole('testRole2');

    $scopedUsers1 = User::withoutRole($this->testUserRole)->get();
    $scopedUsers2 = User::withoutRole([$this->testUserRole])->get();
    $scopedUsers3 = User::withoutRole(collect([$this->testUserRole]))->get();

    expect($scopedUsers1->count())->toEqual(2);
    expect($scopedUsers2->count())->toEqual(2);
    expect($scopedUsers3->count())->toEqual(2);
});

it('can scope against a specific guard', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole2');

    $scopedUsers1 = User::role('testRole', 'web')->get();

    expect($scopedUsers1->count())->toEqual(1);

    $user3 = Admin::create(['email' => 'user3@test.com']);
    $user4 = Admin::create(['email' => 'user4@test.com']);
    $user5 = Admin::create(['email' => 'user5@test.com']);
    $testAdminRole2 = app(Role::class)->create(['name' => 'testAdminRole2', 'guard_name' => 'admin']);
    $user3->assignRole($this->testAdminRole);
    $user4->assignRole($this->testAdminRole);
    $user5->assignRole($testAdminRole2);
    $scopedUsers2 = Admin::role('testAdminRole', 'admin')->get();
    $scopedUsers3 = Admin::role('testAdminRole2', 'admin')->get();

    expect($scopedUsers2->count())->toEqual(2);
    expect($scopedUsers3->count())->toEqual(1);
});

it('can withoutscope against a specific guard', function () {
    User::all()->each(fn ($item) => $item->delete());
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole2');
    $user3->assignRole('testRole2');

    $scopedUsers1 = User::withoutRole('testRole', 'web')->get();

    expect($scopedUsers1->count())->toEqual(2);

    Admin::all()->each(fn ($item) => $item->delete());
    $user4 = Admin::create(['email' => 'user4@test.com']);
    $user5 = Admin::create(['email' => 'user5@test.com']);
    $user6 = Admin::create(['email' => 'user6@test.com']);
    $testAdminRole2 = app(Role::class)->create(['name' => 'testAdminRole2', 'guard_name' => 'admin']);
    $user4->assignRole($this->testAdminRole);
    $user5->assignRole($this->testAdminRole);
    $user6->assignRole($testAdminRole2);
    $scopedUsers2 = Admin::withoutRole('testAdminRole', 'admin')->get();
    $scopedUsers3 = Admin::withoutRole('testAdminRole2', 'admin')->get();

    expect($scopedUsers2->count())->toEqual(1);
    expect($scopedUsers3->count())->toEqual(2);
});

it('throws an exception when trying to scope a role from another guard', function () {
    expect(fn () => User::role('testAdminRole')->get())->toThrow(RoleDoesNotExist::class);
});

it('throws an exception when trying to call withoutscope on a role from another guard', function () {
    expect(fn () => User::withoutRole('testAdminRole')->get())->toThrow(RoleDoesNotExist::class);
});

it('throws an exception when trying to scope a non existing role', function () {
    expect(fn () => User::role('role not defined')->get())->toThrow(RoleDoesNotExist::class);
});

it('throws an exception when trying to use withoutscope on a non existing role', function () {
    expect(fn () => User::withoutRole('role not defined')->get())->toThrow(RoleDoesNotExist::class);
});

it('can determine that a user has one of the given roles', function () {
    $roleModel = app(Role::class);

    $roleModel->create(['name' => 'second role']);

    expect($this->testUser->hasRole($roleModel->all()))->toBeFalse();

    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->hasRole($roleModel->all()))->toBeTrue();

    expect($this->testUser->hasAnyRole($roleModel->all()))->toBeTrue();

    expect($this->testUser->hasAnyRole('testRole'))->toBeTrue();

    expect($this->testUser->hasAnyRole('role does not exist'))->toBeFalse();

    expect($this->testUser->hasAnyRole(['testRole']))->toBeTrue();

    expect($this->testUser->hasAnyRole(['testRole', 'role does not exist']))->toBeTrue();

    expect($this->testUser->hasAnyRole(['role does not exist']))->toBeFalse();

    expect($this->testUser->hasAnyRole('testRole', 'role does not exist'))->toBeTrue();
});

it('can determine that a user has one of the roles in a support collection', function (bool $customModels) {
    if ($customModels) {
        $this->setUpCustomModels();
    }

    $writer = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value]);
    $collections = [
        collect(['role does not exist', 'testRole']),
        collect([$this->testAdminRole->getKey(), $this->testUserRole->getKey()]),
        collect([TestRolePermissionsEnum::Writer]),
        collect([$this->testUserRole->fresh()]),
        collect(['missing' => 'role does not exist', 'assigned' => $this->testUserRole->fresh()]),
    ];

    foreach ($collections as $roles) {
        expect($this->testUser->hasRole($roles))->toBeFalse();
    }

    $this->testUser->assignRole($this->testUserRole, $writer);

    foreach ($collections as $roles) {
        expect($this->testUser->hasRole($roles))->toBeTrue();
        expect($this->testUser->hasRole($roles, 'web'))->toBeTrue();
        expect($this->testUser->hasRole($roles, 'admin'))->toBeFalse();
        expect($this->testUser->hasAnyRole($roles))->toBeTrue();
    }

    expect($this->testUser->hasRole(collect()))->toBeFalse();
    expect($this->testUser->hasAnyRole(collect()))->toBeFalse();
    expect($this->testUser->hasRole(collect(['role does not exist'])))->toBeFalse();
    expect($this->testUser->hasRole(collect([$this->testAdminRole])))->toBeFalse();
})->with(['default models' => false, 'custom UUID models' => true]);

it('distinguishes same-named roles on different guards in collections', function () {
    $webRole = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value, 'guard_name' => 'web']);
    $apiRole = app(Role::class)->create(['name' => TestRolePermissionsEnum::Writer->value, 'guard_name' => 'api']);

    $this->testUser->assignRole($apiRole);

    $collections = [
        collect([$apiRole->name]),
        collect([TestRolePermissionsEnum::Writer]),
        collect([$apiRole->getKey()]),
        collect([$apiRole->fresh()]),
        $apiRole->newCollection([$apiRole->fresh()]),
    ];

    foreach ($collections as $roles) {
        expect($this->testUser->hasRole($roles))->toBeTrue();
        expect($this->testUser->hasRole($roles, 'api'))->toBeTrue();
        expect($this->testUser->hasRole($roles, 'web'))->toBeFalse();
    }

    expect($this->testUser->hasRole(collect([$webRole])))->toBeFalse();
    expect($this->testUser->hasRole($webRole->newCollection([$webRole])))->toBeFalse();
});

it('can determine that a user has all of the given roles', function () {
    $roleModel = app(Role::class);

    expect($this->testUser->hasAllRoles($roleModel->first()))->toBeFalse();

    expect($this->testUser->hasAllRoles('testRole'))->toBeFalse();

    expect($this->testUser->hasAllRoles($roleModel->all()))->toBeFalse();

    $roleModel->create(['name' => 'second role']);

    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->hasAllRoles('testRole'))->toBeTrue();
    expect($this->testUser->hasAllRoles('testRole', 'web'))->toBeTrue();
    expect($this->testUser->hasAllRoles('testRole', 'fakeGuard'))->toBeFalse();

    expect($this->testUser->hasAllRoles(['testRole', 'second role']))->toBeFalse();
    expect($this->testUser->hasAllRoles(['testRole', 'second role'], 'web'))->toBeFalse();

    $this->testUser->assignRole('second role');

    expect($this->testUser->hasAllRoles(['testRole', 'second role']))->toBeTrue();
    expect($this->testUser->hasAllRoles(['testRole', 'second role'], 'web'))->toBeTrue();
    expect($this->testUser->hasAllRoles(['testRole', 'second role'], 'fakeGuard'))->toBeFalse();
});

it('can determine that a user has exact all of the given roles', function () {
    $roleModel = app(Role::class);

    expect($this->testUser->hasExactRoles($roleModel->first()))->toBeFalse();

    expect($this->testUser->hasExactRoles('testRole'))->toBeFalse();

    expect($this->testUser->hasExactRoles($roleModel->all()))->toBeFalse();

    $roleModel->create(['name' => 'second role']);

    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->hasExactRoles('testRole'))->toBeTrue();
    expect($this->testUser->hasExactRoles('testRole', 'web'))->toBeTrue();
    expect($this->testUser->hasExactRoles('testRole', 'fakeGuard'))->toBeFalse();

    expect($this->testUser->hasExactRoles(['testRole', 'second role']))->toBeFalse();
    expect($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'))->toBeFalse();

    $this->testUser->assignRole('second role');

    expect($this->testUser->hasExactRoles(['testRole', 'second role']))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', 'second role'], 'fakeGuard'))->toBeFalse();

    $roleModel->create(['name' => 'third role']);
    $this->testUser->assignRole('third role');

    expect($this->testUser->hasExactRoles(['testRole', 'second role']))->toBeFalse();
    expect($this->testUser->hasExactRoles(['testRole', 'second role'], 'web'))->toBeFalse();
    expect($this->testUser->hasExactRoles(['testRole', 'second role'], 'fakeGuard'))->toBeFalse();
    expect($this->testUser->hasExactRoles(['testRole', 'second role', 'third role']))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', 'second role', 'third role'], 'web'))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', 'second role', 'third role'], 'fakeGuard'))->toBeFalse();
});

it('only counts roles of the given guard when checking exact roles', function (array|string $roles, ?string $guard, bool $expected) {
    app(Role::class)->create(['name' => 'apiRole', 'guard_name' => 'api']);

    $this->testUser->assignRole('testRole');
    $this->testUser->assignRole(app(Role::class)->findByName('apiRole', 'api'));

    expect($this->testUser->hasExactRoles($roles, $guard))->toBe($expected);
})->with([
    'web role on web guard' => ['testRole', 'web', true],
    'api role on api guard' => ['apiRole', 'api', true],
    'both roles without guard' => [['testRole', 'apiRole'], null, true],
    'one role without guard' => ['testRole', null, false],
    'both roles on web guard' => [['testRole', 'apiRole'], 'web', false],
    'api role on web guard' => ['apiRole', 'web', false],
    'web role on unknown guard' => ['testRole', 'fakeGuard', false],
]);

it('can determine that a user does not have a role from another guard', function () {
    expect($this->testUser->hasRole('testAdminRole'))->toBeFalse();

    expect($this->testUser->hasRole($this->testAdminRole))->toBeFalse();

    $this->testUser->assignRole('testRole');

    expect($this->testUser->hasAnyRole(['testRole', 'testAdminRole']))->toBeTrue();

    expect($this->testUser->hasAnyRole('testAdminRole', $this->testAdminRole))->toBeFalse();
});

it('respects the guard when checking role models', function (?string $guard, bool $expected) {
    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->hasRole($this->testUserRole, $guard))->toBe($expected);
    expect($this->testUser->hasRole([$this->testUserRole], $guard))->toBe($expected);
    expect($this->testUser->hasAllRoles($this->testUserRole, $guard))->toBe($expected);
    expect($this->testUser->hasAllRoles([$this->testUserRole], $guard))->toBe($expected);
})->with([
    'no guard filter' => [null, true],
    'matching guard' => ['web', true],
    'different guard' => ['admin', false],
]);

it('does not match a role model from another guard with the same name when checking all or exact roles', function () {
    $webRole = app(Role::class)->create(['name' => 'manager', 'guard_name' => 'web']);
    $adminRole = app(Role::class)->create(['name' => 'manager', 'guard_name' => 'admin']);

    $this->testUser->assignRole($webRole);

    expect($this->testUser->hasAllRoles([$webRole]))->toBeTrue();
    expect($this->testUser->hasExactRoles($webRole))->toBeTrue();

    expect($this->testUser->hasAllRoles([$adminRole]))->toBeFalse();
    expect($this->testUser->hasAllRoles(collect([$webRole, $adminRole])))->toBeFalse();
    expect($this->testUser->hasExactRoles($adminRole))->toBeFalse();
    expect($this->testUser->hasExactRoles([$adminRole]))->toBeFalse();

    $this->testUser->assignRole('testRole');

    expect($this->testUser->hasAllRoles([$webRole, 'testRole']))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', $webRole]))->toBeTrue();
    expect($this->testUser->hasExactRoles(['testRole', $adminRole]))->toBeFalse();
});

it('can check against any multiple roles using multiple arguments', function () {
    $this->testUser->assignRole('testRole');

    expect($this->testUser->hasAnyRole($this->testAdminRole, ['testRole'], 'This Role Does Not Even Exist'))->toBeTrue();
});

it('returns false instead of an exception when checking against any undefined roles using multiple arguments', function () {
    expect($this->testUser->hasAnyRole('This Role Does Not Even Exist', $this->testAdminRole))->toBeFalse();
});

it('throws an exception if an unsupported type is passed to hasRoles', function () {
    expect(fn () => $this->testUser->hasRole(new class {}))->toThrow(TypeError::class);
});

it('checks support collection items like array items and stops at the first matching role', function () {
    $this->testUser->assignRole($this->testUserRole);

    foreach ([[null], [false], [1.5], [new stdClass]] as $roles) {
        expect(fn () => $this->testUser->hasRole(collect($roles)))->toThrow(TypeError::class);
        expect(fn () => $this->testUser->hasAnyRole(collect($roles)))->toThrow(TypeError::class);
    }

    expect($this->testUser->hasRole(collect(['testRole', null])))->toBeTrue();
    expect(fn () => $this->testUser->hasRole(collect([null, 'testRole'])))->toThrow(TypeError::class);
});

it('can retrieve role names', function () {
    $this->testUser->assignRole('testRole', 'testRole2');

    expect($this->testUser->getRoleNames()->sort()->values())->toEqual(
        collect(['testRole', 'testRole2'])
    );
});

it('does not detach roles when user soft deleting', function () {
    $user = SoftDeletingUser::create(['email' => 'test@example.com']);
    $user->assignRole('testRole');
    $user->delete();

    $user = SoftDeletingUser::withTrashed()->find($user->id);

    expect($user->hasRole('testRole'))->toBeTrue();
});

it('fires an event when a role is added', function () {
    Event::fake();
    app('config')->set('permission.events_enabled', true);

    $this->testUser->assignRole(['testRole', 'testRole2']);

    $roleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
        ->pluck($this->testUserRole->getKeyName())
        ->toArray();

    Event::assertDispatched(RoleAttachedEvent::class, function ($event) use ($roleIds) {
        return $event->model instanceof User
            && $event->model->hasRole('testRole')
            && $event->model->hasRole('testRole2')
            && $event->rolesOrIds === $roleIds;
    });
});

it('fires an event when a role is removed', function () {
    Event::fake();
    app('config')->set('permission.events_enabled', true);

    $this->testUser->assignRole('testRole', 'testRole2');

    $this->testUser->removeRole('testRole', 'testRole2');

    $roleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
        ->pluck($this->testUserRole->getKeyName())
        ->toArray();

    Event::assertDispatched(RoleDetachedEvent::class, function ($event) use ($roleIds) {
        return $event->model instanceof User
            && ! $event->model->hasRole('testRole')
            && ! $event->model->hasRole('testRole2')
            && $event->rolesOrIds === $roleIds;
    });
});

it('can be given a role on permission when lazy loading is restricted', function () {
    expect(Model::preventsLazyLoading())->toBeTrue();

    $testPermission = app(Permission::class)->with('roles')->get()->first();

    $testPermission->assignRole('testRole');

    expect($testPermission->hasRole('testRole'))->toBeTrue();
});

it('can be given a role on user when lazy loading is restricted', function () {
    expect(Model::preventsLazyLoading())->toBeTrue();

    User::create(['email' => 'other@user.com']);
    $user = User::with('roles')->get()->first();
    $user->assignRole('testRole');

    expect($user->hasRole('testRole'))->toBeTrue();
});

it('fires detach event when syncing roles', function () {
    Event::fake([RoleDetachedEvent::class, RoleAttachedEvent::class]);
    app('config')->set('permission.events_enabled', true);

    $this->testUser->assignRole('testRole', 'testRole2');

    app(Role::class)->create(['name' => 'testRole3']);

    $this->testUser->syncRoles('testRole3');

    expect($this->testUser->hasRole('testRole'))->toBeFalse();
    expect($this->testUser->hasRole('testRole2'))->toBeFalse();
    expect($this->testUser->hasRole('testRole3'))->toBeTrue();

    $removedRoleIds = app(Role::class)::whereIn('name', ['testRole', 'testRole2'])
        ->pluck($this->testUserRole->getKeyName())
        ->toArray();

    Event::assertDispatched(RoleDetachedEvent::class, function ($event) use ($removedRoleIds) {
        return $event->model instanceof User
            && ! $event->model->hasRole('testRole')
            && ! $event->model->hasRole('testRole2')
            && $event->rolesOrIds === $removedRoleIds;
    });

    $attachedRoleIds = app(Role::class)::whereIn('name', ['testRole3'])
        ->pluck($this->testUserRole->getKeyName())
        ->toArray();

    Event::assertDispatched(RoleAttachedEvent::class, function ($event) use ($attachedRoleIds) {
        return $event->model instanceof User
            && $event->model->hasRole('testRole3')
            && $event->rolesOrIds === $attachedRoleIds;
    });
});

it('keeps the existing roles when syncing roles fails', function () {
    app('config')->set('permission.events_enabled', true);

    $this->testUser->assignRole('testRole', 'testRole2');
    app(Role::class)->create(['name' => 'testRole3']);

    Event::listen(RoleAttachedEvent::class, function () {
        throw new RuntimeException('sync failed');
    });

    expect(fn () => $this->testUser->syncRoles('testRole3'))
        ->toThrow(RuntimeException::class, 'sync failed');

    expect($this->testUser->fresh()->getRoleNames()->sort()->values())
        ->toEqual(collect(['testRole', 'testRole2']));
});

it('can query the disabled teams relation without migrating team columns', function (bool $customModels) {
    if ($customModels) {
        $this->setUpCustomModels();
    }

    $this->testUser->givePermissionTo($this->testUserPermission);
    $this->testUser->assignRole($this->testUserRole);

    expect($this->testUser->teams())->toBeInstanceOf(BelongsToMany::class);
    expect($this->testUser->teams()->get())->toBeEmpty();
    expect($this->testUser->teams()->exists())->toBeFalse();
    expect($this->testUser->permissions()->get()->modelKeys())->toBe([$this->testUserPermission->getKey()]);
    expect($this->testUser->roles()->get()->modelKeys())->toBe([$this->testUserRole->getKey()]);
})->with(['default models' => false, 'custom UUID models' => true]);

it('can eagerly load disabled teams without migrating team columns', function (bool $customModels) {
    if ($customModels) {
        $this->setUpCustomModels();
    }

    $this->testUser->givePermissionTo($this->testUserPermission);
    $otherUser = User::create(['email' => 'without-permissions@example.com']);

    $users = User::with(['teams', 'permissions'])->withCount('teams')->get();

    foreach ($users as $user) {
        expect($user->relationLoaded('teams'))->toBeTrue();
        expect($user->teams)->toBeEmpty();
        expect($user->teams_count)->toBe(0);
    }

    expect($users->find($this->testUser->getKey())->permissions->modelKeys())->toBe([$this->testUserPermission->getKey()]);
    expect($users->find($otherUser->getKey())->permissions)->toBeEmpty();
    expect(User::whereHas('teams')->count())->toBe(0);
    expect(User::whereDoesntHave('teams')->get()->modelKeys())
        ->toEqualCanonicalizing([$this->testUser->getKey(), $otherUser->getKey()]);
})->with(['default models' => false, 'custom UUID models' => true]);

it('can check all and exact roles by id', function () {
    $this->testUser->assignRole($this->testUserRole);
    $this->testUser->assignRole('testRole2');
    $ids = $this->testUser->roles->pluck('id')->all();

    expect($this->testUser->hasAllRoles($ids))->toBeTrue();
    expect($this->testUser->hasExactRoles($ids))->toBeTrue();
    expect($this->testUser->hasAllRoles($ids, 'web'))->toBeTrue();
    expect($this->testUser->hasExactRoles($ids, 'admin'))->toBeFalse();
    expect($this->testUser->hasAllRoles([...$ids, 999999]))->toBeFalse();

    $numericRole = app(Role::class)->create(['name' => '123456']);
    $this->testUser->assignRole($numericRole);

    expect($this->testUser->hasAllRoles(['123456']))->toBeTrue();
    expect($this->testUser->hasAllRoles([123456]))->toBeFalse();
    expect($this->testUser->hasExactRoles($ids))->toBeFalse();
    expect($this->testUser->hasExactRoles([...$ids, '123456']))->toBeTrue();
});

it('restores the teams flag when deleting assignments fails', function (string $modelType) {
    $this->setUpTeams();
    $this->testUserRole->givePermissionTo($this->testUserPermission);
    $this->testUser->assignRole($this->testUserRole);

    $model = match ($modelType) {
        'user' => $this->testUser,
        'role' => $this->testUserRole,
        'permission' => $this->testUserPermission,
    };
    $table = config('permission.table_names.'.($modelType === 'user' ? 'model_has_roles' : 'role_has_permissions'));

    DB::unprepared("CREATE TRIGGER reject_assignment_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'delete rejected'); END");

    expect(fn () => $model->delete())->toThrow(QueryException::class);

    expect(app(PermissionRegistrar::class)->teams)->toBeTrue();
})->with(['user', 'role', 'permission']);
