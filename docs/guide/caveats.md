# Caveats & Narrowing

Grease buys speed by *removing the machinery that preserves flexibility nobody
uses.* This page is the complete, honest accounting of what that costs. The short
version: two obscure things change on a greased model's cast path, and both have a
trivial idiomatic workaround.

The full cast contract is asserted **byte-identical to vanilla** in the test suite —
every cast type, every edge value, every null, every dirty comparison — across PHP
8.2–8.5 and Laravel 12.73+ / 13.43+.

## The guiding principle

Eloquent gives you a hundred ways to configure a model, and vanilla pays — on every
row — to keep all of them live at once. Grease optimizes the **95–99% case**: a model
whose table, primary key, casts, and date format are declared as class properties, and
an app that reads input and config through the framework's own APIs. For that case the
output is byte-identical and the suite proves it.

If you do **unusual runtime surgery** — reassigning a model's table or date format *per
instance after it's already in use*, or writing directly to the Symfony input bags or
the config array behind the framework's back — you've stepped outside the case Grease
caches, and a tier may serve a value computed before your change. None of these are
normal Eloquent; each has an idiomatic, class-level equivalent that Grease handles
perfectly. **Rule of thumb: if you're doing something unusual with your models or the
request, run your own tests with Grease enabled.** The narrowings below are the
complete, honest list of where that matters.

## What stays exactly the same

