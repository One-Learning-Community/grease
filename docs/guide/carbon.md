# Fast Date JSON

Laravel gives you a lot of rope. If you'd rather not think about which way of building a
response is the fast one, this trait makes the most common way fast too.

It's a separate, per-model opt-in, like [decimal casts](/guide/decimal-casts). It isn't part of
`HasGrease`, for a reason explained below.

```php
use Grease\Concerns\HasGrease;
use Grease\Concerns\HasGreasedCarbon;

class Post extends Model
{
    use HasGrease, HasGreasedCarbon;
}
```

## The problem it solves

Plenty of API code builds its response by hand. A `JsonResource` that lists its fields is the
usual example:

```php
public function toArray(Request $request): array
{
    return [
        'id' => $this->id,
        'title' => $this->title,
        'created_at' => $this->created_at,
        'updated_at' => $this->updated_at,
    ];
}
```

Each date there is a Carbon object. When Laravel turns the response into JSON, Carbon converts
every date with `toJSON()`, and `toJSON()` goes through Carbon's `isoFormat()`. That's a general
token parser, and it costs about 5–6 µs per date. A page of 50 rows with four dates each spends
about 1.2 ms on it, which was about 40% of the whole request in our benchmark app.

`HasGrease` already skips this when the model serializes itself (`toArray()`, `toJson()`, or a
resource that calls `parent::toArray()`), because it never builds Carbon objects for those dates.
A hand-built resource bypasses that path, so it gets almost nothing from `HasGrease`.

## What it does

With the trait, a date you read from the model (`$post->created_at`, or a `datetime` cast) comes
back as `Grease\Support\GreasedCarbon`. That's Laravel's own `Illuminate\Support\Carbon` with one
method replaced: `toISOString()`, which `toJSON()` and `json_encode()` use. The replacement writes
the same string with a single native `format()` call.

Nothing else about the date changes. It's the same instant in the same timezone, every Carbon
method works, and writing it back to the database stores the same value.

## Same bytes as Carbon

The JSON string is identical to Carbon's for every date it handles. The trait hands back to Carbon
for the cases where Carbon does something special:

- **Year 0.** Carbon treats it as invalid and serializes it as `null`.
- **Years before 1 or after 9999.** Carbon writes these with six digits and a sign.
- **`toISOString(true)`**, which keeps the timezone offset instead of converting to UTC.

Whether `toJSON()` runs at all is still decided by Carbon. `Carbon::serializeUsing()` and
per-instance `settings(['toJsonFormat' => ...])` keep working exactly as before.

On the model side, only the common read is redirected: a string in the model's date format, which
is what the database returns. Everything else goes through Laravel's `asDateTime()` unchanged, and
comes back as the same class vanilla returns:

- Unix timestamps.
- Date-only `Y-m-d` strings.
- `DateTime` and `Carbon` values you assigned yourself.
- Strings that don't match the model's date format.

That last group includes two common column types: microsecond columns (MySQL `datetime(6)`,
Postgres `timestamp(6)`) and Postgres `timestamptz`, which returns an offset. Their dates come back
as plain Carbon, so their JSON isn't sped up. Reading them costs no more than vanilla.
`date` casts on a real `DATE` column store `Y-m-d`, so they aren't sped up either.

`HasGreasedCarbonParityTest` checks all of this against vanilla Carbon. The core of it is 60,000
random dates across the whole 0–9999 range, seven timezones (from −11 to +14 hours, including the
45-minute Chatham offset) and random microseconds, plus the edge years above.

## Why it's opt-in

The one visible difference is the class. `$post->created_at` is a `GreasedCarbon`, a subclass of
`Illuminate\Support\Carbon`. That's invisible to almost all code:

- `instanceof Carbon`, `CarbonInterface` and `DateTimeInterface` checks still pass.
- Type hints for any of those still accept it.
- PHPUnit's date comparisons compare the instant, not the class.

