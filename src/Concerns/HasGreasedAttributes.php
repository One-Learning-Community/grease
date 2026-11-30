<?php

namespace Grease\Concerns;

/**
 * Tier 2 — attribute metadata memoization.
 *
 * The class-pure helpers Eloquent recomputes on every read/write: `getCasts()`
 * (a fresh array_merge per call), `getCastType()` (a string->type re-walk on
 * every cast access), `getDates()` (a fresh array per call), the uncached
 * `Str::studly` + method_exists in `hasGetMutator`/`hasSetMutator`, and
 * `getDateFormat()` (which resolves a connection + grammar per date cast). All
 * memoized here; the cast caches are kept honest under runtime `mergeCasts()`
 * via {@see TracksGreaseCastDivergence}.
 */
trait HasGreasedAttributes
{
    use InteractsWithGreaseBlueprint;
    use TracksGreaseCastDivergence;

    /**
     * Date format cached by connection NAME, not class — its key domain and its
     * invalidation trigger (connection reconfig / Octane) differ, so it stays
     * out of the per-class blueprint.
     *
     * @var array<string, string>
     */
    protected static array $greaseDateFormatByConnection = [];

    public function getCasts()
    {
        if ($this->greaseCastsDiverged) {
            return parent::getCasts();
        }

        return static::$greaseBlueprint[static::class]['casts'] ??= parent::getCasts();
    }

    protected function getCastType($key)
    {
        // The resolved cast type is a pure function of getCasts()[$key] (already
        // memoized above) — so cache it per key, exactly like getCasts() itself,
        // instead of re-walking the string->type conversion on every cast access.
        // Diverged instances defer to live resolution. A subclass that genuinely
        // overrides getCastType() shadows this trait method entirely (a class
        // method wins over a trait method), so real overrides stay live and fully
        // honored — they simply opt out of the cache.
        if ($this->greaseCastsDiverged) {
            return parent::getCastType($key);
        }

        return static::$greaseBlueprint[static::class]['castTypes'][$key] ??= parent::getCastType($key);
    }

    public function getDates()
    {
        // Keyed by usesTimestamps() — the one per-instance input to getDates(). A
        // model with timestamps disabled ($model->timestamps = false /
        // withoutTimestamps(), both normal Eloquent) returns [], and must not poison
        // the cache for timestamps-on instances of the same class (which would drop
        // created_at/updated_at from their serialization). The column names are
        // class-level, so two slots cover every instance.
        return static::$greaseBlueprint[static::class]['dates'][$this->usesTimestamps()] ??= parent::getDates();
    }

    public function hasGetMutator($key)
    {
        return static::$greaseBlueprint[static::class]['getMutators'][$key] ??= parent::hasGetMutator($key);
    }

    public function hasSetMutator($key)
    {
        return static::$greaseBlueprint[static::class]['setMutators'][$key] ??= parent::hasSetMutator($key);
    }

    public function getDateFormat()
    {
        if ($this->dateFormat) {
            return $this->dateFormat;
        }

        return static::$greaseDateFormatByConnection[$this->getConnectionName() ?? '@default']
            ??= $this->getConnection()->getQueryGrammar()->getDateFormat();
    }
}
