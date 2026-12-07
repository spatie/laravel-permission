<?php

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Exceptions\TeamModelNotConfigured;
use Spatie\Permission\Exceptions\TeamsNotEnabled;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Tests\TestSupport\TestModels\Team;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

beforeEach(function () {
    $this->setUpTeams();

    Schema::create('teams', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name');
    });

    app(PermissionRegistrar::class)->setTeamClass(Team::class);

    User::query()->delete();
});

afterEach(function () {
    Schema::dropIfExists('teams');
});

it('throws an exception when team scopes are queried while teams are not enabled', function () {
    config()->set('permission.teams', false);
    app(PermissionRegistrar::class)->teams = false;

    expect(fn () => User::team(1)->get())->toThrow(TeamsNotEnabled::class);
    expect(fn () => User::withoutTeam(1)->get())->toThrow(TeamsNotEnabled::class);
});

it('returns an empty teams relation when teams are not enabled so model introspection does not break', function () {
    config()->set('permission.teams', false);
    app(PermissionRegistrar::class)->teams = false;

    $relation = $this->testUser->teams();

    expect($relation)->toBeInstanceOf(BelongsToMany::class);
    expect($relation->get())->toHaveCount(0);
});

it('throws an exception when team model is not configured', function () {
    app(PermissionRegistrar::class)->setTeamClass(null);
    config()->set('permission.models.team', null);

    expect(fn () => User::team(1)->get())->toThrow(TeamModelNotConfigured::class);
    expect(fn () => User::withoutTeam(1)->get())->toThrow(TeamModelNotConfigured::class);
    expect(fn () => $this->testUser->teams()->get())->toThrow(TeamModelNotConfigured::class);
});

it('returns the teams a user belongs to via the teams relation', function () {
    Team::create(['id' => 1, 'name' => 'Team One']);
    Team::create(['id' => 2, 'name' => 'Team Two']);

    $user = User::create(['email' => 'user1@test.com']);

    setPermissionsTeamId(1);
    $user->assignRole('testRole');

    setPermissionsTeamId(2);
    $user->assignRole('testRole');

    $teams = $user->teams()->get();

    expect($teams)->toHaveCount(2);
    expect($teams->pluck('id')->all())->toEqualCanonicalizing([1, 2]);
});

it('isolates roles and permissions and restores them after callbacks', function (bool $wildcards, bool $throws) {
    config()->set('permission.enable_wildcard_permission', $wildcards);

    Team::create(['id' => 1, 'name' => 'Team One']);
    Team::create(['id' => 2, 'name' => 'Team Two']);

    $user = User::create(['email' => 'user1@test.com']);

    setPermissionsTeamId(1);
    $user->assignRole('testRole');
    $user->givePermissionTo('edit-articles');

    setPermissionsTeamId(2);
    $role = Role::create(['name' => 'team-two-role']);
    $role->givePermissionTo('edit-blog');
    $user->assignRole($role);
    $user->givePermissionTo('edit-news');

    setPermissionsTeamId(1);
    $user->unsetRelation('roles')->unsetRelation('permissions');

    expect($user->hasRole('testRole'))->toBeTrue()
        ->and($user->hasPermissionTo('edit-articles'))->toBeTrue()
        ->and($user->hasPermissionTo('edit-news'))->toBeFalse()
        ->and($user->hasPermissionTo('edit-blog'))->toBeFalse();

    $exception = new RuntimeException('Callback failed');
    $callback = function () use ($user, $throws, $exception) {
        expect(getPermissionsTeamId())->toBe(2)
            ->and($user->hasRole('team-two-role'))->toBeTrue()
            ->and($user->hasRole('testRole'))->toBeFalse()
            ->and($user->hasPermissionTo('edit-news'))->toBeTrue()
            ->and($user->hasPermissionTo('edit-blog'))->toBeTrue()
            ->and($user->hasPermissionTo('edit-articles'))->toBeFalse();

        if ($throws) {
            throw $exception;
        }

        return 'callback result';
    };

    if ($throws) {
        expect(fn () => runOnAnotherTeam(2, $user, $callback))->toThrow($exception);
    } else {
        expect(runOnAnotherTeam(2, $user, $callback))->toBe('callback result');
    }

    expect(getPermissionsTeamId())->toBe(1)
        ->and($user->hasRole('testRole'))->toBeTrue()
        ->and($user->hasRole('team-two-role'))->toBeFalse()
        ->and($user->hasPermissionTo('edit-articles'))->toBeTrue()
        ->and($user->hasPermissionTo('edit-news'))->toBeFalse()
        ->and($user->hasPermissionTo('edit-blog'))->toBeFalse();
})->with([false, true])->with([false, true]);

