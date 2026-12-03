<?php

namespace Grease\Serialized;

use Closure;
use Grease\Concerns\HasGreasedSerialization;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ReflectionMethod;

/**
 * Turns a raw database row into exactly what `$model->attributesToArray()` would return for the
 * hydrated model, without building the model.
 *
 * A plan is compiled once per model class and column set, against a prototype instance of the
 * model. Every rule is either a direct copy of vanilla's behavior for that class (the hidden and
 * visible lists, the date and cast keys) or a fast transform that was probed against the
 * prototype's own cast code and only kept if it matched on every probe. Anything the plan can't
 * reproduce exactly throws {@see Fallback} at compile time, so the caller uses the normal path:
 *
 *   - appends, and accessors or `Attribute` methods on any returned column;
 *   - class-castable casts (`CastsAttributes`, `Castable`, `AsArrayObject`, …), whose value
 *     depends on per-instance state;
 *   - a column that is both a date and a cast;
 *   - overrides of the serialization methods or of `newCollection()`.
 *
 * Casts without a fast transform still run vanilla's own `addCastAttributesToArray()` on the
 * prototype, one key at a time. That's exact because, with class-castables excluded, a cast's
 * output depends only on the value passed in.
 */
final class SerializationPlan
{
    /** Storage timestamps a date fast path must agree with vanilla on before it is used. */
    private const DATE_PROBES = ['2026-01-01 00:00:00', '2026-03-04 09:10:11', '2024-12-31 23:59:59', '1999-02-28 07:08:09', '2020-06-15 13:45:30', '2026-07-01 12:00:00'];

    /** Values every fast cast transform must agree with vanilla on before it is used. */
    private const CAST_PROBES = [null, 0, 1, -7, '0', '1', '-7', '42', '', 'abc', '12abc', '1.5', 1.5, true, false, ' 3 '];

    /** @var array<string, self> */
    private static array $plans = [];

    /** @var array<string, true>|null */
    private ?array $visible;

    /** @var array<string, true>|null */
    private ?array $hidden;

    /** @var array<string, Closure(mixed): mixed> date and cast transforms, keyed by column */
    private array $transforms = [];

    /** @var array<string, Closure(mixed): mixed> getAttribute()-equivalent readers for relation keys */
    private array $keyReaders = [];

    /**
     * Appends the app has vouched for, by class (subclasses included).
     *
     * @var array<class-string, array<int, string>>
     */
    private static array $trustedAppends = [];

    /** @var array<int, string> trusted appends this plan computes, in vanilla's order */
    private array $appends = [];

    private function __construct(public readonly Model $prototype, array $columns)
    {
        $this->assertNoSerializationOverrides();

        $this->appends = $this->call('getArrayableAppends');
        $untrusted = array_diff($this->appends, self::trustedAppendsFor($prototype));

        if ($untrusted !== []) {
            throw new Fallback('appends ('.implode(', ', $untrusted).')');
        }

        $columnSet = array_flip($columns);

        if (array_intersect_key(array_flip($prototype->getMutatedAttributes()), $columnSet) !== []) {
            throw new Fallback('accessor on a returned column');
        }

        $visible = $prototype->getVisible();
        $hidden = $prototype->getHidden();
        $this->visible = $visible === [] ? null : array_fill_keys($visible, true);
        $this->hidden = $hidden === [] ? null : array_fill_keys($hidden, true);

        $dates = array_intersect_key(array_flip($prototype->getDates()), $columnSet);
        $casts = array_intersect_key($prototype->getCasts(), $columnSet);

        if (array_intersect_key($dates, $casts) !== []) {
            throw new Fallback('column is both a date and a cast');
        }

        foreach ($casts as $key => $type) {
            // isClassCastable() is also true for enums; castAttribute() checks enums first, and an
            // enum cast depends only on the value, so it stays on the plan.
            if ($this->call('isEnumCastable', $key)) {
                continue;
            }

            if ($this->call('isClassCastable', $key) || $this->call('isClassSerializable', $key)) {
                throw new Fallback("class-castable cast on {$key}");
            }
        }

        foreach (array_keys($dates) as $key) {
            $this->transforms[$key] = $this->dateTransform($key);
        }

        foreach ($casts as $key => $type) {
            $this->transforms[$key] = $this->castTransform($key);
        }
    }

    /**
     * The plan for this model class and column set, compiled on first use.
     *
     * @param  array<int, string>  $columns
     */
    public static function for(Model $model, array $columns): self
    {
        // The date rewrites are certified for one timezone and connection date format.
        return self::$plans[$model::class.'|'.$model->getConnectionName().'|'.date_default_timezone_get().'|'.implode(',', $columns)]
            ??= new self($model->newInstance(), $columns);
    }

