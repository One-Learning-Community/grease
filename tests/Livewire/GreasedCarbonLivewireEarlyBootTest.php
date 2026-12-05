<?php

namespace Grease\Tests\Livewire;

use Grease\Support\GreasedCarbon;
use Grease\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;
use Livewire\LivewireServiceProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * A greased-date model class that boots before Livewire's provider has registered (here: a
 * provider listed first that touches the model in `register()`) must still get the synth, or the
 * next Livewire request fails to hydrate the date.
 */
#[Group('livewire')]
class GreasedCarbonLivewireEarlyBootTest extends TestCase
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
        return [BootsGreasedModelEarly::class, LivewireServiceProvider::class];
    }

    public function test_a_model_booted_before_livewire_still_round_trips(): void
    {
        $this->assertTrue(BootsGreasedModelEarly::$booted, 'the model class booted during register()');

        $component = Livewire::test(GreasedDateHolder::class);
        $this->assertInstanceOf(GreasedCarbon::class, $component->instance()->date);

        $component->call('ping');
        $this->assertSame(Carbon::class, get_class($component->instance()->date));
        $this->assertSame('2026-01-02T03:04:05.000000Z', $component->instance()->date->toJSON());
    }
}

class BootsGreasedModelEarly extends ServiceProvider
{
    public static bool $booted = false;

    public function register(): void
    {
        new GreasedDateModel;
        static::$booted = true;
    }
}
