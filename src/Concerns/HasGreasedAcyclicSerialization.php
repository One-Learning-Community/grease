<?php

namespace Grease\Concerns;

use Grease\GreasedModel;

/**
 * Opt out of Eloquent's circular-reference guard — for models whose relation graph is acyclic.
 *
 * Eloquent wraps four methods in `PreventsCircularRecursion::withoutRecursion()`, which runs a
 * `debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2)` (via `Onceable::hashFromTrace`) plus a
 * `WeakMap` on **every** call, to survive a self-referential object graph:
 *
 *   - `toArray()`               — every serialization / `toJson()` (the API-response tax)
 *   - `getQueueableRelations()` — every model with relations pushed to a queue or broadcast
 *   - `touchOwners()`           — every dirty save and every delete, `$touches` or not
 *   - `push()`                  — save-with-relations
 *
 * A true cycle needs the *same object* reachable from itself. Plain eager loading doesn't make
 * one (`User::with('posts.user')` yields a fresh User per post, not the original back). You get
 * one from `chaperone()`/`inverse()` relations (each child points back at the very parent that
 * loaded it), self-referential tree models (a `Category` with both `parent` and `children`
 * loaded), or manual `setRelation()` wiring. Models with none of those pay a stack walk on every
 * serialize / queue / save / delete to protect a graph they don't have. This trait lets a model say "mine is acyclic" and skip the guard entirely:
 *
 *   class Invoice extends Model
 *   {
 *       use HasGrease, HasGreasedAcyclicSerialization;
 *   }
 *
 * All four methods route through `$this->withoutRecursion()`, so this one override removes the
 * tax from all of them at once.
 *
 * **Byte-identical as long as nothing re-enters.** The guard only matters when one of those
 * methods is called on an object while the same call is already running on it: a relation cycle,
 * or an accessor / model event that calls back into the same model (an accessor calling
 * `$this->toArray()`, a `saved` listener calling `push()`). Reaching the same object twice, one
 * visit after another, is fine. Without re-entry the guard is pure overhead, so skipping it
 * returns exactly what vanilla returns — read paths, write paths (SQL + rows) and every
 * composition with HasGrease, in tests/HasGreasedAcyclicSerializationParityTest.php.
 *
 * **The one responsibility you take on.** If a model using this trait *does* have a cyclic
 * graph (a model reachable from its own loaded relations), `toArray()`/`push()`/… will recurse
 * until the stack overflows — there is no guard to break the loop. That is the entire point of
 * the opt-in: only the application author knows whether the graph can close on itself. Do **not**
 * add this trait to either side of a `chaperone()`/`inverse()` relation, self-referential tree
 * models (adjacency lists with `parent`+`children` eager-loaded), polymorphic graphs that can point
 * back, anywhere relations are wired by hand into a loop, or models whose accessors / events call
 * back into these methods. If only some models in a cycle use it, a model without it still stops
 * the loop, one level late — so the output quietly differs instead of crashing. When unsure, leave
 * it off — the guard stays, byte-identical and safe.
 *
 * Deliberately **not** bundled into {@see HasGrease}/{@see GreasedModel}: it is a promise
 * only you can make, so it is always an explicit, per-model opt-in (the `HasGreasedDecimalCasts`
 * precedent). It needs nothing else from Grease — it works standalone on a plain model — and
 * composes with `HasGrease`. Note that `HasGrease` alone already serializes without the
 * `debug_backtrace`: it skips the guard on a relation-less `toArray()` and replaces it with a cheap
 * per-object re-entry check when relations are loaded, with no promise asked. So on a `HasGrease`
 * model this trait's remaining win is `getQueueableRelations()`, `touchOwners()` and `push()`: about
 * 1 µs per call (benchmarks/guarded_paths_ab.php), and nothing on `toArray()`. A model using this
 * trait keeps `parent::toArray()`, so its `withoutRecursion()` override still runs.
 *
 * Why HasGrease doesn't cover those three itself (measured 2026-12-03, shelved): vanilla's guard key
 * is constant per class and method there too, so the cheap guard would work. But it means three
 * more public overrides on every greased model, and real packages define them — laravel-mongodb's
 * `DocumentModel` has its own `push()` (an array `$push`) and `getQueueableRelations()`,
 * laravel-enso's `UpdatesOnTouch` has `touchOwners()`. A ~1 µs win isn't worth those collisions.
 */
trait HasGreasedAcyclicSerialization
{
    /**
     * {@inheritDoc}
     *
     * The acyclic promise: run the wrapped work directly, with no `debug_backtrace`/`WeakMap`
     * re-entry guard. Identical output to vanilla whenever the graph has no cycle.
     */
    protected function withoutRecursion($callback, $default = null)
    {
        return $callback();
    }
}
