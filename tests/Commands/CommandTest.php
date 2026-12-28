<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Tests\TestSupport\TestModels\TestRolePermissionsEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\User;

it('can create a role', function (?int $teamId) {
    setPermissionsTeamId($teamId);

    Artisan::call('permission:create-role', ['name' => 'new-role']);

    expect(Role::where('name', 'new-role')->get())->toHaveCount(1);
    expect(Role::where('name', 'new-role')->first()->permissions)->toHaveCount(0);
    expect(getPermissionsTeamId())->toBe($teamId);
})->with([null, 42]);

it('can create a role with a specific guard', function () {
    Artisan::call('permission:create-role', [
        'name' => 'new-role',
        'guard' => 'api',
    ]);

    expect(Role::where('name', 'new-role')->where('guard_name', 'api')->get())->toHaveCount(1);
});

it('can create a permission', function () {
    Artisan::call('permission:create-permission', ['name' => 'new-permission']);

    expect(Permission::where('name', 'new-permission')->get())->toHaveCount(1);
});

it('can create a permission with a specific guard', function () {
    Artisan::call('permission:create-permission', [
        'name' => 'new-permission',
        'guard' => 'api',
    ]);

    expect(Permission::where('name', 'new-permission')->where('guard_name', 'api')->get())->toHaveCount(1);
});

it('can create a role and permissions at same time', function () {
    Artisan::call('permission:create-role', [
        'name' => 'new-role',
        'permissions' => 'first permission | second permission',
    ]);

    $role = Role::where('name', 'new-role')->first();

    expect($role->hasPermissionTo('first permission'))->toBeTrue();
    expect($role->hasPermissionTo('second permission'))->toBeTrue();
});

it('can create a role without duplication', function () {
    Artisan::call('permission:create-role', ['name' => 'new-role']);
    Artisan::call('permission:create-role', ['name' => 'new-role']);

    expect(Role::where('name', 'new-role')->get())->toHaveCount(1);
    expect(Role::where('name', 'new-role')->first()->permissions)->toHaveCount(0);
});

it('can create a permission without duplication', function () {
    Artisan::call('permission:create-permission', ['name' => 'new-permission']);
    Artisan::call('permission:create-permission', ['name' => 'new-permission']);

    expect(Permission::where('name', 'new-permission')->get())->toHaveCount(1);
});

it('can show permission tables', function () {
    Role::where('name', 'testRole2')->delete();
    Role::create(['name' => 'testRole_2']);

    Artisan::call('permission:show');

    $output = Artisan::output();

    expect(strpos($output, 'Guard: web'))->not->toBeFalse();
    expect(strpos($output, 'Guard: admin'))->not->toBeFalse();

    expect($output)->toMatch('/\|\s+\|\s+testRole\s+\|\s+testRole_2\s+\|/');
    expect($output)->toMatch('/\|\s+edit-articles\s+\|\s+·\s+\|\s+·\s+\|/');

    Role::findByName('testRole')->givePermissionTo('edit-articles');
    $this->reloadPermissions();

    Artisan::call('permission:show');

    $output = Artisan::output();

    expect($output)->toMatch('/\|\s+edit-articles\s+\|\s+✔\s+\|\s+·\s+\|/');
});

it('can show permissions for guard', function () {
    Artisan::call('permission:show', ['guard' => 'web']);

    $output = Artisan::output();

    expect(strpos($output, 'Guard: web'))->not->toBeFalse();
    expect(strpos($output, 'Guard: admin'))->toBeFalse();
});

it('can setup teams upgrade', function () {
    config()->set('permission.teams', true);

    $this->artisan('permission:setup-teams')
        ->expectsQuestion('Proceed with the migration creation?', 'yes')
        ->assertExitCode(0);

    $matchingFiles = glob(database_path('migrations/*_add_teams_fields.php'));
    expect(count($matchingFiles) > 0)->toBeTrue();

    $AddTeamsFields = require $matchingFiles[count($matchingFiles) - 1];
    $AddTeamsFields->up();
    $AddTeamsFields->up(); // test upgrade teams migration fresh

    Role::create(['name' => 'new-role', 'team_test_id' => 1]);
    $role = Role::where('name', 'new-role')->first();
    expect($role)->not->toBeNull();
    expect((int) $role->team_test_id)->toBe(1);

    // remove migration
    foreach ($matchingFiles as $file) {
        unlink($file);
    }
});

it('can setup teams upgrade with a renamed roles table', function (string $createdAs) {
    $createTables = require __DIR__.'/../../database/migrations/create_permission_tables.php.stub';
    $createTables->down();

    config()->set('permission.testing', false); // otherwise the team column already exists
    config()->set('permission.table_names.roles', $createdAs);
    $createTables->up();

    if ($createdAs !== 'acl_roles') {
        Schema::rename($createdAs, 'acl_roles');
        config()->set('permission.table_names.roles', 'acl_roles');
    }

    config()->set('permission.teams', true);
    $addTeamsFields = require __DIR__.'/../../database/migrations/add_teams_fields.php.stub';
    $addTeamsFields->up();

    DB::table('acl_roles')->insert([
        ['team_test_id' => 1, 'name' => 'new-role', 'guard_name' => 'web'],
        ['team_test_id' => 2, 'name' => 'new-role', 'guard_name' => 'web'],
    ]);

    expect(DB::table('acl_roles')->count())->toBe(2);
})->with([
    'created with the new name' => 'acl_roles',
    'renamed after creation' => 'roles',
]);

