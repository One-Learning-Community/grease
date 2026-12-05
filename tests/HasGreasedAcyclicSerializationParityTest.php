<?php

namespace Grease\Tests;

use Grease\Concerns\HasGrease;
use Grease\Concerns\HasGreasedAcyclicSerialization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * {@see HasGreasedAcyclicSerialization} drops Eloquent's circular-reference guard (the
 * `debug_backtrace` in `withoutRecursion()`) for models that promise an acyclic graph. The
 * contract: byte-identical to vanilla whenever nothing re-enters a guarded method on an object it
 * is already running on — read paths (`toArray()`, `toJson()`, `getQueueableRelations()`), write
 * paths (`push()`/`save()`/`delete()`/`touch()`, compared by SQL and rows), graphs that reach the
 * same model twice, and five ways of composing the trait with or without HasGrease.
 *
 * A cyclic graph is the documented, unsupported responsibility of the opt-in. The only cycle here
 * is in test_every_composition_really_runs_unguarded, which proves the guard is gone using a visit
 * counter that throws, never a stack overflow. Vanilla is the oracle throughout.
 */
class HasGreasedAcyclicSerializationParityTest extends TestCase
{
    /** @return array<string, callable(string):AcycVanilla|AcycGreased|AcycFull> */
    private function shapes(string $cls): array
    {
        $mk = fn (int $i) => (new $cls)->newFromBuilder(['id' => $i, 'name' => "M$i", 'n' => '5', 'at' => '2026-01-01 00:00:00']);

        $shapes = [];
        $shapes['relation-less'] = $mk(1);

        $bt = $mk(1);
        $bt->setRelation('owner', $mk(2));
        $shapes['belongsTo'] = $bt;

        $hm = $mk(1);
        $hm->setRelation('kids', new Collection([$mk(2), $mk(3), $mk(4)]));
        $shapes['hasMany'] = $hm;

        // 3-level chain: A → B → C → leaf.
        $a = $mk(1);
        $b = $mk(2);
        $c = $mk(3);
        $c->setRelation('leaf', $mk(4));
        $b->setRelation('mid', $c);
        $a->setRelation('top', $b);
        $shapes['deep'] = $a;

        // belongsToMany: related models carry a `pivot` relation.
        $tagged = $mk(1);
        $t1 = $mk(2);
        $t1->setRelation('pivot', (new Pivot)->forceFill(['post_id' => 1, 'tag_id' => 2]));
        $t2 = $mk(3);
        $t2->setRelation('pivot', (new Pivot)->forceFill(['post_id' => 1, 'tag_id' => 3]));
        $tagged->setRelation('tags', new Collection([$t1, $t2]));
        $shapes['belongsToMany'] = $tagged;

        $hidden = $mk(1);
        $hidden->setHidden(['secret']);
        $hidden->setRelation('secret', $mk(2));
        $hidden->setRelation('shown', $mk(3));
        $shapes['hidden'] = $hidden;

        $nullRel = $mk(1);
        $nullRel->setRelation('owner', null);
        $shapes['null-relation'] = $nullRel;

        return $shapes;
    }

    public function test_toarray_is_byte_identical_to_vanilla_across_acyclic_shapes(): void
    {
        $vanilla = $this->shapes(AcycVanilla::class);

        foreach ([AcycGreased::class, AcycFull::class] as $cls) {
            $greased = $this->shapes($cls);
            foreach ($vanilla as $shape => $vModel) {
                $this->assertSame(
                    json_encode($vModel->toArray()),
                    json_encode($greased[$shape]->toArray()),
                    "$cls toArray() diverged on shape: $shape",
                );
            }
        }
    }

    public function test_getqueueablerelations_is_byte_identical_to_vanilla(): void
    {
        $vanilla = $this->shapes(AcycVanilla::class);

        foreach ([AcycGreased::class, AcycFull::class] as $cls) {
            $greased = $this->shapes($cls);
            foreach ($vanilla as $shape => $vModel) {
                $this->assertSame(
                    json_encode($vModel->getQueueableRelations()),
                    json_encode($greased[$shape]->getQueueableRelations()),
                    "$cls getQueueableRelations() diverged on shape: $shape",
                );
            }
        }
    }

