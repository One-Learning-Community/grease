<?php

namespace Grease\Serialized;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\ServiceProvider;

/**
 * Registers `->greased()` on every Eloquent query. Opt-in: add this provider to use it.
 */
class GreaseSerializedServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Builder::macro('greased', function (): SerializedQuery {
            /** @var Builder $this */
            return new SerializedQuery($this);
        });
    }
}