it('fails to setup teams when the teams feature is disabled', function () {
    config()->set('permission.teams', false);

    $this->artisan('permission:setup-teams')
        ->expectsOutputToContain('Teams feature is disabled in your permission.php file.')
        ->assertExitCode(1);
});

it('can decline the teams migration creation', function () {
    config()->set('permission.teams', true);

    $this->artisan('permission:setup-teams')
        ->expectsConfirmation('Proceed with the migration creation?', 'no')
        ->assertExitCode(0);

    expect(glob(database_path('migrations/*_add_teams_fields.php')))->toBeEmpty();
});

it('warns when a teams migration already exists', function () {
    config()->set('permission.teams', true);

    $existingMigration = database_path('migrations/0000_00_00_000000_add_teams_fields.php');
    file_put_contents($existingMigration, '<?php');

    $this->artisan('permission:setup-teams')
        ->expectsOutputToContain('Setup teams migration already exists.')
        ->expectsConfirmation('Proceed with the migration creation?', 'no')
        ->assertExitCode(0);

    $matchingFiles = glob(database_path('migrations/*_add_teams_fields.php'));
    foreach ($matchingFiles as $file) {
        unlink($file);
    }
});

it('warns when multiple teams migrations already exist', function () {
    config()->set('permission.teams', true);

    $existingMigration1 = database_path('migrations/0000_00_00_000000_add_teams_fields.php');
    $existingMigration2 = database_path('migrations/0000_00_00_000001_add_teams_fields.php');
    file_put_contents($existingMigration1, '<?php');
    file_put_contents($existingMigration2, '<?php');

    $this->artisan('permission:setup-teams')
        ->expectsOutputToContain('Setup teams migrations already exist.')
        ->expectsConfirmation('Proceed with the migration creation?', 'no')
        ->assertExitCode(0);

    $matchingFiles = glob(database_path('migrations/*_add_teams_fields.php'));
    foreach ($matchingFiles as $file) {
        unlink($file);
    }
});

it('shows an error when the teams migration cannot be created', function () {
    config()->set('permission.teams', true);

    $migrationPath = database_path('migrations');
    $originalPermissions = fileperms($migrationPath) & 0777;
    chmod($migrationPath, 0555);

    try {
        $this->artisan('permission:setup-teams')
            ->expectsConfirmation('Proceed with the migration creation?', 'yes')
            ->expectsOutputToContain("Couldn't create migration.")
            ->assertExitCode(0);
    } finally {
        chmod($migrationPath, $originalPermissions);
    }

    expect(glob(database_path('migrations/*_add_teams_fields.php')))->toBeEmpty();
});

it('labels team columns with the team ids', function () {
    config()->set('permission.teams', true);
    app(PermissionRegistrar::class)->initializeCache();

    Role::query()->delete();
    Role::create(['name' => 'testRole_Team', 'team_test_id' => 9]);
    Role::create(['name' => 'testRole_Team', 'team_test_id' => 5]);
    Artisan::call('permission:show', ['guard' => 'web']);

    $output = Artisan::output();

    expect($output)->toMatch('/\|\s+\|\s+Team ID: 5\s+\|\s+Team ID: 9\s+\|/');
});

it('can show roles by teams', function () {
    config()->set('permission.teams', true);
    app(PermissionRegistrar::class)->initializeCache();

    Role::where('name', 'testRole2')->delete();
    Role::create(['name' => 'testRole_2']);
    Role::create(['name' => 'testRole_Team', 'team_test_id' => 5]);
    Role::create(['name' => 'testRole_Team', 'team_test_id' => 9]); // same name different team
    Artisan::call('permission:show');

    $output = Artisan::output();

    expect($output)->toMatch('/\|\s+\|\s+Team ID: NULL\s+\|\s+Team ID: 5\s+\|\s+Team ID: 9\s+\|/');
    expect($output)->toMatch('/\|\s+\|\s+testRole\s+\|\s+testRole_2\s+\|\s+testRole_Team\s+\|\s+testRole_Team\s+\|/');
});

