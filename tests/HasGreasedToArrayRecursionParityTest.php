<?php

namespace Grease\Tests;

use Grease\Concerns\HasGrease;
use Grease\Concerns\HasGreasedAcyclicSerialization;
use Grease\Concerns\HasGreasedSerialization;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An appended accessor that lazy-loads a relation as a side effect of
 * attributesToArray() — the canonical "a count/flag derived from a relationship"
 * shape (e.g. `kid_count` reading `$this->kids`).
 */
trait LazyLoadsRelationOnAppend
{
    public function getKidCountAttribute(): int
    {
        if (! $this->relationLoaded('kids')) {
            $this->setRelation('kids', collect([['id' => 7], ['id' => 8]]));
        }

        return $this->kids->count();
    }
}

class VanillaAppendLoadsRelation extends Model
{
    use LazyLoadsRelationOnAppend;

    public $timestamps = false;

    protected $table = 'al';

    protected $appends = ['kid_count'];
}

class GreasedAppendLoadsRelation extends Model
{
    use HasGrease;
    use LazyLoadsRelationOnAppend;

    public $timestamps = false;

    protected $table = 'al';

    protected $appends = ['kid_count'];
}

/**
 * An append whose value changes on every read — a per-instance tick counter. It makes the
 * guard's fallback memo observable: vanilla computes the fallback attributesToArray() on the
 * first re-entry and returns that same array to later re-entries, so a second re-entry must
 * show the same tick, not a fresh one.
 */
trait TicksOnEveryRead
{
    public int $ticks = 0;

    public function getTickAttribute(): int
    {
        return ++$this->ticks;
    }
}

class VanillaTicking extends Model
{
    use TicksOnEveryRead;

    public $timestamps = false;

    protected $table = 'tk';

    protected $appends = ['tick'];
}

class GreasedTicking extends Model
{
    use HasGrease;
    use TicksOnEveryRead;

    public $timestamps = false;

    protected $table = 'tk';

    protected $appends = ['tick'];
}

/**
 * An append that serializes a clone of its own model in the middle of the model's toArray().
 * Vanilla keys its guard by object, so the clone is not "already running" and serializes in
 * full. A guard that lived in a copied instance property would hand the clone the parent's
 * running state and truncate it to attributes only.
 */
trait SerializesACloneOfItself
{
    public static bool $cloning = false;

    public function getCloneKeysAttribute(): ?string
    {
        if (static::$cloning) {
            return null;
        }

        static::$cloning = true;

        try {
            return implode(',', array_keys((clone $this)->toArray()));
        } finally {
            static::$cloning = false;
        }
    }
}

class VanillaClonesItself extends Model
{
    use SerializesACloneOfItself;

    public $timestamps = false;

    protected $table = 'cl';

    protected $appends = ['clone_keys'];
}

class GreasedClonesItself extends Model
{
    use HasGrease;
    use SerializesACloneOfItself;

    public $timestamps = false;

    protected $table = 'cl';

    protected $appends = ['clone_keys'];
}

/** A relation value that throws on its first toArray() and serializes normally afterwards. */
class ThrowsOnceArrayable implements Arrayable
{
    private bool $thrown = false;

    public function toArray(): array
    {
        if (! $this->thrown) {
            $this->thrown = true;

            throw new \RuntimeException('first serialization fails');
        }

        return ['ok' => true];
    }
}

/**
 * Three appends in a row: a flag that reads relationLoaded(), a tick counter, and an append that
 * lazy-loads the relation. Vanilla computes attributes once, before the relation exists, so the
 * flag is false and the tick is 1. Computing attributes twice would show true and 2.
 */
trait FlagsThenLazyLoads
{
    public int $ticks = 0;

    public function getKidsLoadedAttribute(): bool
    {
        return $this->relationLoaded('kids');
    }

    public function getTickAttribute(): int
    {
        return ++$this->ticks;
    }

    public function getKidCountAttribute(): int
    {
        if (! $this->relationLoaded('kids')) {
            $this->setRelation('kids', collect([['id' => 7]]));
        }

        return $this->kids->count();
    }
}

class VanillaFlagsThenLazyLoads extends Model
{
    use FlagsThenLazyLoads;

    public $timestamps = false;

    protected $appends = ['kids_loaded', 'tick', 'kid_count'];
}

class GreasedFlagsThenLazyLoads extends Model
{
    use FlagsThenLazyLoads;
    use HasGrease;

    public $timestamps = false;

    protected $appends = ['kids_loaded', 'tick', 'kid_count'];
}