    /** Forget every compiled plan (tests, or after changing a model's config at runtime). */
    public static function flush(): void
    {
        self::$plans = [];
    }

    /**
     * Vouch that these appended accessors on this class (and its subclasses) read only the row's
     * own columns: no relations, nothing that differs between a freshly built model and the one
     * Eloquent would have hydrated. The plan then computes them on a lightweight model built from
     * the row. Use verify mode to check the promise on real data.
     *
     * @param  class-string<Model>  $class
     * @param  array<int, string>  $appends
     */
    public static function trustAppends(string $class, array $appends): void
    {
        self::$trustedAppends[$class] = array_values(array_unique([...self::$trustedAppends[$class] ?? [], ...$appends]));
        self::flush();
    }

    /** Forget every trusted append (tests). */
    public static function forgetTrustedAppends(): void
    {
        self::$trustedAppends = [];
        self::flush();
    }

    /** @return array<int, string> */
    private static function trustedAppendsFor(Model $model): array
    {
        $trusted = [];

        foreach (self::$trustedAppends as $class => $appends) {
            if ($model instanceof $class) {
                array_push($trusted, ...$appends);
            }
        }

        return $trusted;
    }

    /**
     * The row as `attributesToArray()` would return it.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function serialize(array $row): array
    {
        $raw = $row;

        if ($this->visible !== null) {
            $row = array_intersect_key($row, $this->visible);
        }

        if ($this->hidden !== null) {
            $row = array_diff_key($row, $this->hidden);
        }

        foreach ($this->transforms as $key => $transform) {
            if (array_key_exists($key, $row)) {
                $row[$key] = $transform($row[$key]);
            }
        }

        if ($this->appends !== []) {
            // attributesToArray()'s last step, on a model built from this row's raw attributes.
            $model = $this->prototype->newFromBuilder($raw);

            foreach ($this->appends as $key) {
                $row[$key] = self::mutateForArray($model, $key);
            }
        }

        return $row;
    }

    /** `Model::mutateAttributeForArray($key, null)`, the call vanilla makes for each append. */
    private static function mutateForArray(Model $model, string $key): mixed
    {
        static $mutate = null;
        $mutate ??= Closure::bind(static fn (Model $model, string $key): mixed => $model->mutateAttributeForArray($key, null), null, Model::class);

        return $mutate($model, $key);
    }

    /**
     * Whether `relationsToArray()` would include a relation with this name: the same hidden and
     * visible filter `getArrayableItems()` applies to relations.
     */
    public function includesRelation(string $name): bool
    {
        return ($this->visible === null || isset($this->visible[$name]))
            && ($this->hidden === null || ! isset($this->hidden[$name]));
    }

    /** The key a relation is serialized under, snake-cased when the model says so. */
    public function relationKey(string $name): string
    {
        return $this->prototype::$snakeAttributes ? Str::snake($name) : $name;
    }

    /**
     * What `$model->getAttribute($key)` returns for this row, for matching eager-loaded relations.
     * Only plain and primitive-cast keys are supported, and the value must be an int or string,
     * which is all Eloquent's dictionary matching treats as a plain array key.
     *
     * @param  array<string, mixed>  $row
     */
    public function readKey(array $row, string $key): int|string|null
    {
        if (! array_key_exists($key, $row)) {
            throw new Fallback("relation key {$key} not selected");
        }

        $reader = $this->keyReaders[$key] ??= $this->keyReader($key);
        $value = $reader($row[$key]);

        if ($value !== null && ! is_int($value) && ! is_string($value)) {
            throw new Fallback("relation key {$key} is not an int or string");
        }

        return $value;
    }

    private function keyReader(string $key): Closure
    {
        $prototype = $this->prototype;

        if ($prototype->hasGetMutator($key) || $prototype->hasAttributeGetMutator($key)) {
            throw new Fallback("accessor on relation key {$key}");
        }

        if ($prototype->hasCast($key)) {
            if ($this->call('isClassCastable', $key) || $this->call('isEnumCastable', $key)) {
                throw new Fallback("non-primitive cast on relation key {$key}");
            }

            return fn (mixed $value): mixed => $this->call('castAttribute', $key, $value);
        }

        if (in_array($key, $prototype->getDates(), true)) {
            throw new Fallback("date relation key {$key}");
        }

        return static fn (mixed $value): mixed => $value;
    }

    private function dateTransform(string $key): Closure
    {
        return $this->storageDateTransform($this->bound(fn (mixed $value): mixed => $this->addDateAttributesToArray([$key => $value])[$key]));
    }

