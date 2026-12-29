<?php

namespace Spatie\Permission;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use ReflectionClass;

class Guard
{
    /**
     * Return a collection of guard names suitable for the $model,
     * as indicated by the presence of a $guard_name property or a guardName() method on the model.
     *
     * @param  string|Model  $model  model class object or name
     */
    public static function getNames(string|Model $model): Collection
    {
        $class = is_object($model) ? $model::class : $model;

        if (is_object($model)) {
            if (method_exists($model, 'guardName')) {
                $guardName = $model->guardName();
            } else {
                $guardName = $model->getAttributeValue('guard_name');
            }
        }

        if (! isset($guardName)) {
            $guardName = (new ReflectionClass($class))->getDefaultProperties()['guard_name'] ?? null;
        }

        if ($guardName) {
            return collect($guardName);
        }

        return self::getConfigAuthGuards($class);
    }

    /**
     * Get the model class associated with a given provider.
     */
    protected static function getProviderModel(string $provider): ?string
    {
        // Get the provider configuration
        $providerConfig = config("auth.providers.{$provider}");

        // Handle LDAP provider or standard Eloquent provider
        if (isset($providerConfig['driver']) && $providerConfig['driver'] === 'ldap') {
            return $providerConfig['database']['model'] ?? null;
        }

        return $providerConfig['model'] ?? null;
    }

    /**
     * Get list of relevant guards for the $class model based on config(auth) settings.
     *
     * Lookup flow:
     * - get names of models for guards defined in auth.guards where a provider is set
     * - filter for provider models matching the model $class being checked
     * - keys() gives just the names of the matched guards
     * - return collection of guard names
     */
    protected static function getConfigAuthGuards(string $class): Collection
    {
        return collect(config('auth.guards'))
            ->map(function ($guard) {
                if (! isset($guard['provider'])) {
                    return null;
                }

                return static::getProviderModel($guard['provider']);
            })
            ->filter(fn ($model) => $class === $model)
            ->keys();
    }

    /**
     * Get the model associated with a given guard name.
     */
    public static function getModelForGuard(string $guard): ?string
    {
        // Get the provider configuration for the given guard
        $provider = config("auth.guards.{$guard}.provider");

        if (! $provider) {
            return null;
        }

        return static::getProviderModel($provider);
    }

    /**
     * Lookup a guard name relevant for the $class model and the current user.
     *
     * @param  string|Model  $class  model class object or name
     */
    public static function getDefaultName(string|Model $class): string
    {
        $default = config('auth.defaults.guard');

        $possible_guards = static::getNames($class);

        // return current-detected auth.defaults.guard if it matches one of those that have been checked
        if ($possible_guards->contains($default)) {
            return $default;
        }

        if ($possible_guards->isNotEmpty()) {
            return $possible_guards->first();
        }

        return static::getDefaultNameForUnmappedClass($class, $default);
    }

    /**
     * The guard older versions picked for a role or permission looked up without a guard name, when it
     * differs from getDefaultName(). Lookups try it second, so rows created with it are still found.
     */
    public static function getLegacyDefaultName(string|Model $class): ?string
    {
        $default = config('auth.defaults.guard');

        if (static::getNames($class)->isNotEmpty() || $default === static::getDefaultName($class)) {
            return null;
        }

        return $default;
    }

    /**
     * Roles and permissions do not belong to a guard's provider. When the default guard has no
     * provider either (like Sanctum's), keep it only if some user model can use it. Otherwise
     * use the guard the first user model resolves to, so new roles can be assigned to users.
     */
    protected static function getDefaultNameForUnmappedClass(string|Model $class, string $default): string
    {
        if (static::getModelForGuard($default) !== null) {
            return $default;
        }

        $class = is_object($class) ? $class::class : $class;

        $userGuards = collect(config('auth.guards'))
            ->keys()
            ->map(fn ($guard) => static::getModelForGuard($guard))
            ->filter(fn ($model) => $model !== null && $model !== $class)
            ->unique()
            ->map(fn ($model) => static::getNames($model));

        if ($userGuards->isEmpty() || $userGuards->contains(fn ($guards) => $guards->contains($default))) {
            return $default;
        }

        return $userGuards->first()->first() ?? $default;
    }

    public static function getPermissionGuard(object $user, ?string $guard): ?string
    {
        return static::getNames($user instanceof Model ? $user : $user::class)->contains($guard)
            ? $guard
            : null;
    }

    /**
     * Lookup a passport guard
     */
    public static function getPassportClient(?string $guard): ?Authorizable
    {
        $guards = collect(config('auth.guards'))->where('driver', 'passport');

        if (! $guards->count()) {
            return null;
        }

        $authGuard = Auth::guard($guards->keys()[0]);

        if (! method_exists($authGuard, 'client')) {
            return null;
        }

        $client = $authGuard->client();

        if (! $guard || ! $client) {
            return $client;
        }

        if (self::getNames($client)->contains($guard)) {
            return $client;
        }

        return null;
    }
}
