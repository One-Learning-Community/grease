<?php

namespace Grease\Livewire;

use Illuminate\Container\Container;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\HandleComponents;
use Livewire\Mechanisms\HandleSynths\HandleSynths;
use WeakMap;

/**
 * Registers {@see GreasedCarbonSynth} with Livewire when Livewire is installed. Called from
 * `HasGreasedCarbon::bootHasGreasedCarbon()`, i.e. when a greased-date model class first boots
 * in an app (Laravel re-boots models for every new app). Without Livewire, nothing here loads a
 * Livewire class.
 *
 * - **Once per synth registry.** Livewire keeps its synth list on one shared object (`HandleSynths`
 *   in Livewire 4, `HandleComponents` in Livewire 3). Octane's per-request sandboxes are clones of
 *   the app that share that object, so the guard is keyed on it, not on the container.
 * - **Never too early.** If a model boots before Livewire's provider has registered (a provider
 *   listed earlier that touches a model in `register()`), registration waits until the app has
 *   booted instead of being skipped.
 */
final class LivewireIntegration
{
    /** @var WeakMap<object, true>|null synth registries that already have the synth */
    private static ?WeakMap $registered = null;

    public static function registerCarbonSynth(): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        $app = Container::getInstance();

        if (! $app->bound('livewire')) {
            if (method_exists($app, 'booted')) {
                // Runs once the app has booted, or right away if it already has.
                $app->booted(static function () use ($app): void {
                    if ($app->bound('livewire')) {
                        self::registerCarbonSynth();
                    }
                });
            }

            return;
        }

        $registry = $app->make(class_exists(HandleSynths::class) ? HandleSynths::class : HandleComponents::class);
        $registered = self::$registered ??= new WeakMap;

        if (isset($registered[$registry])) {
            return;
        }

        Livewire::propertySynthesizer(GreasedCarbonSynth::class);
        $registered[$registry] = true;
    }
}
