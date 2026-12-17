<?php

use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Exceptions\WildcardPermissionInvalidArgument;
use Spatie\Permission\Exceptions\WildcardPermissionNotImplementsContract;
use Spatie\Permission\Exceptions\WildcardPermissionNotProperlyFormatted;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Tests\TestSupport\TestModels\TestRolePermissionsEnum;
use Spatie\Permission\Tests\TestSupport\TestModels\User;
use Spatie\Permission\Tests\TestSupport\TestModels\WildcardPermission;
use Spatie\Permission\WildcardPermission as BaseWildcardPermission;

it('can check wildcard permission', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission1 = Permission::create(['name' => 'articles.edit,view,create']);
    $permission2 = Permission::create(['name' => 'news.*']);
    $permission3 = Permission::create(['name' => 'posts.*']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('posts.create'))->toBeTrue();
    expect($user1->hasPermissionTo('posts.create.123'))->toBeTrue();
    expect($user1->hasPermissionTo('posts.*'))->toBeTrue();
    expect($user1->hasPermissionTo('articles.view'))->toBeTrue();
    expect($user1->hasPermissionTo('projects.view'))->toBeFalse();
});

it('can check a permission that a wildcard ends past', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    Permission::create(['name' => 'posts']);
    Permission::create(['name' => 'news']);
    Permission::create(['name' => 'news.create']);
    Permission::create(['name' => 'articles']);

    $user1->givePermissionTo([
        Permission::create(['name' => 'posts.*']),
        Permission::create(['name' => 'news.*.*']),
        Permission::create(['name' => 'articles.*.123']),
    ]);

    expect($user1->hasPermissionTo('posts'))->toBeTrue();
    expect($user1->hasPermissionTo('news'))->toBeTrue();
    expect($user1->hasPermissionTo('news.create'))->toBeTrue();
    expect($user1->hasPermissionTo('articles'))->toBeFalse();
});

it('can check wildcard permission for a non default guard', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission1 = Permission::create(['name' => 'articles.edit,view,create', 'guard_name' => 'api']);
    $permission2 = Permission::create(['name' => 'news.*', 'guard_name' => 'api']);
    $permission3 = Permission::create(['name' => 'posts.*', 'guard_name' => 'api']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('posts.create', 'api'))->toBeTrue();
    expect($user1->hasPermissionTo('posts.create.123', 'api'))->toBeTrue();
    expect($user1->hasPermissionTo('posts.*', 'api'))->toBeTrue();
    expect($user1->hasPermissionTo('articles.view', 'api'))->toBeTrue();
    expect($user1->hasPermissionTo('projects.view', 'api'))->toBeFalse();
});

it('can check wildcard permission from instance without explicit guard argument', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission2 = Permission::create(['name' => 'articles.view']);
    $permission1 = Permission::create(['name' => 'articles.edit', 'guard_name' => 'api']);
    $permission3 = Permission::create(['name' => 'news.*', 'guard_name' => 'api']);
    $permission4 = Permission::create(['name' => 'posts.*', 'guard_name' => 'api']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo($permission1))->toBeTrue();
    expect($user1->hasPermissionTo($permission2))->toBeTrue();
    expect($user1->hasPermissionTo($permission3))->toBeTrue();
    expect($user1->hasPermissionTo($permission4))->toBeFalse();
    expect($user1->hasPermissionTo('articles.edit'))->toBeFalse();
});

