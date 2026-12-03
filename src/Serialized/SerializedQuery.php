<?php

namespace Grease\Serialized;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;

/**
 * An Eloquent query that returns each result as the array `toArray()` would produce, without
 * building models: `Post::with('author')->latest()->greased()->paginate(50)`.
 *
 * Rows come straight from the query builder (`toBase()`), including every eager load, and a
 * {@see SerializationPlan} turns each one into its array. JSON of the result is byte-identical to
 * JSON of the ordinary query, so a controller can return it unchanged. Anything not reproduced
 * exactly (see the plan, plus the relation and query checks below) falls back to the ordinary
 * path and converts its models with `toArray()`.
 *
 * Spike scope: `belongsTo`, `hasOne` and `hasMany` eager loads (nested too), and `get`,
 * `paginate`, `first` and `find`.
 */
final class SerializedQuery
{
    /** Throw instead of falling back, to find queries that never take the fast path. */
    public static bool $strict = false;

    /**
     * Also run the ordinary query and throw {@see SerializedMismatch} if the JSON differs. Meant
     * for local and testing: it doubles the work, but proves the fast path on your real data.
     */
    public static bool $verify = false;

    /**
     * Called with the reason and the query whenever the fast path isn't taken, so an app can log
     * which queries fall back.
     *
     * @var (Closure(Fallback, Builder): void)|null
     */
    public static ?Closure $reportFallback = null;

    public function __construct(private Builder $builder) {}

    /**
     * Vouch that these appended accessors read only the row's own columns, so models using them
     * can take the fast path. See {@see SerializationPlan::trustAppends()}.
     *
     * @param  class-string<Model>  $class
     * @param  array<int, string>  $appends
     */
    public static function trustAppends(string $class, array $appends): void
    {
        SerializationPlan::trustAppends($class, $appends);
    }

    /**
     * @param  array<int, string>|string  $columns
     * @return Collection<int, array<string, mixed>>
     */
    public function get(array|string $columns = ['*']): Collection
    {
        // A collection returned from a controller is encoded through each model's jsonSerialize().
        return $this->run((array) $columns, viaJsonSerialize: true);
    }

    /**
     * @param  array<int, string>  $columns
     * @param  bool  $viaJsonSerialize  whether the ordinary result would be encoded through each
     *                                  model's `jsonSerialize()` (a collection or a model) rather
     *                                  than `toArray()` (a paginator's items)
     * @return Collection<int, array<string, mixed>>
     */
    private function run(array $columns, bool $viaJsonSerialize): Collection
    {
        $ordinary = fn (): array => $viaJsonSerialize
            ? $this->builder->get($columns)->jsonSerialize()
            : $this->builder->get($columns)->toArray();

        try {
            if ($viaJsonSerialize && SerializationPlan::isOverridden($this->builder->getModel(), 'jsonSerialize')) {
                throw new Fallback('model overrides jsonSerialize()');
            }

            $result = $this->fetch($this->builder, $columns)[1];
        } catch (Fallback $reason) {
            if (self::$reportFallback !== null) {
                (self::$reportFallback)($reason, $this->builder);
            }

            if (self::$strict) {
                throw $reason;
            }

            return new Collection($ordinary());
        }

        if (self::$verify) {
            SerializedMismatch::assertSame($ordinary(), $result, $this->builder);
        }

        return new Collection($result);
    }

    /** @return array<string, mixed>|null */
    public function first(array|string $columns = ['*']): ?array
    {
        return (new self((clone $this->builder)->limit(1)))->get($columns)->first();
    }

    /** @return array<string, mixed>|null */
    public function find(int|string $id, array|string $columns = ['*']): ?array
    {
        return (new self((clone $this->builder)->whereKey($id)))->first($columns);
    }

