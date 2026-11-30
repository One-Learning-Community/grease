<?php

namespace Grease\Concerns;

/**
 * The per-instance cast-divergence flag every cast-keyed cache tier consults.
 *
 * {@see HasGreasedAttributes} (getCasts/getCastType) and {@see HasGreasedCastProbes}
 * (isEnumCastable/isClassCastable/isClassSerializable) both memoize answers that are a pure
 * function of the class's casts. A runtime change to *this instance's* casts must drop it off
 * those cached paths. Both tiers use this trait, so each one keeps its cache honest on its own
 * (issue #4: the probe tier used alone read a flag only the attribute tier declared). Used
 * together, PHP dedupes the shared trait, as with {@see InteractsWithGreaseBlueprint}.
 */
trait TracksGreaseCastDivergence
{
    /** Set when a runtime mergeCasts() (or key setter) genuinely changes this instance's casts. */
    protected bool $greaseCastsDiverged = false;

    public function mergeCasts($casts)
    {
        $before = $this->casts;

        $result = parent::mergeCasts($casts);

        // A genuine change (withCasts / runtime mergeCasts) — stop trusting the
        // per-class cast cache for this instance. Hydration self-merges, which
        // re-merge identical casts, leave $this->casts unchanged and stay fast.
        if ($this->casts !== $before) {
            $this->greaseCastsDiverged = true;
        }

        return $result;
    }

    // getCasts() prepends [keyName => keyType] when incrementing, so these three
    // per-instance properties feed its output. They're class-level in normal use
    // (read once into the cache), but a *runtime* setter must drop this instance off
    // the cached path — same divergence flag as mergeCasts(). The framework never
    // calls these internally (hydration/relations don't touch them), so the warm path
    // is unaffected; only explicit user calls diverge, and only the calling instance.

    public function setKeyName($key)
    {
        $this->greaseCastsDiverged = true;

        return parent::setKeyName($key);
    }

    public function setKeyType($type)
    {
        $this->greaseCastsDiverged = true;

        return parent::setKeyType($type);
    }

    public function setIncrementing($value)
    {
        $this->greaseCastsDiverged = true;

        return parent::setIncrementing($value);
    }
}