    /**
     * A fast path for a column the model serializes as a date: if the model's real output for
     * every probe timestamp is a fixed rewrite of the stored string — the default UTC `toJSON()`
     * form, or the string unchanged — rewrite storage-shaped values directly. Anything else, and
     * any value that isn't a plain storage timestamp, goes through vanilla. Certified here against
     * the prototype, so it works whether or not the model uses Grease's traits.
     *
     * @param  Closure(mixed): mixed  $slow  vanilla's serialization of one value for this column
     */
    private function storageDateTransform(Closure $slow): Closure
    {
        $rewrites = [
            'utc_iso' => static fn (string $value): string => strtr($value, ' ', 'T').'.000000Z',
            'identity' => static fn (string $value): string => $value,
        ];

        foreach ($rewrites as $rewrite) {
            foreach (self::DATE_PROBES as $probe) {
                if ($rewrite($probe) !== $slow($probe)) {
                    continue 2;
                }
            }

            return static function (mixed $value) use ($rewrite, $slow): mixed {
                return is_string($value) && self::isStorageDate($value) ? $rewrite($value) : $slow($value);
            };
        }

        return $slow;
    }

    /** Bind a closure to the prototype once, so hot paths don't rebind on every value. */
    private function bound(Closure $closure): Closure
    {
        return Closure::bind($closure, $this->prototype, get_class($this->prototype));
    }

    private function castTransform(string $key): Closure
    {
        $slow = $this->bound(fn (mixed $value): mixed => $this->addCastAttributesToArray([$key => $value], [])[$key]);

        if (in_array($this->prototype->getCasts()[$key], ['datetime', 'immutable_datetime'], true)) {
            return $this->storageDateTransform($slow);
        }

        $fast = match ($this->prototype->getCasts()[$key]) {
            'int', 'integer' => static fn (mixed $value): ?int => $value === null ? null : (int) $value,
            'bool', 'boolean' => static fn (mixed $value): ?bool => $value === null ? null : (bool) $value,
            'string' => static fn (mixed $value): ?string => $value === null ? null : (string) $value,
            default => null,
        };

        if ($fast === null) {
            return $slow;
        }

        foreach (self::CAST_PROBES as $probe) {
            if ($fast($probe) !== $slow($probe)) {
                return $slow;
            }
        }

        return $fast;
    }

    /**
     * A valid, second-precision storage timestamp: the only shape the date fast path rewrites.
     * Mirrors `HasGreasedSerialization::greaseIsStorageDate()`, which is private to the trait and
     * too costly to reach through a bound closure once per value.
     */
    private static function isStorageDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && (int) $m[4] <= 23
            && (int) $m[5] <= 59
            && (int) $m[6] <= 59;
    }

    /** Call a protected or private method on the prototype. */
    private function call(string $method, mixed ...$arguments): mixed
    {
        return (fn () => $this->{$method}(...$arguments))->call($this->prototype);
    }

    /**
     * Refuse models that customize how they serialize: those overrides are what the plan replaces,
     * so it can't honor them. Methods defined by Eloquent itself or by Grease's traits are fine.
     * `jsonSerialize()` is checked separately by {@see SerializedQuery}, because only some entry
     * points encode through it.
     */
    private function assertNoSerializationOverrides(): void
    {
        foreach (['toArray', 'attributesToArray', 'relationsToArray', 'getArrayableAttributes',
            'getArrayableRelations', 'getArrayableItems', 'addDateAttributesToArray', 'addMutatedAttributesToArray',
            'addCastAttributesToArray', 'newFromBuilder', 'getAttribute', 'getAttributeValue'] as $method) {
            if (self::isOverridden($this->prototype, $method)) {
                throw new Fallback("model overrides {$method}()");
            }
        }

        if (get_class($this->prototype->newCollection()) !== EloquentCollection::class) {
            throw new Fallback('custom collection class');
        }
    }

    /**
     * Whether the model's own code (not Eloquent's, not Grease's traits) defines this method.
     * Grease is located from wherever its traits were actually loaded, so a vendored copy counts.
     */
    public static function isOverridden(Model $model, string $method): bool
    {
        static $greaseRoot = null;
        $greaseRoot ??= dirname((string) (new \ReflectionClass(HasGreasedSerialization::class))->getFileName(), 2).DIRECTORY_SEPARATOR;

        $file = (string) (new ReflectionMethod($model, $method))->getFileName();

        return ! str_contains($file, DIRECTORY_SEPARATOR.'Illuminate'.DIRECTORY_SEPARATOR.'Database'.DIRECTORY_SEPARATOR.'Eloquent'.DIRECTORY_SEPARATOR)
            && ! str_starts_with($file, $greaseRoot)
            && ! str_starts_with($file, dirname(__DIR__).DIRECTORY_SEPARATOR);
    }
}
