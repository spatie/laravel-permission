<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;
use Spatie\Permission\Tests\TestSupport\TestModels\Admin;
use Spatie\Permission\Tests\TestSupport\TestModels\Manager;
use Spatie\Permission\Tests\TestSupport\TestModels\SoftDeletingUser;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

it('can sync models to a role', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $this->testUserRole->syncModels([$user1, $user2]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('removes previous models when syncing', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $user1->assignRole($this->testUserRole);
    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();

    $this->testUserRole->syncModels([$user2]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('removes all models when syncing with an empty array', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $user1->assignRole($this->testUserRole);
    $user2->assignRole($this->testUserRole);

    $this->testUserRole->syncModels([]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeFalse();
});

it('does not add duplicate models when syncing', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->syncModels([$user1, $user1]);

    $count = DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->count();

    expect($count)->toBe(1);
});

it('can sync models using a single model instance', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->syncModels($user1);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can sync models using IDs', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $this->testUserRole->syncModels([$user1->getKey(), $user2->getKey()]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can assign a role to models', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $this->testUserRole->assignToModels([$user1, $user2]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can assign a role to a single model instance', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels($user1);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can assign a role to models using IDs', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels($user1->getKey());

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('does not assign duplicate models', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels([$user1, $user1]);

    $count = DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->count();

    expect($count)->toBe(1);
});

it('does not re-assign models already assigned', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels($user1);
    $this->testUserRole->assignToModels($user1);

    $count = DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->count();

    expect($count)->toBe(1);
});

it('can assign additional models without removing existing ones', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $this->testUserRole->assignToModels($user1);
    $this->testUserRole->assignToModels($user2);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can remove a role from models', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $user1->assignRole($this->testUserRole);
    $user2->assignRole($this->testUserRole);

    $this->testUserRole->removeFromModels([$user1]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can remove a role from a single model instance', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $user1->assignRole($this->testUserRole);

    $this->testUserRole->removeFromModels($user1);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
});

it('can remove a role from models using IDs', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $user1->assignRole($this->testUserRole);

    $this->testUserRole->removeFromModels($user1->getKey());

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
});

it('does nothing when removing the role from models that do not have it', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $user1->assignRole($this->testUserRole);

    $this->testUserRole->removeFromModels($user2);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can sync models using IDs with explicit model class', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    $this->testUserRole->syncModels([$user1->getKey(), $user2->getKey()], User::class);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
    expect($user2->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can assign a role to models using IDs with explicit model class', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels($user1->getKey(), User::class);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('can remove a role from models using IDs with explicit model class', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $user1->assignRole($this->testUserRole);

    $this->testUserRole->removeFromModels($user1->getKey(), User::class);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeFalse();
});

it('does nothing when assigning an unsaved role to models', function () {
    $role = new Role(['name' => 'unsaved-role']);
    $user1 = User::create(['email' => 'user1@test.com']);

    $result = $role->assignToModels($user1);

    expect($result)->toBe($role);
    expect($user1->fresh()->roles)->toHaveCount(0);
});

it('applies the current team id when assigning models with teams enabled', function () {
    $this->setUpTeams();

    $user1 = User::create(['email' => 'team-user1@test.com']);

    $this->testUserRole->assignToModels($user1);

    $pivot = DB::table(Config::modelHasRolesTable())
        ->where(Config::morphKey(), $user1->getKey())
        ->first();

    expect((int) $pivot->team_test_id)->toBe(1);
});

function hasRoleInTeam(User $user, Role $role, int $teamId): bool
{
    setPermissionsTeamId($teamId);

    return $user->fresh()->hasRole($role);
}

it('assigns models in the current team even when they have the role in another team', function () {
    $this->setUpTeams();

    $user = User::create(['email' => 'team-user@test.com']);

    setPermissionsTeamId(1);
    $this->testUserRole->assignToModels($user);

    setPermissionsTeamId(2);
    $this->testUserRole->assignToModels($user);

    expect(hasRoleInTeam($user, $this->testUserRole, 1))->toBeTrue()
        ->and(hasRoleInTeam($user, $this->testUserRole, 2))->toBeTrue();
});

it('only removes models from the current team', function () {
    $this->setUpTeams();

    $user = User::create(['email' => 'team-user@test.com']);

    setPermissionsTeamId(1);
    $user->assignRole($this->testUserRole);
    setPermissionsTeamId(2);
    $user->assignRole($this->testUserRole);

    setPermissionsTeamId(2);
    $this->testUserRole->removeFromModels($user);

    expect(hasRoleInTeam($user, $this->testUserRole, 1))->toBeTrue()
        ->and(hasRoleInTeam($user, $this->testUserRole, 2))->toBeFalse();
});

it('only syncs models in the current team', function () {
    $this->setUpTeams();

    $teamOneUser = User::create(['email' => 'team-one@test.com']);
    $teamTwoUser = User::create(['email' => 'team-two@test.com']);
    $newUser = User::create(['email' => 'new@test.com']);

    setPermissionsTeamId(1);
    $teamOneUser->assignRole($this->testUserRole);
    setPermissionsTeamId(2);
    $teamTwoUser->assignRole($this->testUserRole);

    setPermissionsTeamId(2);
    $this->testUserRole->syncModels([$newUser]);

    expect(hasRoleInTeam($teamOneUser, $this->testUserRole, 1))->toBeTrue()
        ->and(hasRoleInTeam($teamTwoUser, $this->testUserRole, 2))->toBeFalse()
        ->and(hasRoleInTeam($newUser, $this->testUserRole, 2))->toBeTrue()
        ->and(hasRoleInTeam($newUser, $this->testUserRole, 1))->toBeFalse();
});

it('uses config default_model when resolving IDs', function () {
    config()->set('permission.models.default_model', User::class);

    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->syncModels([$user1->getKey()]);

    expect($user1->fresh()->hasRole($this->testUserRole))->toBeTrue();
});

it('accepts model instances when the role guard has no provider', function (bool $configuredGuard) {
    if ($configuredGuard) {
        config()->set('auth.guards.jwt', ['driver' => 'session', 'provider' => null]);
    }

    $role = Role::create(['name' => 'partner', 'guard_name' => 'jwt']);
    $manager1 = Manager::create(['email' => 'manager1@test.com']);
    $manager2 = Manager::create(['email' => 'manager2@test.com']);

    $role->assignToModels($manager1);
    expect($manager1->fresh()->hasRole($role))->toBeTrue();

    $role->syncModels($manager2);
    expect($manager1->fresh()->hasRole($role))->toBeFalse()
        ->and($manager2->fresh()->hasRole($role))->toBeTrue();

    $role->removeFromModels($manager2);
    expect($manager2->fresh()->hasRole($role))->toBeFalse();
})->with([false, true]);

it('keeps existing assignments when syncing IDs without a resolvable model class', function () {
    $role = Role::create(['name' => 'partner', 'guard_name' => 'jwt']);
    $manager = Manager::create(['email' => 'manager@test.com']);
    $manager->assignRole($role);

    expect(fn () => $role->syncModels([$manager->getKey()]))->toThrow(TypeError::class);
    expect($manager->fresh()->hasRole($role))->toBeTrue();
});

it('can clear assignments when the role guard has no provider', function () {
    $role = Role::create(['name' => 'partner', 'guard_name' => 'jwt']);
    $manager = Manager::create(['email' => 'manager@test.com']);
    $manager->assignRole($role);

    expect($role->syncModels([]))->toBe($role);
    expect($manager->fresh()->hasRole($role))->toBeFalse();
});

it('resolves raw IDs without a guard provider using the explicit or configured class', function (bool $explicitClass) {
    config()->set('permission.models.default_model', $explicitClass ? User::class : Manager::class);

    $role = Role::create(['name' => 'partner', 'guard_name' => 'jwt']);
    $manager = Manager::create(['email' => 'manager@test.com']);
    $modelClass = $explicitClass ? Manager::class : null;

    $role->assignToModels($manager->getKey(), $modelClass);
    expect($manager->fresh()->hasRole($role))->toBeTrue();

    $role->syncModels([$manager, $manager->getKey()], $modelClass);
    expect($manager->fresh()->roles)->toHaveCount(1);

    $role->removeFromModels($manager->getKey(), $modelClass);
    expect($manager->fresh()->hasRole($role))->toBeFalse();
})->with([false, true]);

it('rolls back all assignment changes when a later model group fails to sync', function (bool $teams, bool $nonDefaultConnection) {
    if ($teams) {
        $this->setUpTeams();
    }

    $role = $this->testUserRole;
    $this->testUser->assignRole($role);
    $this->testUser->assignRole('testRole2');

    if ($teams) {
        setPermissionsTeamId(2);
        $this->testUser->assignRole($role);
    }

    $newUser = User::create(['email' => 'new@test.com']);
    $connection = $role->getConnection();
    $assignments = $connection->table(Config::modelHasRolesTable())->get();

    if ($nonDefaultConnection) {
        $role->setConnection($connection->getName());
        config()->set('database.connections.other', config('database.connections.sqlite'));
        config()->set('database.default', 'other');
    }

    expect(fn () => $role->syncModels([$newUser, new Admin]))->toThrow(QueryException::class);

    expect($connection->table(Config::modelHasRolesTable())->get())->toEqual($assignments);
})->with([false, true])->with([false, true]);

it('does not re-assign soft deleted models already assigned', function (bool $teams, bool $useIds) {
    if ($teams) {
        $this->setUpTeams();
    }

    $trashedUser = SoftDeletingUser::create(['email' => 'trashed@test.com']);
    $newUser = SoftDeletingUser::create(['email' => 'new@test.com']);

    $this->testUserRole->assignToModels($trashedUser);
    $trashedUser->delete();

    $this->testUserRole->assignToModels(
        $useIds ? [$trashedUser->getKey(), $newUser->getKey()] : [$trashedUser, $newUser],
        SoftDeletingUser::class,
    );

    $assignedIds = DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->pluck(Config::morphKey())
        ->all();

    expect($assignedIds)->toEqualCanonicalizing([$trashedUser->getKey(), $newUser->getKey()]);
})->with(['without teams' => false, 'with teams' => true])->with(['models' => false, 'ids' => true]);

it('does not duplicate models when the same id is given as int and string', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    $this->testUserRole->assignToModels([$user1->getKey(), (string) $user1->getKey()]);
    $this->testUserRole->syncModels([(string) $user1->getKey(), $user1->getKey()]);

    $count = DB::table(Config::modelHasRolesTable())
        ->where(app(PermissionRegistrar::class)->pivotRole, $this->testUserRole->getKey())
        ->count();

    expect($count)->toBe(1);
});

it('clears the wildcard permission index when assigning models to a role', function () {
    config()->set('permission.enable_wildcard_permission', true);

    $this->testUserRole->givePermissionTo(Permission::create(['name' => 'posts.*']));
    $user = User::create(['email' => 'wildcard-assign@test.com']);

    // Populate the wildcard index before the assignment changes.
    expect($user->hasPermissionTo('posts.create'))->toBeFalse();

    $this->testUserRole->assignToModels($user);

    expect($user->hasPermissionTo('posts.create'))->toBeTrue()
        ->and($user->fresh()->hasPermissionTo('posts.create'))->toBeTrue();
});

it('clears the wildcard permission index when assigning models to a role by id', function () {
    config()->set('permission.enable_wildcard_permission', true);

    $this->testUserRole->givePermissionTo(Permission::create(['name' => 'posts.*']));
    $user = User::create(['email' => 'wildcard-assign-id@test.com']);

    expect($user->hasPermissionTo('posts.create'))->toBeFalse();

    $this->testUserRole->assignToModels($user->getKey());

    expect($user->fresh()->hasPermissionTo('posts.create'))->toBeTrue();
});

it('clears the wildcard permission index when removing models from a role', function () {
    config()->set('permission.enable_wildcard_permission', true);

    $this->testUserRole->givePermissionTo(Permission::create(['name' => 'posts.*']));
    $user = User::create(['email' => 'wildcard-remove@test.com']);
    $user->assignRole($this->testUserRole);

    // Populate the wildcard index before the assignment changes.
    expect($user->hasPermissionTo('posts.create'))->toBeTrue();

    $this->testUserRole->removeFromModels($user);

    expect($user->hasPermissionTo('posts.create'))->toBeFalse()
        ->and($user->fresh()->hasPermissionTo('posts.create'))->toBeFalse();
});

it('clears the wildcard permission index when syncing models to a role', function () {
    config()->set('permission.enable_wildcard_permission', true);

    $this->testUserRole->givePermissionTo(Permission::create(['name' => 'posts.*']));
    $user1 = User::create(['email' => 'wildcard-sync1@test.com']);
    $user2 = User::create(['email' => 'wildcard-sync2@test.com']);
    $user1->assignRole($this->testUserRole);

    // Populate both wildcard indexes before the assignment changes.
    expect($user1->hasPermissionTo('posts.create'))->toBeTrue()
        ->and($user2->hasPermissionTo('posts.create'))->toBeFalse();

    $this->testUserRole->syncModels([$user2]);

    expect($user1->fresh()->hasPermissionTo('posts.create'))->toBeFalse()
        ->and($user2->hasPermissionTo('posts.create'))->toBeTrue()
        ->and($user2->fresh()->hasPermissionTo('posts.create'))->toBeTrue();
});