/**
 * Customizes vanilla's guard plumbing without touching withoutRecursion(): counts stack writes and
 * reports whether the guard is active while the append runs.
 */
trait InspectsRecursionGuard
{
    public static int $stackWrites = 0;

    protected static function setRecursiveCallValue($object, string $hash, $value)
    {
        static::$stackWrites++;

        return parent::setRecursiveCallValue($object, $hash, $value);
    }

    public function getInGuardAttribute(): bool
    {
        return static::getRecursiveCallStack($this) !== [];
    }
}

class VanillaInspectsGuard extends Model
{
    use InspectsRecursionGuard;

    public $timestamps = false;

    protected $appends = ['in_guard'];
}

class GreasedInspectsGuard extends Model
{
    use HasGrease;
    use InspectsRecursionGuard;

    public $timestamps = false;

    protected $appends = ['in_guard'];
}

class PlainVanilla extends Model
{
    public $timestamps = false;
}

class PlainGreased extends Model
{
    use HasGrease;

    public $timestamps = false;
}

/** A deterministic static callable, for attributes that happen to form `[class, method]`. */
class CallableFallbackTarget
{
    public static function called(): string
    {
        return 'the fallback was called';
    }

    public static function returnsTrue(): bool
    {
        return true;
    }
}

/** Models with a private static method, to check the fallback's is_callable() runs in Model's scope. */
class VanillaWithPrivateStatic extends Model
{
    public $timestamps = false;

    private static function secret(): string
    {
        return 'private called';
    }
}

class GreasedWithPrivateStatic extends Model
{
    use HasGrease;

    public $timestamps = false;

    private static function secret(): string
    {
        return 'private called';
    }
}

/** An append that is true only while vanilla's recursion guard is active for this model. */
trait ReportsVanillaGuard
{
    public function getInGuardAttribute(): bool
    {
        return static::getRecursiveCallStack($this) !== [];
    }
}

class GreasedReportsGuard extends Model
{
    use HasGrease;
    use ReportsVanillaGuard;

    public $timestamps = false;

    protected $appends = ['in_guard'];
}

class OverridesWithoutRecursion extends GreasedReportsGuard
{
    protected function withoutRecursion($callback, $default = null)
    {
        return parent::withoutRecursion($callback, $default);
    }
}

class OverridesGetRecursionCache extends GreasedReportsGuard
{
    protected static function getRecursionCache()
    {
        return parent::getRecursionCache();
    }
}

class OverridesGetRecursiveCallStack extends GreasedReportsGuard
{
    protected static function getRecursiveCallStack($object): array
    {
        return parent::getRecursiveCallStack($object);
    }
}

class OverridesSetRecursiveCallValue extends GreasedReportsGuard
{
    protected static function setRecursiveCallValue($object, string $hash, $value)
    {
        return parent::setRecursiveCallValue($object, $hash, $value);
    }
}

class OverridesClearRecursiveCallValue extends GreasedReportsGuard
{
    protected static function clearRecursiveCallValue($object, string $hash)
    {
        parent::clearRecursiveCallValue($object, $hash);
    }
}

class RedeclaresRecursionCache extends GreasedReportsGuard
{
    protected static $recursionCache;
}

/**
 * {@see HasGreasedSerialization::toArray()} short-circuits the
 * circular-recursion guard when no relations are loaded: vanilla wraps every `toArray()` in
 * `withoutRecursion()` (a `debug_backtrace` + `Onceable` hash per call), but with
 * `$this->relations === []` there is nothing to recurse into, so `toArray()` is exactly
 * `attributesToArray()`. The contract: byte-for-byte identical output to vanilla — relation-
 * less, with a loaded relation (defers to `parent::`, guard intact), and — the safety case —
 * with a *circular* relation, where the guard must still terminate. Vanilla is the oracle.
 */
