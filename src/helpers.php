<?php

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Guard;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;

if (! function_exists('getModelForGuard')) {
    function getModelForGuard(string $guard): ?string
    {
        return Guard::getModelForGuard($guard);
    }
}

if (! function_exists('setPermissionsTeamId')) {
    function setPermissionsTeamId(int|string|Model|null $id): void
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($id);
    }
}

if (! function_exists('getPermissionsTeamId')) {
    function getPermissionsTeamId(): int|string|null
    {
        return app(PermissionRegistrar::class)->getPermissionsTeamId();
    }
}

if (! function_exists('runOnAnotherTeam')) {
    /**
     * Run a callback within another team's context, then restore the original context.
     */
    function runOnAnotherTeam(int|string|Model $team, Model&Authenticatable $user, callable $callback): mixed
    {
        $teamModel = Config::teamModel();

        if ($team instanceof Model && ! ($team instanceof $teamModel)) {
            throw new InvalidArgumentException('The team must be an instance of the configured team model.');
        }

        $teamId = $team instanceof Model ? $team->getKey() : $team;

        if (! $teamModel::query()->whereKey($teamId)->exists()) {
            throw new InvalidArgumentException("Team with ID $teamId does not exist.");
        }

        $registrar = app(PermissionRegistrar::class);
        $currentTeam = getPermissionsTeamId();

        try {
            setPermissionsTeamId($teamId);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $registrar->forgetWildcardPermissionIndex($user);

            return $callback();
        } finally {
            setPermissionsTeamId($currentTeam);
            $user->unsetRelation('roles')->unsetRelation('permissions');
            $registrar->forgetWildcardPermissionIndex($user);
        }
    }
}
