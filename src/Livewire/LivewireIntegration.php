<?php

namespace Grease\Livewire;

use Illuminate\Container\Container;
use Livewire\Livewire;
use WeakMap;

/**
 * Registers {@see GreasedCarbonSynth} with Livewire, once per application, when Livewire is
 * installed and its service provider is registered. Called from
 * `HasGreasedCarbon::bootHasGreasedCarbon()`, so it runs when the first greased-date model class
 * boots in each app (Laravel re-boots models for every new app, so test suites and Octane workers
 * each get it). Without Livewire, nothing here loads a Livewire class.
 */
final class LivewireIntegration
{
    /** @var WeakMap<Container, true>|null applications that already have the synth */
    private static ?WeakMap $registered = null;

    public static function registerCarbonSynth(): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        $app = Container::getInstance();

        if (! $app->bound('livewire')) {
            return;
        }

        $registered = self::$registered ??= new WeakMap;

        if (isset($registered[$app])) {
            return;
        }

        Livewire::propertySynthesizer(GreasedCarbonSynth::class);
        $registered[$app] = true;
    }
}