it('can assign wildcard permissions using enums', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $articlesCreator = TestRolePermissionsEnum::WildcardArticlesCreator;
    $newsEverything = TestRolePermissionsEnum::WildcardNewsEverything;
    $postsEverything = TestRolePermissionsEnum::WildcardPostsEverything;
    $postsCreate = TestRolePermissionsEnum::WildcardPostsCreate;

    $permission1 = app(Permission::class)->findOrCreate($articlesCreator->value, 'web');
    $permission2 = app(Permission::class)->findOrCreate($newsEverything->value, 'web');
    $permission3 = app(Permission::class)->findOrCreate($postsEverything->value, 'web');

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo($postsCreate))->toBeTrue();
    expect($user1->hasPermissionTo($postsCreate->value.'.123'))->toBeTrue();
    expect($user1->hasPermissionTo($postsEverything))->toBeTrue();

    expect($user1->hasPermissionTo(TestRolePermissionsEnum::WildcardArticlesView))->toBeTrue();
    expect($user1->hasAnyPermission(TestRolePermissionsEnum::WildcardArticlesView))->toBeTrue();

    expect($user1->hasPermissionTo(TestRolePermissionsEnum::WildcardProjectsView))->toBeFalse();

    $user1->revokePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo(TestRolePermissionsEnum::WildcardPostsCreate))->toBeFalse();
    expect($user1->hasPermissionTo($postsCreate->value.'.123'))->toBeFalse();
    expect($user1->hasPermissionTo(TestRolePermissionsEnum::WildcardPostsEverything))->toBeFalse();

    expect($user1->hasPermissionTo(TestRolePermissionsEnum::WildcardArticlesView))->toBeFalse();
    expect($user1->hasAnyPermission(TestRolePermissionsEnum::WildcardArticlesView))->toBeFalse();
});

it('can check wildcard permissions via roles', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $user1->assignRole('testRole');

    $permission1 = Permission::create(['name' => 'articles,projects.edit,view,create']);
    $permission2 = Permission::create(['name' => 'news.*.456']);
    $permission3 = Permission::create(['name' => 'posts']);

    $this->testUserRole->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('posts.create'))->toBeTrue();
    expect($user1->hasPermissionTo('news.create.456'))->toBeTrue();
    expect($user1->hasPermissionTo('projects.create'))->toBeTrue();
    expect($user1->hasPermissionTo('articles.view'))->toBeTrue();
    expect($user1->hasPermissionTo('articles.list'))->toBeFalse();
    expect($user1->hasPermissionTo('projects.list'))->toBeFalse();
});

it('clears wildcard index when assigning a role', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user1@test.com']);

    $permission = Permission::create(['name' => 'posts.*']);
    $this->testUserRole->givePermissionTo($permission);

    // Check permission before assigning role — this populates the wildcard index
    expect($user->hasPermissionTo('posts.create'))->toBeFalse();

    $user->assignRole('testRole');

    // After assigning the role, the wildcard index should be cleared
    expect($user->hasPermissionTo('posts.create'))->toBeTrue();
});

it('clears wildcard index when removing a role', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user1@test.com']);

    $permission = Permission::create(['name' => 'posts.*']);
    $this->testUserRole->givePermissionTo($permission);

    $user->assignRole('testRole');
    expect($user->hasPermissionTo('posts.create'))->toBeTrue();

    $user->removeRole('testRole');

    // After removing the role, the wildcard index should be cleared
    expect($user->hasPermissionTo('posts.create'))->toBeFalse();
});

it('can check custom wildcard permission', function () {
    app('config')->set('permission.enable_wildcard_permission', true);
    app('config')->set('permission.wildcard_permission', WildcardPermission::class);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission1 = Permission::create(['name' => 'articles:edit;view;create']);
    $permission2 = Permission::create(['name' => 'news:@']);
    $permission3 = Permission::create(['name' => 'posts:@']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('posts:create'))->toBeTrue();
    expect($user1->hasPermissionTo('posts:create:123'))->toBeTrue();
    expect($user1->hasPermissionTo('posts:@'))->toBeTrue();
    expect($user1->hasPermissionTo('articles:view'))->toBeTrue();
    expect($user1->hasPermissionTo('posts.*'))->toBeFalse();
    expect($user1->hasPermissionTo('articles.view'))->toBeFalse();
    expect($user1->hasPermissionTo('projects:view'))->toBeFalse();
});