    /**
     * Mirrors `Illuminate\Database\Eloquent\Builder::paginate()`, with array items.
     */
    public function paginate($perPage = null, $columns = ['*'], $pageName = 'page', $page = null, $total = null): LengthAwarePaginator
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);

        $total = value($total) ?? $this->builder->toBase()->getCountForPagination();

        $perPage = value($perPage, $total) ?: $this->builder->getModel()->getPerPage();

        // A paginator encodes its items with toArray(), so a jsonSerialize() override doesn't apply.
        $results = $total
            ? (new self((clone $this->builder)->forPage($page, $perPage)))->run((array) $columns, viaJsonSerialize: false)
            : new Collection;

        return Container::getInstance()->makeWith(LengthAwarePaginator::class, [
            'items' => $results, 'total' => $total, 'perPage' => $perPage, 'currentPage' => $page, 'options' => [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        ]);
    }

    /**
     * Run the query and its eager loads. Returns the raw rows (for matching relations) and the
     * serialized arrays, in the same order.
     *
     * @param  array<int, string>  $columns
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function fetch(Builder $builder, array $columns): array
    {
        $this->assertNoAfterQueryCallbacks($builder);

        $scoped = $builder->applyScopes();
        $model = $scoped->getModel();

        $this->assertNoRetrievedListeners($model);
        $this->assertNoAfterQueryCallbacks($scoped);

        $rows = [];

        foreach ($scoped->getQuery()->get($columns) as $row) {
            $rows[] = (array) $row;
        }

        // Like Builder::get(): no rows means no eager loading at all.
        if ($rows === []) {
            return [[], []];
        }

        $plan = SerializationPlan::for($model, array_keys($rows[0]));
        $out = array_map($plan->serialize(...), $rows);

        foreach ($scoped->getEagerLoads() as $name => $constraints) {
            if (! str_contains($name, '.')) {
                $this->eagerLoad($scoped, $plan, $rows, $out, $name, $constraints);
            }
        }

        return [$rows, $out];
    }

    /**
     * Mirrors `Builder::eagerLoadRelation()` for one relation, writing the related arrays into the
     * parents' output.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $out
     */
    private function eagerLoad(Builder $scoped, SerializationPlan $plan, array $rows, array &$out, string $name, Closure $constraints): void
    {
        $relation = $scoped->getRelation($name);
        $kind = match (get_class($relation)) {
            BelongsTo::class => 'belongsTo',
            HasOne::class => 'one',
            HasMany::class => 'many',
            default => throw new Fallback('unsupported relation type '.get_class($relation)),
        };

        if ($kind === 'belongsTo') {
            $parentKeys = array_map(fn (array $row) => $plan->readKey($row, $relation->getForeignKeyName()), $rows);

            // BelongsTo::getEagerModelKeys(): non-null, sorted, unique.
            $keys = array_values(array_filter($parentKeys, static fn ($key) => $key !== null));
            sort($keys);
            $keys = array_values(array_unique($keys));

            (function (array $keys): void {
                $this->whereInEager($this->whereInMethod($this->related, $this->ownerKey), $this->getQualifiedOwnerKeyName(), $keys);
            })->call($relation, $keys);
        } else {
            $parentKeys = array_map(fn (array $row) => $plan->readKey($row, $relation->getLocalKeyName()), $rows);

            // Relation::getKeys().
            $keys = (new Collection($parentKeys))->values()->unique(null, true)->sort()->all();

            (function (array $keys): void {
                $this->whereInEager($this->whereInMethod($this->parent, $this->localKey), $this->foreignKey, $keys, $this->getRelationQuery());
            })->call($relation, $keys);
        }

        $constraints($relation);

        $this->assertPlainRelation($relation);

        [$relatedRows, $relatedOut] = (fn () => $this->eagerKeysWereEmpty)->call($relation)
            ? [[], []]
            : $this->fetch($relation->getQuery(), ['*']);

        if (! $plan->includesRelation($name)) {
            return;
        }

        $key = $plan->relationKey($name);
        $values = $relatedRows === []
            ? array_fill(0, count($rows), $kind === 'many' ? [] : null)
            : $this->match($kind, $relation, $parentKeys, $relatedRows, $relatedOut);

        foreach ($values as $index => $value) {
            $out[$index][$key] = $value;
        }
    }

    /**
     * Mirrors `BelongsTo::match()` and `HasOneOrMany::matchOneOrMany()` on raw keys.
     *
     * @param  list<int|string|null>  $parentKeys
     * @param  list<array<string, mixed>>  $relatedRows
     * @param  list<array<string, mixed>>  $relatedOut
     * @return list<array<string, mixed>|list<array<string, mixed>>|null>
     */
    private function match(string $kind, Relation $relation, array $parentKeys, array $relatedRows, array $relatedOut): array
    {
        $relatedPlan = SerializationPlan::for($relation->getRelated(), array_keys($relatedRows[0]));
        $dictionary = [];

        if ($kind === 'belongsTo') {
            $ownerKey = $relation->getOwnerKeyName();

            foreach ($relatedRows as $index => $row) {
                $attribute = $relatedPlan->readKey($row, $ownerKey);

                if ($attribute !== null) {
                    $dictionary[$attribute] = $relatedOut[$index];
                }
            }

            return array_map(
                static fn ($attribute) => $attribute !== null && isset($dictionary[$attribute]) ? $dictionary[$attribute] : null,
                $parentKeys,
            );
        }

        $foreign = $relation->getForeignKeyName();

        foreach ($relatedRows as $index => $row) {
            $pairKey = $relatedPlan->readKey($row, $foreign);

            if ($pairKey !== null) {
                $dictionary[$pairKey][] = $relatedOut[$index];
            }
        }

        return array_map(static function ($key) use ($dictionary, $kind) {
            if ($key === null || ! isset($dictionary[$key])) {
                return $kind === 'many' ? [] : null;
            }

            return $kind === 'many' ? $dictionary[$key] : reset($dictionary[$key]);
        }, $parentKeys);
    }

    /** Defaults and inverse relations attach models the raw rows don't have. */
    private function assertPlainRelation(Relation $relation): void
    {
        $state = (fn () => [
            'withDefault' => property_exists($this, 'withDefault') ? $this->withDefault : null,
            'inverse' => property_exists($this, 'inverseRelationship') ? $this->inverseRelationship : null,
        ])->call($relation);

        if ($state['withDefault']) {
            throw new Fallback('relation uses withDefault()');
        }

        if ($state['inverse'] !== null) {
            throw new Fallback('relation uses chaperone()/inverse()');
        }
    }

    /** `afterQuery()` callbacks receive the model collection, which this path never builds. */
    private function assertNoAfterQueryCallbacks(Builder $builder): void
    {
        if ((fn () => $this->afterQueryCallbacks)->call($builder) !== []) {
            throw new Fallback('afterQuery() callback');
        }
    }

    /** Hydration fires `retrieved`; skipping it would silently skip the app's listeners. */
    private function assertNoRetrievedListeners(Model $model): void
    {
        $dispatcher = Model::getEventDispatcher();

        if ($dispatcher !== null && $dispatcher->hasListeners('eloquent.retrieved: '.$model::class)) {
            throw new Fallback('retrieved listener');
        }
    }
}
