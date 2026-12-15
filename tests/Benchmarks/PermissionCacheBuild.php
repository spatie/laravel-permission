<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

it('measures cache build time and peak memory', function () {
    $this->setUpTeams();

    $roleCount = (int) (getenv('BENCH_ROLES') ?: 2000);
    $permissionCount = (int) (getenv('BENCH_PERMISSIONS') ?: 77);
    $linksPerRole = min((int) (getenv('BENCH_LINKS_PER_ROLE') ?: 33), $permissionCount);

    $permissionIds = [];
    for ($index = 0; $index < $permissionCount; $index++) {
        $permissionIds[] = DB::table('permissions')->insertGetId(['name' => "bench-{$index}", 'guard_name' => 'web']);
    }

    $roles = [];
    for ($index = 0; $index < $roleCount; $index++) {
        $roles[] = ['name' => 'bench-role-'.($index % 30), 'guard_name' => 'web', 'team_test_id' => intdiv($index, 30) + 10];
    }
    foreach (array_chunk($roles, 500) as $chunk) {
        DB::table('roles')->insert($chunk);
    }
    $roleIds = DB::table('roles')->where('name', 'like', 'bench-role-%')->pluck('id')->all();

    $links = [];
    foreach ($roleIds as $position => $roleId) {
        for ($offset = 0; $offset < $linksPerRole; $offset++) {
            $links[] = ['permission_test_id' => $permissionIds[($position + $offset) % $permissionCount], 'role_test_id' => $roleId];
        }
        if (count($links) >= 5000) {
            DB::table('role_has_permissions')->insert($links);
            $links = [];
        }
    }
    if ($links) {
        DB::table('role_has_permissions')->insert($links);
    }
    unset($roles, $chunk, $links);

    $registrar = getenv('BENCH_EAGER_LOADING')
        ? new class(app('cache')) extends PermissionRegistrar
        {
            protected function getPermissionsWithRoles(): Collection
            {
                return $this->permissionClass::select()->with('roles')->get();
            }
        }
    : app(PermissionRegistrar::class);
    $times = [];
    DB::enableQueryLog();
    for ($run = 0; $run < 3; $run++) {
        $registrar->forgetCachedPermissions();
        $registrar->clearPermissionsCollection();
        DB::flushQueryLog();
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $start = hrtime(true);
        $registrar->getPermissions();
        $times[] = (hrtime(true) - $start) / 1e6;
        $buildPeak = memory_get_peak_usage() - $before;
    }
    sort($times);
    $queryCount = count(DB::getQueryLog());

    fwrite(STDOUT, json_encode([
        'roles' => count($roleIds),
        'permissions' => $permissionCount,
        'role_permission_links' => DB::table('role_has_permissions')->count(),
        'build_ms' => round($times[1]),
        'build_peak_bytes' => $buildPeak,
        'queries' => $queryCount,
        'cache_sha256' => hash('sha256', serialize($registrar->getCacheRepository()->get($registrar->cacheKey))),
    ], JSON_PRETTY_PRINT).PHP_EOL);

    expect($registrar->getPermissions())->toHaveCount($permissionCount + 5);
});