it('can check custom wildcard permissions via roles', function () {
    app('config')->set('permission.enable_wildcard_permission', true);
    app('config')->set('permission.wildcard_permission', WildcardPermission::class);

    $user1 = User::create(['email' => 'user1@test.com']);

    $user1->assignRole('testRole');

    $permission1 = Permission::create(['name' => 'articles;projects:edit;view;create']);
    $permission2 = Permission::create(['name' => 'news:@:456']);
    $permission3 = Permission::create(['name' => 'posts']);

    $this->testUserRole->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('posts:create'))->toBeTrue();
    expect($user1->hasPermissionTo('news:create:456'))->toBeTrue();
    expect($user1->hasPermissionTo('projects:create'))->toBeTrue();
    expect($user1->hasPermissionTo('articles:view'))->toBeTrue();
    expect($user1->hasPermissionTo('news.create.456'))->toBeFalse();
    expect($user1->hasPermissionTo('projects.create'))->toBeFalse();
    expect($user1->hasPermissionTo('articles:list'))->toBeFalse();
    expect($user1->hasPermissionTo('projects:list'))->toBeFalse();
});

it('can check non wildcard permissions', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission1 = Permission::create(['name' => 'edit articles']);
    $permission2 = Permission::create(['name' => 'create news']);
    $permission3 = Permission::create(['name' => 'update comments']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('edit articles'))->toBeTrue();
    expect($user1->hasPermissionTo('create news'))->toBeTrue();
    expect($user1->hasPermissionTo('update comments'))->toBeTrue();
});

it('can verify complex wildcard permissions', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission1 = Permission::create(['name' => '*.create,update,delete.*.test,course,finance']);
    $permission2 = Permission::create(['name' => 'papers,posts,projects,orders.*.test,test1,test2.*']);
    $permission3 = Permission::create(['name' => 'User::class.create,edit,view']);

    $user1->givePermissionTo([$permission1, $permission2, $permission3]);

    expect($user1->hasPermissionTo('invoices.delete.367463.finance'))->toBeTrue();
    expect($user1->hasPermissionTo('projects.update.test2.test3'))->toBeTrue();
    expect($user1->hasPermissionTo('User::class.edit'))->toBeTrue();
    expect($user1->hasPermissionTo('User::class.delete'))->toBeFalse();
    expect($user1->hasPermissionTo('User::class.*'))->toBeFalse();
});

it('throws exception when wildcard permission is not properly formatted', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission = Permission::create(['name' => '*..']);

    $user1->givePermissionTo([$permission]);

    expect(fn () => $user1->hasPermissionTo('invoices.*'))
        ->toThrow(WildcardPermissionNotProperlyFormatted::class);
});

it('throws exception when wildcard permission class does not implement contract', function () {
    app('config')->set('permission.enable_wildcard_permission', true);
    app('config')->set('permission.wildcard_permission', User::class);

    $user1 = User::create(['email' => 'user1@test.com']);

    expect(fn () => $user1->hasPermissionTo('posts.create'))
        ->toThrow(WildcardPermissionNotImplementsContract::class);
});

it('throws exception when a comma-separated wildcard subpart is blank', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user1 = User::create(['email' => 'user1@test.com']);

    $permission = Permission::create(['name' => 'articles,,edit']);

    $user1->givePermissionTo([$permission]);

    expect(fn () => $user1->hasPermissionTo('articles.edit'))
        ->toThrow(WildcardPermissionNotProperlyFormatted::class);
});

it('can verify permission instances not assigned to user', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    $userPermission = Permission::create(['name' => 'posts.*']);
    $permissionToVerify = Permission::create(['name' => 'posts.create']);

    $user->givePermissionTo([$userPermission]);

    expect($user->hasPermissionTo('posts.create'))->toBeTrue();
    expect($user->hasPermissionTo('posts.create.123'))->toBeTrue();
    expect($user->hasPermissionTo($permissionToVerify->id))->toBeTrue();
    expect($user->hasPermissionTo($permissionToVerify))->toBeTrue();
});

