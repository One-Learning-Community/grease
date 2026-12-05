<?php

namespace Grease\Tests\Livewire;

use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use Grease\Concerns\HasGreasedCarbon;
use Grease\Livewire\GreasedCarbonSynth;
use Grease\Support\GreasedCarbon;
use Grease\Tests\TestCase;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use Livewire\Mechanisms\HandleComponents\Checksum;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Livewire\Mechanisms\HandleComponents\Synthesizers\CarbonSynth;
use Livewire\Mechanisms\HandleSynths\HandleSynths;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;

/**
 * A {@see GreasedCarbon} in a Livewire public property must behave exactly like the plain
 * `Illuminate\Support\Carbon` vanilla puts there. Livewire's own date synth looks the type up by
 * exact class, so without {@see GreasedCarbonSynth} the snapshot says `"type": false` and the next
 * request throws. With it: the snapshot data and checksum are byte-identical to vanilla, and the
 * property hydrates back as a plain Carbon.
 */
#[Group('livewire')]
class GreasedCarbonLivewireTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(Livewire::class)) {
            $this->markTestSkipped('livewire/livewire is not installed');
        }

        parent::setUp();

        Schema::create('lw_dates', function (Blueprint $t) {
            $t->increments('id');
            $t->timestamps();
        });
        DB::table('lw_dates')->insert(['id' => 1, 'created_at' => '2026-01-02 03:04:05', 'updated_at' => '2026-01-02 03:04:05']);
    }

    protected function getPackageProviders($app): array
    {
        return [LivewireServiceProvider::class];
    }

    public function test_a_greased_date_property_round_trips_like_vanillas(): void
    {
        // Greased first, so the synth is registered while the vanilla twin runs too: it must not
        // change how a plain Carbon is handled.
        $greased = Livewire::test(GreasedDateHolder::class);
        $vanilla = Livewire::test(VanillaDateHolder::class);

        $this->assertInstanceOf(GreasedCarbon::class, $greased->instance()->date, 'mount stored a GreasedCarbon');
        $this->assertSame(json_encode($vanilla->snapshot['data']), json_encode($greased->snapshot['data']));
        $this->assertSame($this->normalizedChecksum($vanilla->snapshot), $this->normalizedChecksum($greased->snapshot));

        // The next request: hydrate, run an action, dehydrate again.
        $greased->call('ping');
        $vanilla->call('ping');

        foreach (['date', 'typed'] as $property) {
            $this->assertSame(Carbon::class, get_class($greased->instance()->{$property}), "$property hydrates as plain Carbon, like vanilla");
            $this->assertSame($vanilla->instance()->{$property}->toJSON(), $greased->instance()->{$property}->toJSON());
        }
        $this->assertSame(json_encode($vanilla->snapshot['data']), json_encode($greased->snapshot['data']));
        $this->assertSame($this->body($vanilla->html()), $this->body($greased->html()));
    }

    public function test_the_synth_is_registered_once_even_across_octane_style_sandboxes(): void
    {
        Livewire::test(GreasedDateHolder::class);

        // Octane serves each request from a clone of the app that shares Livewire's synth list.
        // A model class booting inside that clone must not register the synth a second time.
        $base = Container::getInstance();
        Container::setInstance(clone $base);
        try {
            (new GreasedDateModelTwo)->newFromBuilder(['id' => 1]);
        } finally {
            Container::setInstance($base);
        }

        $this->assertSame(1, count(array_keys($this->synths(), GreasedCarbonSynth::class, true)));
    }

    public function test_other_date_types_dehydrate_exactly_as_livewires_own_synth(): void
    {
        $ours = (new ReflectionClass(GreasedCarbonSynth::class))->newInstanceWithoutConstructor();
        $theirs = (new ReflectionClass(CarbonSynth::class))->newInstanceWithoutConstructor();

        $dates = [
            new Carbon('2026-01-02 03:04:05'),
            new \Carbon\Carbon('2026-01-02 03:04:05'),
            new CarbonImmutable('2026-01-02 03:04:05'),
            new DateTime('2026-01-02 03:04:05'),
            new DateTimeImmutable('2026-01-02 03:04:05'),
            new UserCarbonSubclass('2026-01-02 03:04:05'),
        ];

        foreach ($dates as $date) {
            $this->assertSame($theirs->dehydrate($date), $ours->dehydrate($date), get_class($date));
        }

        // And the one it changes: written as the type vanilla writes for the same date.
        $this->assertSame($theirs->dehydrate(new Carbon('2026-01-02 03:04:05')), $ours->dehydrate(new GreasedCarbon('2026-01-02 03:04:05')));
    }

    /** @return list<class-string> Livewire's synth list (HandleSynths in Livewire 4, HandleComponents in 3) */
    private function synths(): array
    {
        $registry = app(class_exists(HandleSynths::class) ? HandleSynths::class : HandleComponents::class);

        return (fn () => $this->synthesizers ?? $this->propertySynthesizers)->call($registry);
    }

    /** Recompute Livewire's checksum after pinning the per-request-random memo fields. */
    private function normalizedChecksum(array $snapshot): string
    {
        $snapshot['memo']['id'] = 'fixed-id';
        $snapshot['memo']['path'] = 'fixed-path';
        $snapshot['memo']['name'] = 'fixed-name';

        if (isset($snapshot['memo']['route'])) {
            $snapshot['memo']['route']['uri'] = 'fixed-path';
        }
        unset($snapshot['checksum']);

        return Checksum::generate($snapshot);
    }

    private function body(string $html): string
    {
        return preg_replace('/\s*wire:(id|snapshot|effects|name)="[^"]*"/', '', $html);
    }
}

class UserCarbonSubclass extends Carbon {}

class VanillaDateModel extends Model
{
    protected $table = 'lw_dates';
}

class GreasedDateModel extends Model
{
    use HasGreasedCarbon;

    protected $table = 'lw_dates';
}

class GreasedDateModelTwo extends Model
{
    use HasGreasedCarbon;

    protected $table = 'lw_dates';
}

abstract class DateHolder extends Component
{
    public $date;

    public ?Carbon $typed = null;

    public int $pings = 0;

    /** @return class-string<Model> */
    abstract protected function model(): string;

    public function mount(): void
    {
        $model = ($this->model())::findOrFail(1);
        $this->date = $model->created_at;
        $this->typed = $model->updated_at;
    }

    public function ping(): void
    {
        $this->pings++;
    }

    public function render()
    {
        return <<<'BLADE'
        <div>{{ $date->toDateTimeString() }} {{ $typed->toIso8601String() }} {{ $pings }}</div>
        BLADE;
    }
}

class VanillaDateHolder extends DateHolder
{
    protected function model(): string
    {
        return VanillaDateModel::class;
    }
}

class GreasedDateHolder extends DateHolder
{
    protected function model(): string
    {
        return GreasedDateModel::class;
    }
}