    public function test_standalone_trait_needs_nothing_else_from_grease(): void
    {
        // AcycGreased is a plain Model + the trait only — must still match vanilla.
        $v = $this->shapes(AcycVanilla::class)['deep'];
        $g = $this->shapes(AcycGreased::class)['deep'];

        $this->assertSame(json_encode($v->toArray()), json_encode($g->toArray()));
    }

    /** Every way an app might compose the trait, alone or with HasGrease. */
    private const COMPOSITIONS = [
        AcycRwTraitOnly::class,
        AcycRwFull::class,
        AcycRwTraitOnGreasedParent::class,
        AcycRwGreasedOnTraitParent::class,
        AcycRwPlainChildOfFull::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('acyc_rw', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('other_id')->nullable();
            $t->timestamps();
        });

        foreach (range(1, 6) as $i) {
            DB::table('acyc_rw')->insert(['id' => $i, 'name' => "M$i", 'owner_id' => $i > 1 ? 1 : null, 'other_id' => $i > 1 ? 2 : null, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        }
    }

    /**
     * Acyclic graphs that still reach the same object more than once. Re-visiting isn't
     * re-entering: each visit starts after the last one finished, so the guard never fires.
     *
     * @return array<string, Model|Collection>
     */
    private function sharedInstanceGraphs(string $cls): array
    {
        $mk = fn (int $i) => (new $cls)->newFromBuilder(['id' => $i, 'name' => "M$i", 'owner_id' => 1, 'other_id' => 2]);

        $shared = $mk(9);
        $a = $mk(1);
        $b = $mk(2);
        $a->setRelation('owner', $shared);
        $b->setRelation('owner', $shared);
        $a->setRelation('other', $b);

        $s2 = $mk(8);
        $s2->setRelation('owner', $mk(7));
        $root = $mk(1);
        $root->setRelation('kids', new Collection([$s2, $s2, $mk(3)]));
        $root->setRelation('other', $s2);

        return [
            'diamond' => $a,
            'shared-in-collection' => $root,
            'collection-with-duplicates' => new Collection([$s2, $s2, $a]),
        ];
    }

    public function test_every_composition_matches_vanilla_on_shared_instance_graphs(): void
    {
        $vanilla = $this->sharedInstanceGraphs(AcycRwVanilla::class);

        foreach (self::COMPOSITIONS as $cls) {
            foreach ($this->sharedInstanceGraphs($cls) as $shape => $model) {
                AcycRwBase::$visits = 0;
                $this->assertSame($vanilla[$shape]->toJson(), $model->toJson(), "$cls toJson() on $shape");
                $this->assertSame($vanilla[$shape]->getQueueableRelations(), $model->getQueueableRelations(), "$cls getQueueableRelations() on $shape");
            }
        }
    }

    public function test_write_paths_match_vanilla_sql_and_rows(): void
    {
        $cases = [
            [AcycRwVanilla::class, self::COMPOSITIONS],
            [AcycRwVanillaTouches::class, [AcycRwFullTouches::class, AcycRwTraitOnlyTouches::class]],
        ];

        foreach ($cases as [$vanillaCls, $classes]) {
            foreach ($classes as $cls) {
                foreach (['push a diamond', 'save', 'delete', 'touch'] as $op) {
                    $this->assertSame(
                        $this->recordWrite($vanillaCls, $op),
                        $this->recordWrite($cls, $op),
                        "$cls: $op",
                    );
                }
            }
        }
    }

    /** @return array{0: mixed, 1: list<array{0: string, 1: array}>, 2: string} result, SQL in order, table afterwards */
    private function recordWrite(string $cls, string $op): array
    {
        Carbon::setTestNow('2026-06-01 00:00:00');
        DB::beginTransaction();
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            if ($op === 'push a diamond') {
                $a = $cls::find(2);
                $shared = $cls::find(1);
                $b = $cls::find(3);
                $shared->name = 'S!';
                $b->name = 'B!';
                $a->setRelation('owner', $shared);
                $b->setRelation('owner', $shared);
                $a->setRelation('other', $b);
                $result = $a->push();
            } else {
                $m = $cls::with('owner')->find(3);
                $result = match ($op) {
                    'save' => tap($m, fn ($m) => $m->name = 'z')->save(),
                    'delete' => $m->delete(),
                    'touch' => $m->touch(),
                };
            }

            $sql = array_map(fn ($q) => [$q['query'], $q['bindings']], DB::getQueryLog());

            return [$result, $sql, DB::table('acyc_rw')->orderBy('id')->get()->toJson()];
        } finally {
            DB::disableQueryLog();
            DB::rollBack();
            Carbon::setTestNow();
        }
    }

