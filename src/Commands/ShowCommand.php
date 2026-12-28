<?php

namespace Spatie\Permission\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Support\Config;
use Symfony\Component\Console\Helper\TableCell;

use function Illuminate\Support\enum_value;

class ShowCommand extends Command
{
    protected $signature = 'permission:show
            {guard? : The name of the guard}
            {style? : The display style (default|borderless|compact|box)}';

    protected $description = 'Show a table of roles and permissions per guard';

    public function handle(): int
    {
        $permissionClass = app(PermissionContract::class);
        $roleClass = app(RoleContract::class);
        $teamsEnabled = Config::teamsEnabled();
        $team_key = Config::teamForeignKey();

        $style = $this->argument('style') ?? 'default';
        $guard = $this->argument('guard');

        if ($guard) {
            $guards = Collection::make([$guard]);
        } else {
            $guards = $permissionClass::pluck('guard_name')->merge($roleClass::pluck('guard_name'))->unique();
        }

        foreach ($guards as $guard) {
            $this->info("Guard: $guard");

            $roles = $roleClass::whereGuardName($guard)
                ->with('permissions')
                ->when($teamsEnabled, fn ($q) => $q->orderBy($team_key))
                ->orderBy('name')->get()->mapWithKeys(fn ($role) => [
                    enum_value($role->name).'_'.($teamsEnabled ? ($role->$team_key ?: '') : '') => [
                        'permissions' => $role->permissions->pluck($permissionClass->getKeyName()),
                        $team_key => $teamsEnabled ? $role->$team_key : null,
                    ],
                ]);

            $permissions = $permissionClass::whereGuardName($guard)->orderBy('name')->pluck('name', $permissionClass->getKeyName());

            $body = $permissions->map(fn ($permission, $id) => $roles->map(
                fn (array $role_data) => $role_data['permissions']->contains($id) ? ' ✔' : ' ·'
            )->prepend($permission)
            );

            $roleNames = $roles->keys()->map(function ($val) {
                $name = explode('_', $val);
                array_pop($name);

                return implode('_', $name);
            })->prepend(new TableCell(''))->toArray();

            $headers = $roleNames;

            if ($teamsEnabled) {
                // groupBy() keys each group by its team id ('' for global roles).
                $teams = $roles->groupBy($team_key)->map(
                    fn ($group, $id) => new TableCell('Team ID: '.($id === '' ? 'NULL' : $id), ['colspan' => $group->count()])
                )->values()->prepend(new TableCell(''))->toArray();

                $headers = [$teams, $roleNames];
            }

            $this->table($headers, $body->toArray(), $style);
        }

        return self::SUCCESS;
    }
}