it('can verify permission instances assigned to user', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    $userPermission = Permission::create(['name' => 'posts.*']);
    $permissionToVerify = Permission::create(['name' => 'posts.create']);

    $user->givePermissionTo([$userPermission, $permissionToVerify]);

    expect($user->hasPermissionTo('posts.create'))->toBeTrue();
    expect($user->hasPermissionTo('posts.create.123'))->toBeTrue();
    expect($user->hasPermissionTo($permissionToVerify))->toBeTrue();
    expect($user->hasPermissionTo($userPermission))->toBeTrue();
});

it('can verify integers as strings', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    $userPermission = Permission::create(['name' => '8']);

    $user->givePermissionTo([$userPermission]);

    expect($user->hasPermissionTo('8'))->toBeTrue();
});

it('throws exception when permission has invalid arguments', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    expect(fn () => $user->hasPermissionTo(['posts.create']))
        ->toThrow(WildcardPermissionInvalidArgument::class);
});

it('throws exception when permission id not exists', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    expect(fn () => $user->hasPermissionTo(6))
        ->toThrow(PermissionDoesNotExist::class);
});

it('builds the expected wildcard index', function () {
    app('config')->set('permission.enable_wildcard_permission', true);

    $user = User::create(['email' => 'user@test.com']);

    $user->givePermissionTo([
        Permission::create(['name' => 'posts.create,edit.own']),
        Permission::create(['name' => 'news.*']),
    ]);

    expect((new BaseWildcardPermission($user))->getIndex())->toBe([
        'web' => [
            'posts' => [
                'create' => ['own' => ['' => true]],
                'edit' => ['own' => ['' => true]],
            ],
            'news' => ['*' => ['' => true]],
        ],
    ]);
});

it('preserves deep wildcard permission boundaries with multiple subparts', function (string $wildcardClass) {
    app('config')->set('permission.enable_wildcard_permission', true);
    app('config')->set('permission.wildcard_permission', $wildcardClass);

    $user = User::create(['email' => 'user@test.com']);

    $delimiters = [
        '.' => $wildcardClass::PART_DELIMITER,
        ',' => $wildcardClass::SUBPART_DELIMITER,
        '*' => $wildcardClass::WILDCARD_TOKEN,
    ];

    $user->givePermissionTo(Permission::create([
        'name' => strtr('tenant,team.project,invoice.read,write.*.region.eu,us.owner.active.v1.detail', $delimiters),
    ]));

    foreach ([
        'tenant.project.read.123.region.eu.owner.active.v1.detail' => true,
        'team.invoice.write.456.region.us.owner.active.v1.detail' => true,
        'team.project.read.123.region.us.owner.active.v1.detail.extra' => true,
        'tenant.invoice.write.123.region.eu.owner.active.v1.detail' => true,
        'other.project.read.123.region.eu.owner.active.v1.detail' => false,
        'tenant.other.read.123.region.eu.owner.active.v1.detail' => false,
        'tenant.project.delete.123.region.eu.owner.active.v1.detail' => false,
        'tenant.project.read.123.region.uk.owner.active.v1.detail' => false,
        'tenant.project.read.123.region.eu.owner.inactive.v1.detail' => false,
        'tenant.project.read.123.region.eu.owner.active.v2.detail' => false,
        'tenant.project.read.123.region.eu.owner.active.v1' => false,
    ] as $permission => $expected) {
        expect($user->hasPermissionTo(strtr($permission, $delimiters)))->toBe($expected);
        expect($user->hasPermissionTo(strtr($permission, $delimiters), 'api'))->toBeFalse();
    }
})->with([
    'default delimiters' => BaseWildcardPermission::class,
    'custom delimiters' => WildcardPermission::class,
]);
