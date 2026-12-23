<?php

namespace Spatie\Permission\Relations;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression as RawExpression;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * A MorphToMany whose pivot table can hold several rows for the same related model.
 * Eloquent counts with `count(*)`, which ignores `distinct()`, so count the related keys instead.
 */
class DistinctMorphToMany extends MorphToMany
{
    public function addConstraints()
    {
        $this->query->distinct();

        parent::addConstraints();
    }

    public function count($columns = '*')
    {
        $query = $this->query->toBase();

        if ($columns === '*' && $this->countsRelatedKeys($query)) {
            $columns = $this->getQualifiedRelatedKeyName();
        }

        return $query->count($columns);
    }

    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null)
    {
        $query = $this->query->toBase();

        // Eloquent already counts grouped queries through a subquery.
        $total = ! $query->groups && $this->countsRelatedKeys($query, $columns)
            ? fn () => $query->getCountForPagination([$this->getQualifiedRelatedKeyName()])
            : null;

        $this->query->addSelect($this->shouldSelect($columns));

        /** @var LengthAwarePaginator<int, Model&object{pivot: MorphPivot}> $paginator */
        $paginator = $this->query->paginate($perPage, $columns, $pageName, $page, $total);

        $this->hydratePivotRelation($paginator->items());

        return $paginator;
    }

    /**
     * Used by `withCount()`, `loadCount()` and `has()`.
     *
     * @param  array<mixed>|string|Expression  $columns
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        $existenceQuery = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        if (! $this->pivotColumns && $columns instanceof Expression && $columns->getValue($query->getQuery()->getGrammar()) === 'count(*)') {
            $key = $query->getQuery()->getGrammar()->wrap($this->getQualifiedRelatedKeyName());

            $existenceQuery->select(new RawExpression("count(distinct {$key})"));
        }

        return $existenceQuery;
    }

    /**
     * Extra pivot columns, or columns of another table, can return a related model more than once.
     * Having and union queries are counted through a subquery, where the key's table is not visible.
     * The relation's own pivot columns, which fetching leaves on the query, do not add rows.
     *
     * @param  array<mixed>  $columns
     */
    protected function countsRelatedKeys(QueryBuilder $query, array $columns = ['*']): bool
    {
        if ($this->pivotColumns || $query->havings || $query->unions) {
            return false;
        }

        return collect($columns === ['*'] ? [] : $columns)
            ->merge($query->columns)
            ->every(fn ($column) => is_string($column)
                && (str_starts_with($column, $this->related->qualifyColumn('')) || in_array($column, $this->aliasedPivotColumns(), true)));
    }
}
