<?php

namespace Grease\Support;

use Grease\Concerns\HasGreasedCarbon;
use Illuminate\Support\Carbon;

/**
 * The date object {@see HasGreasedCarbon} hands back for a model's date
 * attributes: Laravel's own `Illuminate\Support\Carbon`, with a cheaper `toISOString()`.
 *
 * Carbon builds its JSON form (`toJSON()` → `toISOString()`) with `isoFormat()`, a token
 * parser that costs ~5-6 µs per date. That is the dominant cost of a hand-shaped
 * `JsonResource` (`'created_at' => $this->created_at`): `json_encode` calls
 * `jsonSerialize()` → `toJSON()` on every date in the payload.
 *
 * The override writes the same string with one native `format()` call. It is byte-identical
 * to Carbon for every input it accepts, and defers to Carbon for the rest:
 *   - `keepOffset: true` — a different shape; Carbon owns it.
 *   - Year outside 1-9999. Carbon treats year 0 as invalid (`null`) and widens the year to six
 *     digits outside 0-9999; deferring keeps both. Carbon picks the width from the instance's own
 *     year, so a zone shift that moves the UTC year to 0 or 10000 needs no special case: both
 *     render the UTC year with `Y` padding (covered by the edge-year tests).
 * Everything that decides WHETHER `toJSON()` is used (`serializeUsing()`, per-instance
 * `settings(['toJsonFormat' => …])`) stays in Carbon's own `jsonSerialize()`, untouched.
 */
class GreasedCarbon extends Carbon
{
    /**
     * {@inheritDoc}
     */
    public function toISOString(bool $keepOffset = false): ?string
    {
        if ($keepOffset) {
            return parent::toISOString(true);
        }

        $year = (int) $this->rawFormat('Y');

        if ($year < 1 || $year > 9999) {
            return parent::toISOString();
        }

        $date = $this->getOffset() === 0 ? $this : $this->avoidMutation()->utc();

        return $date->rawFormat('Y-m-d\TH:i:s.u\Z');
    }
}
