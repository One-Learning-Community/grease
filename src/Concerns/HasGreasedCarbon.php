<?php

namespace Grease\Concerns;

use Closure;
use Grease\Livewire\GreasedCarbonSynth;
use Grease\Livewire\LivewireIntegration;
use Grease\Support\GreasedCarbon;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * Opt-in: a model's date attributes come back as {@see GreasedCarbon}, whose JSON form skips
 * Carbon's `isoFormat()`. It is what makes a hand-shaped `JsonResource` fast without touching it:
 *
 *   'created_at' => $this->created_at,   // serialized ~5x cheaper, same bytes
 *
 * The reach is the narrowing, which is why it sits outside {@see HasGrease}: a date read from the
 * model is a `GreasedCarbon`, a subclass of `Illuminate\Support\Carbon`. `instanceof Carbon`,
 * `CarbonInterface`, `DateTimeInterface` and every Carbon method behave as before; only exact-class
 * checks (`get_class($d) === Carbon::class`) and `serialize()`d payloads (which name the class) see
 * the difference. Add it explicitly:
 *
 *   class Post extends Model
 *   {
 *       use HasGrease, HasGreasedCarbon;
 *   }
 *
 * Only the common read is redirected: a string in the model's storage format (what the database
 * returns for timestamps and `datetime` casts). It mirrors vanilla `asDateTime()` branch for branch,
 * and everything else comes back exactly as vanilla builds it: numeric timestamps, `Y-m-d` dates
 * (a `DATE` column, so `date` casts too), `DateTime`/`Carbon` values, and strings in another format
 * (microseconds, a Postgres `timestamptz` offset). It stands aside entirely when the app has changed
 * how dates are built (`Date::use()`, `Date::useCallable()`, `Date::useFactory()`, or a swapped or
 * mocked `Date` facade), so those apps keep getting exactly the class they asked for. `immutable_*`
 * casts convert with `toImmutable()` and are not accelerated.
 *
 * Livewire dehydrates dates by exact class; {@see bootHasGreasedCarbon()} registers
 * {@see GreasedCarbonSynth} so Livewire snapshots stay identical to vanilla.
 *
 * Stateless: no blueprint entry, no divergence flag. Works alone or with {@see HasGrease}.
 */
trait HasGreasedCarbon
{
    /**
     * {@inheritDoc}
     */
    protected function asDateTime($value)
    {
        if (! is_string($value) || is_numeric($value)) {
            return parent::asDateTime($value);
        }

        // From here on this is vanilla's string tail, branch for branch, inlined so a string the
        // fast path can't take isn't checked or parsed twice. The `Y-m-d` branch is vanilla's own
        // line: it builds through `Date::`, so it honors a swapped factory without the guard.
        if ($this->isStandardDateFormat($value)) {
            return Date::instance(Carbon::createFromFormat('Y-m-d', $value)->startOfDay());
        }

        if (! self::greaseUsesDefaultDateFactory()) {
            return parent::asDateTime($value);
        }

        try {
            $date = GreasedCarbon::createFromFormat($this->getDateFormat(), $value);
        } catch (InvalidArgumentException) {
            $date = false;
        }

        return $date ?: Date::parse($value);
    }

    /**
     * Livewire dehydrates dates by their exact class, so it needs to be told about
     * {@see GreasedCarbon}. Only when Livewire is installed; registered once per synth registry, and
     * deferred until the app has booted if Livewire's provider hasn't registered yet.
     */
    public static function bootHasGreasedCarbon(): void
    {
        LivewireIntegration::registerCarbonSynth();
    }

    /**
     * Whether `Date::` still builds plain `Illuminate\Support\Carbon`: the facade resolves to
     * Laravel's own `DateFactory` (not a swap, a mock or a rebound `date` service), and no class,
     * callable or factory has been set on it. Read live on every call, so a change at runtime
     * (tests, Octane) is honored.
     */
    private static function greaseUsesDefaultDateFactory(): bool
    {
        static $probe = null;

        $root = Date::getFacadeRoot();

        if ($root === null || $root::class !== DateFactory::class) {
            return false;
        }

        $probe ??= Closure::bind(
            static fn (): bool => static::$dateClass === null && static::$callable === null && static::$factory === null,
            null,
            DateFactory::class,
        );

        return $probe();
    }
}
