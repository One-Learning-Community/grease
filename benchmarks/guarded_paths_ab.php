<?php

/**
 * What vanilla's withoutRecursion() guard costs on the three guarded paths HasGrease does NOT
 * cover (it covers toArray() since 0.9.3): getQueueableRelations(), push(), touchOwners() — the
 * latter runs on every dirty save and every delete, $touches or not.
 *
 * Three arms per shape: vanilla Model / HasGrease / HasGrease + HasGreasedAcyclicSerialization.
 * HasGrease leaves these paths on vanilla's guard, so (HG → HG+acyclic) is exactly the guard's
 * cost on a greased model — what the acyclic trait still buys there (~1µs per call, Linux).
 *
 * A HasGrease cheap-guard override for these three was prototyped and shelved 2026-12-03 (branch
 * explore/cheap-guard-remaining-paths): it matched the trait, but collides with packages that
 * define the same methods (laravel-mongodb push()/getQueueableRelations(), laravel-enso touchOwners()).
 *
 *   php -d xdebug.mode=off -d opcache.jit=tracing -d memory_limit=1G benchmarks/guarded_paths_ab.php [iters]
 */

require __DIR__.'/../vendor/autoload.php';

use Grease\Bench\Support\BootsEloquent;
use Grease\Concerns\HasGrease;
use Grease\Concerns\HasGreasedAcyclicSerialization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

$capsule = BootsEloquent::capsule();
$capsule->getConnection()->statement('create table t (id integer primary key, name text, n integer, owner_id integer, created_at text, updated_at text)');
$capsule->getConnection()->table('t')->insert(array_map(
    fn ($i) => ['id' => $i, 'name' => "M$i", 'n' => 5, 'owner_id' => $i + 1000, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'],
    range(1, 1200),
));

$iters = (int) ($argv[1] ?? 2000);

abstract class GpBase extends Model
{
    protected $table = 't';

    protected $casts = ['n' => 'integer'];

    public function owner()
    {
        return $this->belongsTo(static::class, 'owner_id');
    }
}
class GpVanilla extends GpBase {}
class GpGreased extends GpBase
{
    use HasGrease;
}
class GpAcyclic extends GpBase
{
    use HasGrease, HasGreasedAcyclicSerialization;
}
class GpVanillaT extends GpVanilla
{
    protected $touches = ['owner'];
}
class GpGreasedT extends GpGreased
{
    protected $touches = ['owner'];
}
class GpAcyclicT extends GpAcyclic
{
    protected $touches = ['owner'];
}

function mk(string $cls, int $i): Model
{
    return (new $cls)->newFromBuilder(['id' => $i, 'name' => "M$i", 'n' => '5', 'owner_id' => $i + 1000, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
}

function withOwner(string $cls, int $i): Model
{
    $m = mk($cls, $i);
    $m->setRelation('owner', mk($cls, $i + 1000));

    return $m;
}

$shapes = [
    'queueRel: 1×belongsTo' => [fn ($c) => withOwner($c, 1), fn ($m) => $m->getQueueableRelations(), ''],
    'queueRel: list(100×belongsTo)' => [fn ($c) => new Collection(array_map(fn ($i) => withOwner($c, $i), range(1, 100))), fn ($m) => $m->getQueueableRelations(), ''],
    'push: clean 1×belongsTo' => [fn ($c) => withOwner($c, 1), fn ($m) => $m->push(), ''],
    'push: clean list(100×belongsTo)' => [fn ($c) => new Collection(array_map(fn ($i) => withOwner($c, $i), range(1, 100))), fn ($m) => $m->each->push(), ''],
    'touchOwners: 1×belongsTo (SQL)' => [fn ($c) => withOwner($c, 1), fn ($m) => $m->touchOwners(), 'T'],
    // finishSave() calls touchOwners() on EVERY dirty save, $touches or not: one guard per save.
    'save: dirty update, no $touches' => [fn ($c) => mk($c, 1), function ($m) {
        $m->n = $m->n === 5 ? 6 : 5;
        $m->save();
    }, ''],
    'touchOwners: no $touches' => [fn ($c) => mk($c, 1), fn ($m) => $m->touchOwners(), ''],
];

$best = function (callable $f, int $n): float {
    $m = PHP_FLOAT_MAX;
    for ($r = 0; $r < 7; $r++) {
        $t = hrtime(true);
        for ($i = 0; $i < $n; $i++) {
            $f();
        }
        $m = min($m, (hrtime(true) - $t) / $n);
    }

    return $m;
};

printf("%-34s %10s %10s %10s   %9s %9s\n", 'shape', 'vanilla', 'HasGrease', 'HG+acyc', 'HG→acyc', 'ns/guard');
echo str_repeat('-', 92)."\n";
foreach ($shapes as $label => [$build, $run, $suffix]) {
    $arms = [];
    foreach (['GpVanilla', 'GpGreased', 'GpAcyclic'] as $cls) {
        $m = $build($cls.$suffix);
        $run($m); // warm
        $n = str_contains($label, 'list') ? max(1, intdiv($iters, 20)) : $iters;
        $arms[] = $best(fn () => $run($m), $n);
    }
    [$v, $g, $a] = $arms;
    $guards = str_contains($label, 'list') ? 200 : (str_contains($label, 'belongsTo') ? 2 : 1);
    printf("%-34s %9.0fns %9.0fns %9.0fns   %+8.1f%% %9.0f\n", $label, $v, $g, $a, ($a - $g) / $g * 100, ($g - $a) / $guards);
}
printf("\njit on? %s   |   macOS distorts magnitudes — Linux via benchmarks/docker is canonical.\n",
    (function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false)) ? 'YES' : 'no');
