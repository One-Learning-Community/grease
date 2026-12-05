<?php

namespace Grease\Livewire;

use Grease\Support\GreasedCarbon;
use Illuminate\Support\Carbon;
use Livewire\Mechanisms\HandleComponents\Synthesizers\CarbonSynth;

/**
 * Lets a {@see GreasedCarbon} sit in a Livewire public property exactly as a plain
 * `Illuminate\Support\Carbon` would.
 *
 * Livewire's own `CarbonSynth` accepts any Carbon subclass (`instanceof`), but dehydrates with
 * `array_search(get_class($target), $types)`, an exact-class lookup. For a `GreasedCarbon` that
 * finds nothing, so the snapshot says `"type": false` and the next request fails to hydrate it.
 *
 * Livewire runs custom synths before its own, and looks a synth up by its key when hydrating, so
 * this one keeps `CarbonSynth`'s key (`cbn`) and everything else it does. The only change: a
 * `GreasedCarbon` is written as type `illuminate`, the type vanilla writes for the same date. The
 * snapshot and its checksum are byte-identical to vanilla, and the property comes back as a plain
 * `Illuminate\Support\Carbon`, as it does in vanilla. Any other date is handled exactly as
 * `CarbonSynth` handles it.
 *
 * Registered by {@see LivewireIntegration}; only loaded when Livewire is installed.
 */
class GreasedCarbonSynth extends CarbonSynth
{
    public function dehydrate($target)
    {
        $dehydrated = parent::dehydrate($target);

        if (get_class($target) === GreasedCarbon::class) {
            $dehydrated[1]['type'] = array_search(Carbon::class, static::$types, true);
        }

        return $dehydrated;
    }
}
