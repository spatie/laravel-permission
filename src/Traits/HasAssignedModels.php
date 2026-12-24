<?php

namespace Spatie\Permission\Traits;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;
use Spatie\Permission\Support\Config;

trait HasAssignedModels
{
    /**
     * Assign this role to the given models without removing existing assignments.
     *
     * @param  Model|int|string|array<int, Model|int|string>|Collection<int, Model|int|string>  $models
     * @return $this
     */
    public function assignToModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        if (! $this->exists) {
            return $this;
        }

        $teamPivot = $this->teamPivot();

        foreach ($this->groupModelsByMorphClass($models, $modelClass) as $morphClass => $ids) {
            $relation = $this->relationForModel($morphClass);
            $existingIds = $relation->newPivotQuery()->pluck(Config::morphKey())->all();

            $relation->attach(array_diff($ids, $existingIds), $teamPivot);
        }

        $this->unsetRelation('users');
        $this->invalidateWildcardPermissionIndex($models);

        return $this;
    }

    /**
     * Remove this role from the given models.
     *
     * @param  Model|int|string|array<int, Model|int|string>|Collection<int, Model|int|string>  $models
     * @return $this
     */
    public function removeFromModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        foreach ($this->groupModelsByMorphClass($models, $modelClass) as $morphClass => $ids) {
            $this->relationForModel($morphClass)->detach($ids);
        }

        $this->unsetRelation('users');
        $this->invalidateWildcardPermissionIndex($models);

        return $this;
    }

    /**
     * Remove all current model associations and set the given ones.
     *
     * @param  Model|int|string|array<int, Model|int|string>|Collection<int, Model|int|string>  $models
     * @return $this
     */
    public function syncModels(array|Collection|Model|int|string $models, ?string $modelClass = null): static
    {
        $groupedModels = $this->groupModelsByMorphClass($models, $modelClass);

        $this->getConnection()->transaction(function () use ($groupedModels) {
            if ($this->exists) {
                $this->newPivotQueryForRole()->delete();
            }

            $teamPivot = $this->teamPivot();

            foreach ($groupedModels as $morphClass => $ids) {
                $this->relationForModel($morphClass)->attach($ids, $teamPivot);
            }
        });

        $this->unsetRelation('users');
        $this->invalidateWildcardPermissionIndex($models);

        return $this;
    }

    /**
     * Forget cached wildcard permission indexes after assignments change.
     *
     * The affected models are not all known here (syncing also removes
     * models that were not passed in, and raw ids have no instance), so
     * every index is forgotten and rebuilt on the next permission check.
     * Model instances that were passed in also drop their loaded roles
     * relation, so it is reloaded instead of rebuilding from stale roles.
     */
    private function invalidateWildcardPermissionIndex(array|Collection|Model|int|string $models): void
    {
        $models = $models instanceof Collection ? $models->all() : Arr::wrap($models);

        foreach (Arr::flatten($models) as $model) {
            if ($model instanceof Model) {
                $model->unsetRelation('roles');
            }
        }

        app(PermissionRegistrar::class)->forgetWildcardPermissionIndex();
    }

    /**
     * Build a morphedByMany relation pointing to a specific model class.
     *
     * With teams enabled, the relation only covers assignments in the current team.
     */
    protected function relationForModel(string $modelClass): MorphToMany
    {
        $relation = $this->morphedByMany(
            $modelClass,
            'model',
            Config::modelHasRolesTable(),
            app(PermissionRegistrar::class)->pivotRole,
            Config::morphKey(),
        );

        if (! Config::teamsEnabled()) {
            return $relation;
        }

        return $relation->wherePivot(Config::teamForeignKey(), getPermissionsTeamId());
    }

    /**
     * Group the given models by class, deduplicating IDs within each class.
     *
     * @param  Model|int|string|array<int, Model|int|string>|Collection<int, Model|int|string>  $models
     * @return array<class-string, list<int|string>>
     */
    private function groupModelsByMorphClass(
        array|Collection|Model|int|string $models,
        ?string $modelClass,
    ): array {
        return collect(Arr::flatten(Arr::wrap($models)))
            ->reject(fn ($value) => $value === null || $value === '')
            ->reduce(function (array $grouped, $value) use ($modelClass) {
                $class = $value instanceof Model ? $value::class : $this->resolveDefaultModelClass($modelClass);
                $id = $value instanceof Model ? $value->getKey() : $value;

                // IDs from requests often arrive as strings while model keys are
                // ints; 1 and "1" are the same model and must not attach twice.
                $seen = array_map(fn ($seenId) => (string) $seenId, $grouped[$class] ?? []);

                if (! in_array((string) $id, $seen, strict: true)) {
                    $grouped[$class][] = $id;
                }

                return $grouped;
            }, []);
    }

    /**
     * Resolve the model class to use when raw IDs are passed.
     */
    private function resolveDefaultModelClass(?string $modelClass): string
    {
        return $modelClass
            ?? config('permission.models.default_model')
            ?? getModelForGuard($this->attributes['guard_name'] ?? config('auth.defaults.guard'));
    }

    /**
     * @return array<string, int|string|null>
     */
    private function teamPivot(): array
    {
        if (! Config::teamsEnabled()) {
            return [];
        }

        return [Config::teamForeignKey() => getPermissionsTeamId()];
    }

    private function newPivotQueryForRole(): Builder
    {
        return $this->getConnection()
            ->table(Config::modelHasRolesTable())
            ->where(app(PermissionRegistrar::class)->pivotRole, $this->getKey())
            ->when(
                Config::teamsEnabled(),
                fn (Builder $query) => $query->where(Config::teamForeignKey(), getPermissionsTeamId())
            );
    }
}