class HasGreasedToArrayRecursionParityTest extends TestCase
{
    public function test_relationless_toarray_is_byte_identical_to_vanilla(): void
    {
        // Rich casts + dates, no relations → the short-circuit path. Must equal vanilla.
        [$vanilla, $greased] = $this->pair($this->sampleRow());

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($greased->toArray()));
    }

    public function test_relationless_toarray_includes_appends_like_vanilla(): void
    {
        // attributesToArray() also runs appends/accessors — the short-circuit must not drop them.
        [$vanilla, $greased] = $this->pair($this->sampleRow());
        $vanilla->setAppends(['upper_val']);
        $greased->setAppends(['upper_val']);

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($greased->toArray()));
    }

    public function test_loaded_relation_defers_to_vanilla(): void
    {
        // A loaded relation → relations !== [] → defers to parent::toArray(); the related model
        // is serialized identically.
        [$vanilla, $greased] = $this->pair($this->sampleRow());
        [$vRel, $gRel] = $this->pair($this->sampleRow(['id' => 2, 'str_val' => 'related']));

        $vanilla->setRelation('buddy', $vRel);
        $greased->setRelation('buddy', $gRel);

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($greased->toArray()));

        $out = $greased->toArray();
        $this->assertArrayHasKey('buddy', $out, 'loaded relation is present in the array');
    }

    public function test_circular_relation_is_still_guarded_and_matches_vanilla(): void
    {
        // The guard's whole reason for existing: a self-referential relation must not recurse
        // forever. relations !== [] → greased defers to the vanilla guard. Both must terminate
        // and produce identical output (the nested self resolves to its attributes, no relations).
        [$vanilla, $greased] = $this->pair($this->sampleRow());
        $vanilla->setRelation('self', $vanilla);
        $greased->setRelation('self', $greased);

        $vOut = $vanilla->toArray();   // terminates via the guard, or this test would hang
        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vOut), json_encode($gOut));
        $this->assertArrayHasKey('self', $gOut);
        $this->assertArrayNotHasKey('self', $gOut['self'], 'nested self is attributes-only (guard broke the cycle)');
    }

    public function test_append_accessor_that_lazy_loads_a_relation_matches_vanilla(): void
    {
        // The short-circuit checks relations === [] BEFORE attributesToArray() runs
        // the appended accessor — but that accessor lazy-loads a relation. Vanilla
        // runs relationsToArray() AFTER attributesToArray(), so the relation appears;
        // the fast path must not drop it.
        $vanilla = (new VanillaAppendLoadsRelation)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedAppendLoadsRelation)->newFromBuilder(['id' => 1]);

        $vOut = $vanilla->toArray();
        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vOut), json_encode($gOut));
        $this->assertArrayHasKey('kids', $gOut, 'relation loaded by the append accessor must be present');
    }

    public function test_append_loaded_relation_toarray_is_idempotent(): void
    {
        // A second toArray() must equal the first — the side-effecting accessor left
        // the relation loaded, so the fast path must not flip the result between calls.
        $vanilla = (new VanillaAppendLoadsRelation)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedAppendLoadsRelation)->newFromBuilder(['id' => 1]);

        $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($greased->toArray()));
    }

    public function test_mutually_circular_relations_match_vanilla(): void
    {
        // A <-> B cycle through two distinct models — the canonical circular-relation shape.
        [$vA, $gA] = $this->pair($this->sampleRow(['id' => 1]));
        [$vB, $gB] = $this->pair($this->sampleRow(['id' => 2]));

        $vA->setRelation('peer', $vB);
        $vB->setRelation('peer', $vA);
        $gA->setRelation('peer', $gB);
        $gB->setRelation('peer', $gA);

        $this->assertSame(json_encode($vA->toArray()), json_encode($gA->toArray()));
    }

    public function test_three_model_cycle_matches_vanilla(): void
    {
        // A -> B -> C -> A: the guard must hold across a longer loop, keyed per object.
        [$vA, $gA] = $this->pair($this->sampleRow(['id' => 1]));
        [$vB, $gB] = $this->pair($this->sampleRow(['id' => 2]));
        [$vC, $gC] = $this->pair($this->sampleRow(['id' => 3]));

        $vA->setRelation('next', $vB);
        $vB->setRelation('next', $vC);
        $vC->setRelation('next', $vA);
        $gA->setRelation('next', $gB);
        $gB->setRelation('next', $gC);
        $gC->setRelation('next', $gA);

        $this->assertSame(json_encode($vA->toArray()), json_encode($gA->toArray()));
        $this->assertSame(json_encode($vB->toArray()), json_encode($gB->toArray()), 'entering the loop elsewhere');
    }

    public function test_cycle_through_a_collection_relation_matches_vanilla(): void
    {
        // A parent whose children collection points back at the parent: the hasMany + belongsTo
        // loop you get from wiring an inverse relation by hand.
        [$vParent, $gParent] = $this->pair($this->sampleRow(['id' => 1]));
        $vKids = [];
        $gKids = [];

        foreach ([2, 3, 4] as $id) {
            [$vKid, $gKid] = $this->pair($this->sampleRow(['id' => $id]));
            $vKid->setRelation('parent', $vParent);
            $gKid->setRelation('parent', $gParent);
            $vKids[] = $vKid;
            $gKids[] = $gKid;
        }

        $vParent->setRelation('children', $vParent->newCollection($vKids));
        $gParent->setRelation('children', $gParent->newCollection($gKids));

        $this->assertSame(json_encode($vParent->toArray()), json_encode($gParent->toArray()));
        $this->assertSame(json_encode($vKids[0]->toArray()), json_encode($gKids[0]->toArray()), 'entering from a child');
    }

    public function test_repeated_reentry_returns_the_memoized_fallback_like_vanilla(): void
    {
        // Two relations both point back at the model. The outer call reads tick 1; the first
        // re-entry computes the fallback (tick 2); the second re-entry must get that memoized
        // array (tick 2 again), not recompute it (tick 3).
        $vanilla = (new VanillaTicking)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedTicking)->newFromBuilder(['id' => 1]);

        foreach ([$vanilla, $greased] as $model) {
            $model->setRelation('first', $model);
            $model->setRelation('second', $model);
        }

        $vOut = $vanilla->toArray();
        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vOut), json_encode($gOut));
        $this->assertSame([1, 2, 2], [$gOut['tick'], $gOut['first']['tick'], $gOut['second']['tick']]);

        // The memo lasts only for one outer call: the next call starts fresh in both.
        $this->assertSame(json_encode($vanilla->toArray()), json_encode($greased->toArray()));
    }

    public function test_clone_made_mid_serialization_is_not_treated_as_running(): void
    {
        $vanilla = (new VanillaClonesItself)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedClonesItself)->newFromBuilder(['id' => 1]);
        [$vRel, $gRel] = $this->pair($this->sampleRow(['id' => 2]));
        $vanilla->setRelation('buddy', $vRel);
        $greased->setRelation('buddy', $gRel);

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertStringContainsString('buddy', $gOut['clone_keys'], 'the clone serialized its relation, not just attributes');
    }

    public function test_exception_during_serialization_leaves_no_stale_guard(): void
    {
        // If toArray() throws, the guard must be released (vanilla clears it in a finally), or
        // the next call would be mistaken for a re-entry and return attributes only.
        [$vanilla, $greased] = $this->pair($this->sampleRow());
        $vanilla->setRelation('flaky', new ThrowsOnceArrayable);
        $greased->setRelation('flaky', new ThrowsOnceArrayable);

        foreach ([$vanilla, $greased] as $model) {
            try {
                $model->toArray();
                $this->fail('the first serialization should throw');
            } catch (\RuntimeException) {
            }
        }

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertSame(['ok' => true], $gOut['flaky']);
    }

    public function test_acyclic_trait_keeps_its_own_unguarded_path(): void
    {
        // A model that overrides withoutRecursion() (here via HasGreasedAcyclicSerialization) keeps
        // parent::toArray(), so its override still runs — and on acyclic data matches vanilla.
        $model = new class extends Model
        {
            use HasGrease;
            use HasGreasedAcyclicSerialization;

            public int $guardCalls = 0;

            public $timestamps = false;

            protected function withoutRecursion($callback, $default = null)
            {
                $this->guardCalls++;

                return $callback();
            }
        };

        $instance = $model->newFromBuilder(['id' => 1]);
        $instance->setRelation('buddy', $model->newFromBuilder(['id' => 2]));

        $this->assertSame(['id' => 1, 'buddy' => ['id' => 2]], $instance->toArray());
        $this->assertSame(1, $instance->guardCalls, 'the class\'s own withoutRecursion() was used');
    }

    public function test_attributes_are_computed_once_when_an_append_lazy_loads_a_relation(): void
    {
        $vanilla = (new VanillaFlagsThenLazyLoads)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedFlagsThenLazyLoads)->newFromBuilder(['id' => 1]);

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertSame([false, 1], [$gOut['kids_loaded'], $gOut['tick']], 'appends ran once, before the relation existed');
    }

    public function test_customized_guard_plumbing_is_honored(): void
    {
        $vanilla = (new VanillaInspectsGuard)->newFromBuilder(['id' => 1]);
        $greased = (new GreasedInspectsGuard)->newFromBuilder(['id' => 1]);
        $vanilla->setRelation('buddy', (new VanillaInspectsGuard)->newFromBuilder(['id' => 2]));
        $greased->setRelation('buddy', (new GreasedInspectsGuard)->newFromBuilder(['id' => 2]));

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertTrue($gOut['in_guard'], 'the greased model ran inside vanilla\'s guard');
        $this->assertSame(VanillaInspectsGuard::$stackWrites, GreasedInspectsGuard::$stackWrites);
    }

    public function test_a_callable_fallback_is_called_on_later_reentry_like_vanilla(): void
    {
        // Vanilla re-checks the memoized fallback with is_callable(). Attributes keyed 0 and 1
        // that name a static method form a callable array, so the second re-entry calls it.
        $row = [0 => CallableFallbackTarget::class, 1 => 'called'];
        $vanilla = (new PlainVanilla)->newFromBuilder($row);
        $greased = (new PlainGreased)->newFromBuilder($row);

        foreach ([$vanilla, $greased] as $model) {
            $model->setRelation('first', $model);
            $model->setRelation('second', $model);
        }

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertSame('the fallback was called', $gOut['second']);
    }

    public function test_integer_attribute_keys_are_reindexed_like_vanilla(): void
    {
        // Vanilla always array_merge()s attributes with relations, which renumbers integer keys,
        // even when no relation is loaded.
        $row = [5 => 'five', 'name' => 'x'];

        $this->assertSame(
            json_encode((new PlainVanilla)->newFromBuilder($row)->toArray()),
            json_encode((new PlainGreased)->newFromBuilder($row)->toArray()),
        );
    }

    public function test_a_fallback_that_returns_true_is_not_mistaken_for_pending(): void
    {
        // The stored fallback is called on the second re-entry and returns true; vanilla then
        // keeps returning true on the third.
        $row = [0 => CallableFallbackTarget::class, 1 => 'returnsTrue'];
        $vanilla = (new PlainVanilla)->newFromBuilder($row);
        $greased = (new PlainGreased)->newFromBuilder($row);

        foreach ([$vanilla, $greased] as $model) {
            foreach (['a', 'b', 'c'] as $relation) {
                $model->setRelation($relation, $model);
            }
        }

        $gOut = $greased->toArray();

        $this->assertSame(json_encode($vanilla->toArray()), json_encode($gOut));
        $this->assertSame([true, true], [$gOut['b'], $gOut['c']]);
    }

    public function test_the_fallback_callable_check_runs_in_models_scope(): void
    {
        // In vanilla the is_callable() check runs from Model's scope, where the model's private
        // static isn't visible, so the call goes through __callStatic and fails the same way.
        $outcomes = [];

        foreach ([[new VanillaWithPrivateStatic, VanillaWithPrivateStatic::class], [new GreasedWithPrivateStatic, GreasedWithPrivateStatic::class]] as [$prototype, $class]) {
            $model = $prototype->newFromBuilder([0 => $class, 1 => 'secret']);
            $model->setRelation('a', $model);
            $model->setRelation('b', $model);

            try {
                $outcomes[] = json_encode($model->toArray());
            } catch (\Throwable $error) {
                $outcomes[] = get_class($error).': '.str_replace($class, 'Model', $error->getMessage());
            }
        }

        $this->assertSame($outcomes[0], $outcomes[1]);
    }

    /** @return array<string, array{0: class-string<Model>}> */
    public static function guardCustomizations(): array
    {
        return [
            'withoutRecursion()' => [OverridesWithoutRecursion::class],
            'getRecursionCache()' => [OverridesGetRecursionCache::class],
            'getRecursiveCallStack()' => [OverridesGetRecursiveCallStack::class],
            'setRecursiveCallValue()' => [OverridesSetRecursiveCallValue::class],
            'clearRecursiveCallValue()' => [OverridesClearRecursiveCallValue::class],
            'redeclared $recursionCache' => [RedeclaresRecursionCache::class],
        ];
    }

    /** @param  class-string<Model>  $class */
    #[DataProvider('guardCustomizations')]
    public function test_each_guard_customization_keeps_vanillas_path(string $class): void
    {
        $model = (new $class)->newFromBuilder(['id' => 1]);
        $model->setRelation('buddy', (new $class)->newFromBuilder(['id' => 2]));

        $this->assertSame(['id' => 1, 'in_guard' => true, 'buddy' => ['id' => 2, 'in_guard' => true]], $model->toArray());
    }

    public function test_an_uncustomized_model_takes_the_fast_path(): void
    {
        // The control for the test above: without a customization, vanilla's guard never runs.
        $model = (new GreasedReportsGuard)->newFromBuilder(['id' => 1]);
        $model->setRelation('buddy', (new GreasedReportsGuard)->newFromBuilder(['id' => 2]));

        $this->assertSame(['id' => 1, 'in_guard' => false, 'buddy' => ['id' => 2, 'in_guard' => false]], $model->toArray());
    }
}