    public function test_every_composition_really_runs_unguarded(): void
    {
        // On a self-cycle, vanilla's guard (and HasGrease's) stops after one re-entry. If the
        // trait's withoutRecursion() is really in charge, nothing stops it, and the appended
        // counter trips its limit instead. A counter rather than a stack overflow, so PHP 8.2
        // (no stack limit) fails cleanly instead of crashing.
        $vanilla = (new AcycRwVanilla)->newFromBuilder(['id' => 1]);
        $vanilla->setRelation('owner', $vanilla);
        AcycRwBase::$visits = 0;
        $vanilla->toArray();
        $this->assertLessThan(AcycRwBase::VISIT_LIMIT, AcycRwBase::$visits, 'vanilla stops the cycle');

        foreach (self::COMPOSITIONS as $cls) {
            $m = (new $cls)->newFromBuilder(['id' => 1]);
            $m->setRelation('owner', $m);
            AcycRwBase::$visits = 0;

            try {
                $m->toArray();
                $this->fail("$cls stopped the cycle, so the trait's withoutRecursion() didn't run");
            } catch (RuntimeException $e) {
                $this->assertSame('visit limit', $e->getMessage(), $cls);
            }
        }
    }
}

class AcycVanilla extends Model
{
    protected $table = 'acyc';

    protected $casts = ['n' => 'integer', 'at' => 'datetime'];
}

class AcycGreased extends Model
{
    use HasGreasedAcyclicSerialization;

    protected $table = 'acyc';

    protected $casts = ['n' => 'integer', 'at' => 'datetime'];
}

class AcycFull extends Model
{
    use HasGrease;
    use HasGreasedAcyclicSerialization;

    protected $table = 'acyc';

    protected $casts = ['n' => 'integer', 'at' => 'datetime'];
}

abstract class AcycRwBase extends Model
{
    public const VISIT_LIMIT = 50;

    public static int $visits = 0;

    protected $table = 'acyc_rw';

    protected $guarded = [];

    protected $appends = ['visit'];

    public function owner()
    {
        return $this->belongsTo(static::class, 'owner_id');
    }

    public function other()
    {
        return $this->belongsTo(static::class, 'other_id');
    }

    public function kids()
    {
        return $this->hasMany(static::class, 'owner_id');
    }

    public function getVisitAttribute(): string
    {
        if (++static::$visits >= self::VISIT_LIMIT) {
            throw new RuntimeException('visit limit');
        }

        return 'v'.$this->getKey();
    }
}

class AcycRwVanilla extends AcycRwBase {}

class AcycRwTraitOnly extends AcycRwBase
{
    use HasGreasedAcyclicSerialization;
}

class AcycRwFull extends AcycRwBase
{
    use HasGrease, HasGreasedAcyclicSerialization;
}

class AcycRwGreasedParent extends AcycRwBase
{
    use HasGrease;
}

class AcycRwTraitOnGreasedParent extends AcycRwGreasedParent
{
    use HasGreasedAcyclicSerialization;
}

class AcycRwTraitParent extends AcycRwBase
{
    use HasGreasedAcyclicSerialization;
}

class AcycRwGreasedOnTraitParent extends AcycRwTraitParent
{
    use HasGrease;
}

class AcycRwPlainChildOfFull extends AcycRwFull {}

class AcycRwVanillaTouches extends AcycRwVanilla
{
    protected $touches = ['owner'];
}

class AcycRwFullTouches extends AcycRwFull
{
    protected $touches = ['owner'];
}

class AcycRwTraitOnlyTouches extends AcycRwTraitOnly
{
    protected $touches = ['owner'];
}
