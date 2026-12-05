<?php

/**
 * Tier-isolated A/B for HasGreasedCarbon / GreasedCarbon.
 *
 * Three questions, each against vanilla, each parity-gated before it is timed:
 *   1. toJSON(): Carbon vs GreasedCarbon on the same instant (the per-date saving).
 *   2. asDateTime(): what reading a date attribute costs, per stored-value shape. The storage-format
 *      string is the fast path; the rest (microseconds, offsets, Y-m-d) must not get slower.
 *   3. A hand-built resource: 50 rows x 4 dates, `json_encode` of `['created_at' => $m->created_at, ...]`
 *      — the shape the trait exists for. Includes reading the attributes, as a resource does.
 *
 *   php -d xdebug.mode=off -d opcache.jit=tracing benchmarks/carbon_ab.php [iters]
 */

require __DIR__.'/../vendor/autoload.php';

use Grease\Bench\Support\BootsEloquent;
use Grease\Concerns\HasGreasedCarbon;
use Grease\Support\GreasedCarbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

BootsEloquent::capsule();

$iters = (int) ($argv[1] ?? 20000);

class CarbonAbVanilla extends Model
{
    protected $table = 't';

    protected $casts = ['published_at' => 'datetime', 'edited_at' => 'datetime'];

    public function read($value)
    {
        return $this->asDateTime($value);
    }
}

class CarbonAbGreased extends Model
{
    use HasGreasedCarbon;

    protected $table = 't';

    protected $casts = ['published_at' => 'datetime', 'edited_at' => 'datetime'];

    public function read($value)
    {
        return $this->asDateTime($value);
    }
}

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

$fail = function (string $what) {
    fwrite(STDERR, "PARITY FAIL — $what\n");
    exit(1);
};

$row = fn (string $class, int $i) => (new $class)->newFromBuilder([
    'id' => $i, 'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-01-03 04:05:06',
    'published_at' => '2026-01-04 05:06:07', 'edited_at' => '2026-01-05 06:07:08',
]);

printf("%-40s %10s %10s %8s\n", '', 'vanilla', 'greased', 'delta');
echo str_repeat('-', 72)."\n";

// 1. toJSON()
$c = Carbon::parse('2026-01-02 03:04:05.123456');
$g = GreasedCarbon::parse('2026-01-02 03:04:05.123456');
$c->toJSON() === $g->toJSON() || $fail('toJSON');
$tv = $best(fn () => $c->toJSON(), $iters);
$tg = $best(fn () => $g->toJSON(), $iters);
printf("%-40s %8.0fns %8.0fns %+7.1f%%\n", 'toJSON() on one date', $tv, $tg, ($tg - $tv) / $tv * 100);

// 2. asDateTime() per stored shape
$vm = new CarbonAbVanilla;
$gm = new CarbonAbGreased;
// label => [stored value, the class the greased model must return]
$shapes = [
    'storage format (fast path)' => ['2026-01-02 03:04:05', GreasedCarbon::class],
    'microseconds, datetime(6)' => ['2026-01-02 03:04:05.123456', Carbon::class],
    'offset, Postgres timestamptz' => ['2026-01-02 03:04:05+00', Carbon::class],
    'Y-m-d, DATE column' => ['2026-01-02', Carbon::class],
    'numeric timestamp' => ['1767323045', Carbon::class],
];
foreach ($shapes as $label => [$value, $expectedClass]) {
    $a = $vm->read($value);
    $b = $gm->read($value);
    $a->format('Y-m-d H:i:s.u e') === $b->format('Y-m-d H:i:s.u e') && $a->toJSON() === $b->toJSON() || $fail("asDateTime $label");
    get_class($b) === $expectedClass || $fail("asDateTime $label returned ".get_class($b).", expected $expectedClass");
    $tv = $best(fn () => $vm->read($value), $iters);
    $tg = $best(fn () => $gm->read($value), $iters);
    printf("%-40s %8.0fns %8.0fns %+7.1f%%\n", "read: $label", $tv, $tg, ($tg - $tv) / $tv * 100);
}

// 3. Hand-built resource, 50 rows x 4 dates.
$resource = function (array $models): string {
    return json_encode(array_map(fn ($m) => [
        'id' => $m->id,
        'created_at' => $m->created_at,
        'updated_at' => $m->updated_at,
        'published_at' => $m->published_at,
        'edited_at' => $m->edited_at,
    ], $models));
};
$vRows = array_map(fn ($i) => $row(CarbonAbVanilla::class, $i), range(1, 50));
$gRows = array_map(fn ($i) => $row(CarbonAbGreased::class, $i), range(1, 50));
$resource($vRows) === $resource($gRows) || $fail('hand-built resource');
$n = max(1, intdiv($iters, 50));
$tv = $best(fn () => $resource($vRows), $n);
$tg = $best(fn () => $resource($gRows), $n);
printf("%-40s %8.0fµs %8.0fµs %+7.1f%%\n", 'hand-built resource, 50 rows x 4 dates', $tv / 1000, $tg / 1000, ($tg - $tv) / $tv * 100);

printf("\nParity: OK. jit on? %s   |   macOS distorts magnitudes — Linux via benchmarks/docker is canonical.\n",
    (function_exists('opcache_get_status') && (opcache_get_status(false)['jit']['on'] ?? false)) ? 'YES' : 'no');