it('accepts team models and restores nested and null contexts', function () {
    Team::create(['id' => 1, 'name' => 'Team One']);
    $team = Team::create(['id' => 2, 'name' => 'Team Two']);
    setPermissionsTeamId(null);

    $teamId = runOnAnotherTeam($team, $this->testUser, function () {
        expect(getPermissionsTeamId())->toBe(2);

        expect(fn () => runOnAnotherTeam(1, $this->testUser, function () {
            expect(getPermissionsTeamId())->toBe(1);

            throw new RuntimeException('Nested callback failed');
        }))->toThrow(RuntimeException::class, 'Nested callback failed');

        return getPermissionsTeamId();
    });

    expect($teamId)->toBe(2)
        ->and(getPermissionsTeamId())->toBeNull();
});

it('rejects a model that is not the configured team model', function () {
    Team::create(['id' => 2, 'name' => 'Team Two']);
    $user = User::create(['id' => 2, 'email' => 'user2@test.com']);

    expect(fn () => runOnAnotherTeam($user, $this->testUser, fn () => null))
        ->toThrow(InvalidArgumentException::class, 'The team must be an instance of the configured team model.');
});

it('throws when the requested team does not exist', function () {
    Team::create(['id' => 1, 'name' => 'Team One']);

    $this->testUser->assignRole('testRole')->load('roles', 'permissions');

    expect(fn () => runOnAnotherTeam(2, $this->testUser, fn () => throw new LogicException('Should not run')))
        ->toThrow(InvalidArgumentException::class, 'Team with ID 2 does not exist.');

    expect(getPermissionsTeamId())->toBe(1)
        ->and($this->testUser->relationLoaded('roles'))->toBeTrue()
        ->and($this->testUser->relationLoaded('permissions'))->toBeTrue();
});

it('requires teams to be enabled before running a team callback', function () {
    app(PermissionRegistrar::class)->teams = false;

    expect(fn () => runOnAnotherTeam(2, $this->testUser, fn () => null))
        ->toThrow(TeamsNotEnabled::class);
});

it('requires a configured team model before running a team callback', function () {
    app(PermissionRegistrar::class)->setTeamClass(null);

    expect(fn () => runOnAnotherTeam(2, $this->testUser, fn () => null))
        ->toThrow(TeamModelNotConfigured::class);
});

it('can scope users by team using an id', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole');

    setPermissionsTeamId(2);
    $user3->assignRole('testRole');

    expect(User::team(1)->get())->toHaveCount(2);
    expect(User::team(2)->get())->toHaveCount(1);
});

it('can scope users by team using an array of ids', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    expect(User::team([1, 2])->get())->toHaveCount(2);
    expect(User::team([1])->get())->toHaveCount(1);
    expect(User::team([2])->get())->toHaveCount(1);
});

it('can scope users by team using a collection', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    expect(User::team(collect([1, 2]))->get())->toHaveCount(2);
    expect(User::team(collect([1]))->get())->toHaveCount(1);
});

it('can scope users by team using a model instance', function () {
    $teamOne = Team::create(['id' => 1, 'name' => 'Team One']);
    $teamTwo = Team::create(['id' => 2, 'name' => 'Team Two']);

    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    expect(User::team($teamOne)->get())->toHaveCount(1);
    expect(User::team([$teamOne, $teamTwo])->get())->toHaveCount(2);
});

it('returns unique users when user has multiple roles in the same team', function () {
    $user1 = User::create(['email' => 'user1@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');
    $user1->assignRole('testRole2');

    expect(User::team(1)->get())->toHaveCount(1);
});

it('can scope users without a team using an id', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');
    $user2->assignRole('testRole');

    setPermissionsTeamId(2);
    $user3->assignRole('testRole');

    expect(User::withoutTeam(1)->get())->toHaveCount(1);
    expect(User::withoutTeam(2)->get())->toHaveCount(2);
});

it('can scope users without a team using an array of ids', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    expect(User::withoutTeam([1, 2])->get())->toHaveCount(1);
    expect(User::withoutTeam([1])->get())->toHaveCount(2);
});

it('can scope users without a team using a collection', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);
    $user3 = User::create(['email' => 'user3@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    expect(User::withoutTeam(collect([1, 2]))->get())->toHaveCount(1);
    expect(User::withoutTeam(collect([1]))->get())->toHaveCount(2);
});

it('does not mix up users from different teams', function () {
    $user1 = User::create(['email' => 'user1@test.com']);
    $user2 = User::create(['email' => 'user2@test.com']);

    setPermissionsTeamId(1);
    $user1->assignRole('testRole');
    $user1->assignRole('testRole2');

    setPermissionsTeamId(2);
    $user2->assignRole('testRole');

    $inTeam1 = User::team(1)->get();
    $inTeam2 = User::team(2)->get();

    expect($inTeam1)->toHaveCount(1);
    expect($inTeam1->first()->id)->toEqual($user1->id);

    expect($inTeam2)->toHaveCount(1);
    expect($inTeam2->first()->id)->toEqual($user2->id);
});
