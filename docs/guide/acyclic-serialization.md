# Acyclic Serialization

Opt out of a tax almost every app pays for a problem almost no app has.

::: tip Since 0.9.3, this trait does nothing for `toArray()` on a `HasGrease` model
`HasGrease` already serializes models with relations without the `debug_backtrace` guard. It keeps
the guard's behavior with a much cheaper check, so cycles still stop safely and you don't promise
anything. On a `HasGrease` model, adding this trait changes `toArray()` time by between −1.5% and
+1.6%, which is noise.

What's left is about 1 µs per call on three other paths: queueing or broadcasting a model,
saving or deleting a model, and `push()`. See [What it's worth](#what-it-s-worth) for whether that
matters to you.
:::

Eloquent wraps four methods in a circular-reference guard — and pays for it with a
`debug_backtrace` on **every single call**:

| method | runs on |
| --- | --- |
| `toArray()` | every serialization / `toJson()` — i.e. every API response |
| `getQueueableRelations()` | every model with relations pushed to a queue or broadcast |
| `touchOwners()` | every save that changes something, and every delete — with or without `$touches` |
| `push()` | save-with-relations |

The guard exists to survive a **self-referential object graph** — a model reachable from its
own loaded relations, which would otherwise recurse forever. A true cycle needs the *same
object* reachable from itself. Plain eager loading doesn't do that:
`User::with('posts.user')` gives you a *fresh* `User` per post, not the original object back.

You get a cycle in three ways:

- **`chaperone()` / `inverse()`** on a relation. These exist to make a cycle: each child's
  parent relation is set to the very parent object that loaded it.
- Self-referential **tree models**, like an adjacency-list `Category` with both `parent` and
  `children` eager-loaded.
- Relations you wire into a loop by hand with `setRelation()`.

Most apps have none of these on most models. Those models run a `debug_backtrace` on every
serialize, queue, save and delete, to protect against a shape they don't have.

This trait lets a model say so:

```php
use Grease\Concerns\HasGreasedAcyclicSerialization;

class Invoice extends Model
{
    use HasGrease, HasGreasedAcyclicSerialization;   // "my graph isn't self-referential"
}
```

## What it does

All four methods route through one protected method, `withoutRecursion()`. The trait overrides
it to run the wrapped work directly — no `debug_backtrace`, no `WeakMap`:

```php
protected function withoutRecursion($callback, $default = null)
{
    return $callback();
}
```

One override, the tax gone from all four paths at once.

## Byte-identical — as long as nothing re-enters

The guard only changes anything when one of the four methods is called on an object **while
that same call is already running on it**. A relation cycle is the usual way that happens. A
model event can do it too. For example, a `saved` listener that calls `$model->push()` on the
model being pushed. Vanilla's guard returns early from that inner `push()`. Without the guard,
it saves again, which fires `saved` again, and it loops forever.

Reaching the same object twice is fine, as long as each visit finishes before the next one
starts. That covers a model shared by two relations, or the same model twice in a collection.

So if none of your models re-enter these methods, the trait returns exactly what vanilla
returns. `HasGreasedAcyclicSerializationParityTest` checks that byte for byte against vanilla:

- `toArray()` and `getQueueableRelations()` across relation-less, `belongsTo`, `hasMany`,
  deep-nested, `belongsToMany`-with-pivot, hidden and null-relation shapes.
- `toJson()` and `getQueueableRelations()` on graphs that reach the same object more than once.
- `push()`, `save()`, `delete()` and `touch()`, comparing the SQL and the rows afterwards, with
  and without `$touches`.
- The trait alone on a plain model, alongside `HasGrease`, and split across a parent class and a
  subclass. A further check confirms each of those setups really runs without a guard.

## The one responsibility you take on

This is the trade, stated plainly: **if a model using this trait actually has a cyclic graph, its
`toArray()`/`push()`/… will recurse until the stack overflows.** There is no guard left to break
the loop. That is the whole point of the opt-in — only you know whether your graph can close on
itself.

Leave it **off** for:

- models with a `chaperone()` or `inverse()` relation, **and** the models on the other side of it,
- self-referential **tree models** — adjacency lists with `parent` + `children` eager-loaded,
- **polymorphic** graphs that can point back at an ancestor,
- anything where you `setRelation()` models into each other by hand,
- models whose model events call `push()` or `touchOwners()` on the same model while it's
  already being pushed or saved.

If only some models in a cycle use the trait, you may not get a crash. A model without the trait
still stops the loop, but one level later than vanilla would. So the output quietly differs
instead. For example, a post's comments come out again inside each comment's post.

When unsure, don't add it. The guard stays, byte-identical and safe — you just keep paying for it.

## What it's worth

Each guarded call costs about 1 µs: one `debug_backtrace`, two closure reflections and a hash.
The trait removes that. Whether 1 µs matters depends on what else the call does.

We compared a `HasGrease` model with and without this trait, on Linux with opcache and JIT. The
`toArray()` row comes from `benchmarks/acyclic_ab.php`. The other rows come from
`benchmarks/guarded_paths_ab.php`.

| what you're doing | `HasGrease` | `HasGrease` + this trait |
| --- | --- | --- |
| `getQueueableRelations()` on one model with a `belongsTo` | 2.3 µs | 0.16 µs |
| `getQueueableRelations()` on a 100-row collection, each with a `belongsTo` | 233 µs | 21 µs |
| `push()` on a model and its relation, nothing dirty | 7.5 µs | 4.8 µs |
| saving one changed model, no `$touches` | 28.2 µs | 26.3 µs |
| `toArray()` on a 100-row `with()` list | 261 µs | 264 µs |

Some notes on reading that table:

- **Queues and broadcasts** call `getQueueableRelations()` once per model in the job's payload.
  The guard is almost the whole cost of that call. Still, 1 µs per model is small next to
  serializing the job and pushing it to Redis or SQS. It only adds up if you dispatch jobs that
  carry large collections.
- **Saves and deletes** call `touchOwners()` every time, even when the model has no `$touches`.
  The save in the table ran on an in-memory SQLite database, so the 2 µs saved is about 7% of it.
  On a real database the query takes much longer, and the saving shrinks to a percent or two.
- **`push()`** saves a 36% share of a push where nothing changed. Most apps rarely call it.
- **`toArray()`** shows no difference. `HasGrease` already handles it.

So the trait is a small, honest win on write-heavy and queue-heavy code. It isn't a broad one.
On a plain model without `HasGrease`, it also removes `toArray()`'s guard, which is worth 11–16%
of a `toArray()` call there (`benchmarks/acyclic_ab.php`). But adding `HasGrease` does more for
that model.

## Opt in

One trait, per model. Standalone (works on a plain model) or stacked on `HasGrease`:

```php
class Order extends Model
{
    use HasGrease, HasGreasedAcyclicSerialization;
}
```

It is **deliberately not** part of the `HasGrease` umbrella or `GreasedModel`. Acyclicity is a
promise only the application author can make, so it is always an explicit opt-in — never on by
default, never inferred.