It can show up in three places:

- **Exact-class checks**, like `get_class($date) === Carbon::class`. These are rare in app code.
- **`serialize()`d payloads**, like a date stored in the cache or in a queued job's properties.
  The payload names the class, so reading it back needs Grease installed. If you remove Grease
  later, clear those payloads first.
- **Class allow-lists for unserializing.** If your cache config lists the classes it may
  unserialize (`serializable_classes`), add `Grease\Support\GreasedCarbon` next to
  `Illuminate\Support\Carbon`. Otherwise a cached date comes back as `__PHP_Incomplete_Class`.

Livewire is one package that does check the exact class, when it stores a date in a component's
public property. The trait handles that for you. When Livewire is installed, it registers a small
synthesizer that stores a `GreasedCarbon` exactly as Livewire stores a plain Carbon. The snapshot
and its checksum are byte-identical to vanilla, and the property comes back as a plain Carbon on
the next request, as it does in vanilla.

It also stays out of the way if your app has changed how Laravel builds dates. That covers
`Date::use()`, `Date::useCallable()` and `Date::useFactory()`, and also swapping or mocking the
`Date` facade (`Date::swap()`, `Date::shouldReceive()`) or rebinding the `date` service. In all of
those cases the trait does nothing, and you get exactly the dates you configured. It checks this on
every read, so a change made at runtime (in a test, say) is respected.

`immutable_datetime` and `immutable_date` casts aren't sped up. Laravel converts those with
`toImmutable()`, which builds a plain `CarbonImmutable`.

## What it's worth

First, the cost of each piece on its own. These come from `benchmarks/carbon_ab.php`, on Linux
with opcache and JIT. The script checks that both sides produce the same output before timing them.

| What we timed | Vanilla | With the trait |
| --- | --- | --- |
| `toJSON()` on one date | 5.6 µs | 0.25 µs |
| Reading a date stored in the model's format | 1.1 µs | 1.0 µs |
| Reading a microsecond or `timestamptz` date (not sped up) | 2.2 µs | 2.1 µs |
| Reading a `Y-m-d` date (not sped up) | 0.93 µs | 0.93 µs |
| A hand-built resource: 50 rows, four dates each, read and `json_encode`d | 1.51 ms | 0.42 ms |

Then a whole endpoint. We measured a feed in a Chirper app (a separate demo app, not part of this
repository): 50 chirps per page, each with its author and four
dates in total. Everything ran on one CPU under FrankenPHP with Octane, driven by `ab` with 4
concurrent connections. All variants returned identical JSON.

| Endpoint | Vanilla | `HasGrease` | `HasGrease` + `HasGreasedCarbon` |
| --- | --- | --- | --- |
| Hand-built `JsonResource`, JIT off | 296 req/s | 321 req/s | 598 req/s |
| Hand-built `JsonResource`, JIT on | 380 req/s | 408 req/s | 712 req/s |

So a hand-built resource goes from barely helped by `HasGrease` to about twice as fast as
vanilla, without changing the resource.

For endpoints that already serialize through the model (returning models directly, or a resource
calling `parent::toArray()`), the trait changes nothing measurable when `HasGrease` is also on the
model. `HasGrease` serializes those dates without creating Carbon objects. Without `HasGrease`, the
model's `toArray()` does build the dates, and the trait makes their JSON faster there too. The same
goes for a custom `serializeDate()` that calls `toJSON()` or `toISOString()`. One that uses
`format()` gains nothing.

## When to use the helpers instead

The [serialization helpers](/guide/serialization-helpers) get you a little further on the same
resource. `greaseSerializeDate()` skips building the Carbon object at all, and in the same
benchmark it reached 755–775 req/s with JIT off. The catch is that you have to change each
resource and remember to use them.

The trait is the "don't make me think about it" option. You add one line to the model, and every
resource, export and `json_encode()` of a date from that model gets faster.
