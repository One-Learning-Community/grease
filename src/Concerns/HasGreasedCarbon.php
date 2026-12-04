<?php

namespace Grease\Concerns;

use Closure;
use Grease\Support\GreasedCarbon;
use Illuminate\Support\DateFactory;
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
 * returns for timestamps and `datetime`/`date` casts). It mirrors vanilla `asDateTime()` branch for
 * branch — numeric timestamps, `Y-m-d` dates, `DateTime`/`Carbon` values and unparseable strings all
 * go to `parent::asDateTime()` unchanged — and it stands aside entirely when the app has swapped the
 * date class (`Date::use()`, `Date::useCallable()`, `Date::useFactory()`), so those apps keep getting
 * exactly the class they asked for. `immutable_*` casts convert with `toImmutable()` and are not
 * accelerated.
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
        if (is_string($value)
            && ! is_numeric($value)
            && ! $this->isStandardDateFormat($value)
            && self::greaseUsesDefaultDateFactory()) {
            try {
                $date = GreasedCarbon::createFromFormat($this->getDateFormat(), $value);
            } catch (InvalidArgumentException) {
                $date = false;
            }

            if ($date) {
                return $date;
            }
        }

        return parent::asDateTime($value);
    }

    /**
     * Whether `Date::` still builds plain `Illuminate\Support\Carbon` — no class, callable or
     * factory swapped in. Read live on every call so a swap at runtime (tests, Octane) is honored.
     */
    private static function greaseUsesDefaultDateFactory(): bool
    {
        static $probe = null;

        $probe ??= Closure::bind(
            static fn (): bool => static::$dateClass === null && static::$callable === null && static::$factory === null,
            null,
            DateFactory::class,
        );

        return $probe();
    }
}