it('shows team ids and aligns permissions with roles when showing roles by teams', function () {
    $this->setUpTeams();

    Role::create(['name' => 'team-5-role', 'team_test_id' => 5])->givePermissionTo('edit-articles');
    Role::create(['name' => 'team-9-role', 'team_test_id' => 9]);

    Artisan::call('permission:show', ['guard' => 'web']);

    $output = Artisan::output();

    // Team ids and role names are separate header rows.
    expect($output)->toMatch('/^\|\s+\|\s+Team ID: NULL\s+\|\s+Team ID: 5\s+\|\s+Team ID: 9\s+\|$/m');
    expect($output)->toMatch('/^\|\s+\|\s+testRole\s+\|\s+testRole2\s+\|\s+team-5-role\s+\|\s+team-9-role\s+\|$/m');

    // The permission is marked under the role that has it.
    expect($output)->toMatch('/^\|\s+edit-articles\s+\|\s+·\s+\|\s+·\s+\|\s+✔\s+\|\s+·\s+\|$/m');
});

it('can respond to about command with default', function () {
    app(PermissionRegistrar::class)->initializeCache();

    Artisan::call('about');
    $output = str_replace("\r\n", "\n", Artisan::output());

    $pattern = '/Spatie Permissions[ .\n]*Features Enabled[ .]*Default[ .\n]*Version/';
    expect($output)->toMatch($pattern);
});

it('can respond to about command with teams', function () {
    app(PermissionRegistrar::class)->initializeCache();

    config()->set('permission.teams', true);

    Artisan::call('about');
    $output = str_replace("\r\n", "\n", Artisan::output());

    $pattern = '/Spatie Permissions[ .\n]*Features Enabled[ .]*Teams[ .\n]*Version/';
    expect($output)->toMatch($pattern);
});

it('can assign role to user', function () {
    $user = User::first();

    Artisan::call('permission:assign-role', [
        'name' => 'testRole',
        'userId' => $user->id,
        'guard' => 'web',
        'userModelNamespace' => User::class,
    ]);

    $output = Artisan::output();

    expect($output)->toContain('Role `testRole` assigned to user ID '.$user->id.' successfully.');
    expect(Role::where('name', 'testRole')->get())->toHaveCount(1);
    expect($user->roles)->toHaveCount(1);
    expect($user->hasRole('testRole'))->toBeTrue();
});

it('can create, assign and show a role whose name is cast to an enum', function () {
    $this->setUpCustomModels();

    $name = TestRolePermissionsEnum::CastedEnum1->value;

    Artisan::call('permission:create-role', ['name' => $name]);
    expect(Artisan::output())->toContain("Role `{$name}` created");

    Artisan::call('permission:assign-role', [
        'name' => $name,
        'userId' => $this->testUser->id,
        'userModelNamespace' => User::class,
    ]);
    expect(Artisan::output())->toContain("Role `{$name}` assigned to user ID {$this->testUser->id} successfully.");

    Artisan::call('permission:show', ['guard' => 'web']);
    expect(Artisan::output())->toContain($name);
});

it('fails to assign role when user not found', function () {
    Artisan::call('permission:assign-role', [
        'name' => 'testRole',
        'userId' => 99999,
        'guard' => 'web',
        'userModelNamespace' => User::class,
    ]);

    $output = Artisan::output();

    expect($output)->toContain('User with ID 99999 not found.');
});

it('fails to assign role when namespace invalid', function () {
    $user = User::first();

    $userModelClass = 'App\Models\NonExistentUser';

    Artisan::call('permission:assign-role', [
        'name' => 'testRole',
        'userId' => $user->id,
        'guard' => 'web',
        'userModelNamespace' => $userModelClass,
    ]);

    $output = Artisan::output();

    expect($output)->toContain("User model class [{$userModelClass}] does not exist.");
});

it('warns when assigning role with team id but teams disabled', function () {
    $user = User::first();

    Artisan::call('permission:assign-role', [
        'name' => 'testRole',
        'userId' => $user->id,
        'userModelNamespace' => User::class,
        '--team-id' => 1,
    ]);

    $output = Artisan::output();

    expect($output)->toContain('Teams feature disabled');
});

it('warns when creating a role with team id but teams disabled', function () {
    Artisan::call('permission:create-role', [
        'name' => 'new-role',
        '--team-id' => 1,
    ]);

    $output = Artisan::output();

    expect($output)->toContain('Teams feature disabled, argument --team-id has no effect');
    expect(Role::where('name', 'new-role')->get())->toHaveCount(0);
});

it('does not change the team id when creating a role with team id but teams disabled', function (?int $teamId) {
    setPermissionsTeamId($teamId);

    Artisan::call('permission:create-role', [
        'name' => 'new-role',
        '--team-id' => 7,
    ]);

    expect(getPermissionsTeamId())->toBe($teamId);
})->with([null, 42]);

it('warns when creating a role with team id and the role already exists on the global team', function () {
    config()->set('permission.teams', true);
    app(PermissionRegistrar::class)->initializeCache();

    Artisan::call('permission:create-role', ['name' => 'new-role']);

    Artisan::call('permission:create-role', [
        'name' => 'new-role',
        '--team-id' => 1,
    ]);

    $output = Artisan::output();

    expect($output)->toContain('Role `new-role` already exists on the global team; argument --team-id has no effect');
});