- **Custom casts** ([`CastsAttributes`](https://laravel.com/docs/eloquent-mutators#custom-casts)),
  the documented extension point — unchanged.
- **`getCastType()` overrides** — a subclass that defines `getCastType()` shadows the
  trait and stays fully live. The resolved type is otherwise memoized per class (it's
  a pure function of `getCasts()`), exactly like `getCasts()` itself.
- **Enum casts** — accelerated, with conversion delegated to the framework so output
  is byte-identical.
- **`mergeCasts()` / `withCasts()`** at runtime — fully honored; the per-class cache
  steps aside for a mutated instance.

## The two narrowings

### 1. Per-instance `$casts` set in a constructor isn't supported

The cast map is cached per class. If you assign a *different* `$casts` per instance
inside a model's constructor, a greased model would serve the first instance's map.

**Workaround:** use `mergeCasts()` / `withCasts()` at runtime instead — these are
honored, because the divergence guard detects the change and steps the cache aside.

```php
// instead of mutating $this->casts in a constructor:
$model->mergeCasts(['detail' => 'array']);
```

This pattern is vanishingly rare in real apps.

### 2. A per-key `isEncryptedCastable()` override isn't honored

Overriding that undocumented internal — to encrypt an attribute whose cast type
isn't itself an `encrypted:*` type — won't decrypt on a greased model.

**Workaround:** use the idiomatic encrypted cast, which works perfectly:

```php
protected $casts = ['ssn' => 'encrypted:string'];
```

This is an undocumented internal — there's no idiomatic reason to override it.

### 3. Reassigning a model's date format at runtime

The date tier treats a model's **date format** as class-level — which it is in
essentially every app (`protected $dateFormat`). One narrow edge falls out of that:

- **`setDateFormat()` called per instance** after the date fast-path has been certified
  for the class can leave that instance using the previously-certified plan.

That's vanishingly rare — the standard `protected $dateFormat` declaration is read
correctly and cached once. Toggling **timestamps** (`$model->timestamps = false` /
`withoutTimestamps()`), changing the **primary key** (`setKeyName()` / `setKeyType()` /
`setIncrementing()`), runtime `mergeCasts()` / `withCasts()` — on a model *or* as
query-time casting (`Order::query()->withCasts([...])`) — and a runtime `setTable()` on
the model a query is built from (partitioned / archive tables) are all *normal* and fully
handled: the hydrated rows carry the query model's table and casts exactly as vanilla's
`newInstance()` would.

## What defers to vanilla (correct, just unaccelerated)

Acceleration is never bought with correctness. Where Grease can't certify
byte-identity, it hands the work back to the framework:

- **Class-castable reads** (`CastsAttributes`) — already object-cached by Eloquent
  after first access, so there's little left to win; deferred.
- **Encrypted reads** — dominated by decryption; the dispatch shave would be noise,
  and reproducing decrypt-then-recast is the most error-prone path in the file.
  Deferred.
- **Exotic date serialization** — non-UTC default serializers, custom date formats,
  `date`/`immutable_date` casts, sub-second or non-string values. The serialization
  tier's per-value shape guard defers these to vanilla automatically.
- **Custom `using()` pivots and `morphToMany` pivots** — the greased pivot
  (`HasGreasedPivots`) only substitutes the *default* `Pivot`. A relation that declares
  `using(CustomPivot::class)` keeps that class, and `morphToMany` builds its `MorphPivot`
  on the relation (bypassing the model's `newPivot` seam) — both stay vanilla, unaccelerated.

All of the above produce identical output; they simply don't get the fast path.

### The decimal-cast trait (`HasGreasedDecimalCasts`) is separate on purpose

`decimal:N` casting has its own opt-in trait, [deliberately kept out of `HasGrease`](/guide/decimal-casts)
because `decimal` usually means money. Two things to know if you reach for it:

- **It never rounds.** The fast path fires only on a value already at the exact target scale; any
  value that would need rounding or reformatting defers to Brick\Math, exactly as vanilla. The worst
  case on any input is "no speedup", never a wrong number.
- **The win is driver-gated** (correctness is not). MySQL/PostgreSQL return canonical decimal
  strings, so it fires; SQLite returns floats, so it defers, byte-identical, with no speedup. It also
  does nothing for a model with no `decimal` casts — it's a narrow tier for decimal-dense financial
  models, not a default.

### The fast-date-JSON trait (`HasGreasedCarbon`) changes the date class

With [`HasGreasedCarbon`](/guide/carbon), dates read from the model are a `Grease\Support\GreasedCarbon`,
a subclass of `Illuminate\Support\Carbon`. Their JSON is byte-identical, and `instanceof` checks and
type hints still pass. Two things can notice the difference:

- **Exact-class checks**, like `get_class($date) === Carbon::class`.
- **`serialize()`d dates** in the cache or in queued job properties. The payload names
  `GreasedCarbon`, so it needs Grease installed to read back. If your cache lists the classes it
  may unserialize (`serializable_classes`), add `Grease\Support\GreasedCarbon` to that list.

Livewire checks the exact class when it stores a date in a public property. The trait registers a
synthesizer for it automatically, so Livewire snapshots stay byte-identical to vanilla.

If your app changes how Laravel builds dates (`Date::use()`, `Date::useCallable()`,
`Date::useFactory()`, or a swapped or mocked `Date` facade), the trait stands aside and you get your
configured class. Immutable date casts aren't sped up, and neither are dates stored with microseconds,
an offset (Postgres `timestamptz`) or as a bare `Y-m-d`.

### The acyclic-serialization trait (`HasGreasedAcyclicSerialization`) has one real responsibility

This trait drops Eloquent's circular-reference guard from `toArray`/`getQueueableRelations`/
`touchOwners`/`push` — [the only Grease tier that asks something of you in return](/guide/acyclic-serialization):

- **On a `HasGrease` model it's a small win.** `HasGrease` already handles `toArray()`. The trait
  saves about 1 µs per queued model, save, delete or `push()`.
- **It is byte-identical as long as nothing re-enters.** The guard only matters when one of those
  methods is called on an object while the same call is already running on it. A relation cycle
  is the usual cause. A model event that calls back in is another, such as a `saved` listener
  that calls `push()` on the model being pushed.
  Without re-entry the guard is pure overhead, so removing it returns exactly what vanilla returns.
- **A cyclic graph is unsupported and will recurse until the stack overflows.** There is no guard
  left to break the loop — that is the entire point of the opt-in. Leave it **off** both sides of a
  `chaperone()`/`inverse()` relation (they exist to make a cycle), self-referential tree models
  (adjacency lists with `parent`+`children` eager-loaded), polymorphic graphs that can point back,
  and anywhere you wire relations into a loop by hand. When unsure, don't add it; the guard stays,
  byte-identical and safe.

## The foundation tiers (container, request, config, router & view index)

These are a *different axis* from the model traits, with their own opt-in — see
[The Container](/guide/container), [The Request](/guide/request),
[The Config Repository](/guide/config), [The Router](/guide/routing), and
[The View Cache](/guide/view-cache). Their narrowing is minimal:

- **Container** — none beyond the opt-in itself. The blueprint caches reflection, not
  resolution, so contextual bindings, `$with` overrides, and late rebinds all stay live;
  the resolved object graph is asserted byte-identical to vanilla.
- **Request** — exactly one carve-out: **direct mutation of an input-source bag** after the
  first input read — `$request->query->add(...)`, `$request->request->set(...)`,
  `$request->json()->set(...)`. Use the Laravel-level mutators (`merge()`,
  `$request['key'] = …`) instead; the memo tracks those, and the lifecycle paths
  (`clone`/`duplicate`, `initialize`, `setMethod`) too. Mutating bags *outside* the input
  surface is fully safe — including `$request->attributes->set(...)`, the common middleware
  pattern, and `cookies`.
- **Config** — exactly one carve-out: **out-of-band mutation of `$items`**, a macro or
  reflection writing the protected array directly instead of going through `set()` (which the
  caches track, along with `prepend`/`push`/`offsetSet`/`offsetUnset`). Vanishingly rare;
  `flushConfigMemo()` is the explicit hook if you ever do it. The `grease:config-cache` flat
  index additionally only engages while it's fresh relative to the config cache — a later plain
  `config:cache` or `config:clear` disables it automatically, so a stale index is never served.
- **Router** — the lazy middleware cache has **no real carve-out** (the only one, a *direct*
  `$router->middlewarePriority = …` write bypassing the registration methods, can't bite in
  practice — Laravel's own `syncMiddlewareToRouter()` immediately re-syncs aliases/groups, which
  flush, and runs before dispatch). The eager `grease:route-cache` index adds exactly one contract:
  **the alias/group/priority maps must be the same at build time and run time.** Concretely, don't
  *gate middleware registration* on the environment — a provider that registers middleware only
  under `runningInConsole()`, or an env/flag-conditional alias like `throttle` → Redis-vs-sync, would
  make the cached resolution disagree with serving. Rebuild on every deploy; the freshness guard
  disables a stale index after any plain `route:cache` / `route:clear` / `config:cache` (while
  `optimize` *rebuilds* it, running `grease:route-cache`), and it's inert in development (no route
  cache) — so a wrong list is never served, you only lose the
  eager win until you re-run `grease:route-cache`. A route whose middleware is assigned dynamically
  simply misses the index and resolves live.
- **View index** — the lazy Blade greasing (the `view`/`blade.compiler` swaps) has **no
  carve-out**. The eager `grease:view-cache` index adds the same one contract as the others:
  **build == runtime** — it's a deploy artifact, so rebuild it on deploy. A structural view change
  (add / move / delete) needs a rebuild, exactly like `view:cache` itself (in-place edits don't —
  the name→path mapping is unchanged and recompilation stays with the framework). The freshness
  guard disables a stale index after any plain `view:cache` / `config:cache` (while `optimize`
  *rebuilds* it, running `grease:view-cache`); it's inert in
  development (no artifact); and a name the index doesn't contain — added, dynamic, or non-Blade —
  resolves live, byte-identical. So a wrong path is never served.

All five are opt-in independently of everything else. Not confident? Don't take them — the
model, event, and Blade tiers all work without them.

## Want zero cast caveats at all?

Use the tiers à la carte and skip the cast-metadata tiers. You keep the hydration win —
which carries **no** behavioural narrowing — and the cast path stays 100% vanilla:

```php
use Grease\Concerns\HasGreasedHydration;

class User extends Model
{
    use HasGreasedHydration;   // construct / hydration
}
```

That's the design philosophy in one snippet: opt in to exactly the speed you want,
keep exactly the flexibility you use.
