<?php

namespace Grease\Tests;

use Carbon\CarbonImmutable;
use Carbon\Factory;
use DateTimeImmutable;
use Grease\Concerns\HasGrease;
use Grease\Concerns\HasGreasedCarbon;
use Grease\Support\GreasedCarbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * {@see HasGreasedCarbon} hands back {@see GreasedCarbon} for stored date strings, and
 * {@see GreasedCarbon::toISOString()} must equal Carbon's for every input. Vanilla Carbon is the
 * oracle throughout: the fuzz compares the two classes directly, the model tests compare a greased
 * model with a vanilla one fed the same row.
 */
class HasGreasedCarbonParityTest extends TestCase
{
    private const ZONES = ['UTC', 'Europe/London', 'America/Los_Angeles', 'Asia/Kolkata', 'Pacific/Kiritimati', 'Pacific/Niue', 'Pacific/Chatham'];

    protected function tearDown(): void
    {
        Date::useDefault();
        Carbon::serializeUsing(null);

        parent::tearDown();
    }

    /** The assurance: random instants across the whole 0-9999 range, every zone, random microseconds. */
    public function test_fuzz_json_forms_match_carbon(): void
    {
        mt_srand(20261204);

        for ($i = 0; $i < 60000; $i++) {
            $stored = gmdate('Y-m-d H:i:s', mt_rand(-62167219200, 253402300799));
            $zone = self::ZONES[$i % count(self::ZONES)];
            $micro = mt_rand(0, 999999);

            $this->assertSameJsonForms(
                Carbon::createFromFormat('Y-m-d H:i:s', $stored, $zone)->setMicrosecond($micro),
                GreasedCarbon::createFromFormat('Y-m-d H:i:s', $stored, $zone)->setMicrosecond($micro),
                "$stored $zone .$micro",
            );
        }
    }

    /** Year 0 is "invalid" to Carbon (null); years that cross 1 or 9999 in UTC widen or invalidate. */
    public function test_edge_years_defer_to_carbon(): void
    {
        $edges = ['0000-01-01 00:00:00', '0000-12-31 23:00:00', '0001-01-01 00:00:00', '0001-01-01 05:00:00', '9999-12-31 12:00:00', '9999-12-31 23:59:59', '1970-01-01 00:00:00'];

        foreach ($edges as $stored) {
            foreach (self::ZONES as $zone) {
                $this->assertSameJsonForms(
                    Carbon::createFromFormat('Y-m-d H:i:s', $stored, $zone),
                    GreasedCarbon::createFromFormat('Y-m-d H:i:s', $stored, $zone),
                    "$stored $zone",
                );
            }
        }

        $this->assertNull(GreasedCarbon::createFromFormat('Y-m-d H:i:s', '0000-01-01 00:00:00')->toJSON());
    }

    /** Negative years (via setYear) reach Carbon's six-digit form. */
    public function test_negative_and_large_years_defer_to_carbon(): void
    {
        foreach ([-1, -44, 10000, 12345] as $year) {
            $this->assertSameJsonForms(
                Carbon::create(2000, 6, 15, 12)->setYear($year),
                GreasedCarbon::create(2000, 6, 15, 12)->setYear($year),
                "year $year",
            );
        }
    }

    /** serializeUsing() and per-instance settings decide whether toJSON() runs at all — still honored. */
    public function test_serializer_settings_are_honored(): void
    {
        Carbon::serializeUsing('Y');
        $this->assertSame(json_encode(Carbon::create(2026, 1, 2)), json_encode(GreasedCarbon::create(2026, 1, 2)));
        $this->assertSame('"2026"', json_encode(GreasedCarbon::create(2026, 1, 2)));

        Carbon::serializeUsing(static fn ($date) => 'custom:'.$date->day);
        $this->assertSame('"custom:2"', json_encode(GreasedCarbon::create(2026, 1, 2)));
        Carbon::serializeUsing(null);

        $local = GreasedCarbon::create(2026, 1, 2)->settings(['toJsonFormat' => 'Y-m']);
        $this->assertSame('"2026-01"', json_encode($local));
    }

    /** keepOffset is a different shape; Carbon owns it. Mutation and copies keep working. */
    public function test_keep_offset_mutation_and_copies(): void
    {
        $vanilla = Carbon::create(2026, 3, 4, 5, 6, 7, 'Asia/Kolkata');
        $greased = GreasedCarbon::create(2026, 3, 4, 5, 6, 7, 'Asia/Kolkata');

        $this->assertSame($vanilla->toISOString(true), $greased->toISOString(true));

        $vanilla->addDays(40)->setTimezone('America/Los_Angeles');
        $greased->addDays(40)->setTimezone('America/Los_Angeles');
        $this->assertSameJsonForms($vanilla, $greased, 'after mutation');

        $this->assertInstanceOf(GreasedCarbon::class, $greased->copy());
        $this->assertSameJsonForms($vanilla->copy()->subYears(3), $greased->copy()->subYears(3), 'copy');
    }

    /** Timestamps and datetime casts read as GreasedCarbon with the same instant and JSON. */
    public function test_model_date_reads_match_vanilla(): void
    {
        foreach ([GreasedCarbonModel::class, GreasedCarbonFullModel::class] as $greasedClass) {
            $row = ['id' => 1, 'event_at' => '2026-05-06 07:08:09', 'born_on' => '1990-02-03', 'archived_at' => '2025-01-01 00:00:00', 'created_at' => '2026-01-02 03:04:05', 'updated_at' => null];
            $vanilla = (new VanillaCarbonModel)->newFromBuilder($row);
            $greased = (new $greasedClass)->newFromBuilder($row);

            foreach (['event_at', 'created_at'] as $key) {
                $this->assertInstanceOf(GreasedCarbon::class, $greased->{$key}, "$greasedClass $key");
                $this->assertSameJsonForms($vanilla->{$key}, $greased->{$key}, "$greasedClass $key");
                $this->assertSame($vanilla->{$key}->format('Y-m-d H:i:s.u e'), $greased->{$key}->format('Y-m-d H:i:s.u e'));
            }

            $this->assertNull($greased->updated_at);
            $this->assertSame(json_encode($vanilla->only(['event_at', 'born_on', 'archived_at', 'created_at'])), json_encode($greased->only(['event_at', 'born_on', 'archived_at', 'created_at'])));
            $this->assertSame(json_encode($vanilla), json_encode($greased), "$greasedClass toJson");
            $this->assertSame(get_class($vanilla->archived_at), get_class($greased->archived_at), 'immutable casts are not redirected');
        }
    }

    /** Every non-storage-string input keeps vanilla's class and value. */
    public function test_other_inputs_defer_to_vanilla(): void
    {
        $vanilla = new VanillaCarbonModel;
        $greased = new GreasedCarbonModel;

        $inputs = [
            'timestamp int' => 1767323045,
            'timestamp string' => '1767323045',
            'Y-m-d date' => '2026-01-02',
            'Carbon' => Carbon::create(2026, 1, 2, 3, 4, 5),
            'DateTimeImmutable' => new DateTimeImmutable('2026-01-02 03:04:05.123456', new \DateTimeZone('Asia/Kolkata')),
            'other string' => '2nd January 2026 3pm',
            'microseconds (datetime(6))' => '2026-01-02 03:04:05.123456',
            'offset (Postgres timestamptz)' => '2026-01-02 03:04:05+00',
            'half-hour offset' => '2026-01-02 03:04:05+05:30',
        ];

        foreach ($inputs as $label => $input) {
            $expected = $vanilla->pubAsDateTime($input);
            $actual = $greased->pubAsDateTime($input);

            $this->assertSame(get_class($expected), get_class($actual), $label);
            $this->assertSame($expected->format('Y-m-d H:i:s.u e'), $actual->format('Y-m-d H:i:s.u e'), $label);
        }
    }

    /** A string neither branch can parse fails exactly as vanilla fails. */
    public function test_unparseable_string_throws_like_vanilla(): void
    {
        $outcome = function (object $model): string {
            try {
                return 'returned '.get_class($model->pubAsDateTime('not a date'));
            } catch (Throwable $e) {
                return get_class($e).': '.$e->getMessage();
            }
        };

        $this->assertSame($outcome(new VanillaCarbonModel), $outcome(new GreasedCarbonModel));
    }

    /** A Carbon factory set with Date::useFactory() is honored, as in vanilla. */
    public function test_custom_date_factory_is_left_alone(): void
    {
        $row = ['id' => 1, 'created_at' => '2026-01-02 03:04:05'];

        Date::useFactory(new Factory([], CarbonImmutable::class));
        $vanilla = (new VanillaCarbonModel)->newFromBuilder($row)->created_at;
        $greased = (new GreasedCarbonModel)->newFromBuilder($row)->created_at;

        $this->assertInstanceOf(CarbonImmutable::class, $vanilla);
        $this->assertSame(get_class($vanilla), get_class($greased));
    }

    /** A swapped or mocked Date facade (Date::swap(), Date::shouldReceive()) is honored, as in vanilla. */
    public function test_swapped_date_facade_is_left_alone(): void
    {
        $row = ['id' => 1, 'created_at' => '2026-01-02 03:04:05'];

        try {
            // A factory that marks every date it builds, so we can tell who built it.
            Date::swap(new class extends DateFactory
            {
                public function __call($method, $parameters)
                {
                    return parent::__call($method, $parameters)->setMicro(424242);
                }
            });
            $vanilla = (new VanillaCarbonModel)->newFromBuilder($row)->created_at;
            $greased = (new GreasedCarbonModel)->newFromBuilder($row)->created_at;
            $this->assertSame(424242, $vanilla->micro);
            $this->assertSame(get_class($vanilla), get_class($greased));
            $this->assertSame($vanilla->format('Y-m-d H:i:s.u'), $greased->format('Y-m-d H:i:s.u'));

            // A plain subclass that changes nothing still counts as "not Laravel's": stand aside.
            Date::swap(new class extends DateFactory {});
            $this->assertSame(Carbon::class, get_class((new GreasedCarbonModel)->newFromBuilder($row)->created_at));
        } finally {
            Date::swap(new DateFactory);
        }

        $this->assertInstanceOf(GreasedCarbon::class, (new GreasedCarbonModel)->newFromBuilder($row)->created_at);
    }

    /** Apps that swapped the date class keep getting exactly what they asked for. */
    public function test_swapped_date_factory_is_left_alone(): void
    {
        $row = ['id' => 1, 'created_at' => '2026-01-02 03:04:05'];

        Date::use(CarbonImmutable::class);
        $this->assertInstanceOf(CarbonImmutable::class, (new GreasedCarbonModel)->newFromBuilder($row)->created_at);

        Date::useDefault();
        Date::useCallable(static fn ($date) => $date->addHour());
        $vanilla = (new VanillaCarbonModel)->newFromBuilder($row)->created_at;
        $greased = (new GreasedCarbonModel)->newFromBuilder($row)->created_at;
        $this->assertSame(get_class($vanilla), get_class($greased));
        $this->assertSame('2026-01-02 04:04:05', $greased->format('Y-m-d H:i:s'));

        Date::useDefault();
        $this->assertInstanceOf(GreasedCarbon::class, (new GreasedCarbonModel)->newFromBuilder($row)->created_at);
    }

    /** A custom $dateFormat still drives the parse. */
    public function test_custom_date_format(): void
    {
        $row = ['id' => 1, 'created_at' => '2026-01-02 03:04:05.654321'];
        $vanilla = (new VanillaMicroModel)->newFromBuilder($row);
        $greased = (new GreasedMicroModel)->newFromBuilder($row);

        $this->assertInstanceOf(GreasedCarbon::class, $greased->created_at);
        $this->assertSameJsonForms($vanilla->created_at, $greased->created_at, 'microsecond format');
        $this->assertSame(json_encode($vanilla), json_encode($greased));
    }

    /**
     * A date-only or Unix-timestamp storage format must still take vanilla's dedicated branches
     * (startOfDay() for Y-m-d, createFromTimestamp() in the default zone for numerics) — a plain
     * createFromFormat() would keep the current time or a "+00:00" zone instead.
     */
    public function test_date_only_and_unix_storage_formats(): void
    {
        $this->travelTo(Carbon::create(2030, 1, 1, 13, 14, 15));

        foreach ([[VanillaDateOnlyModel::class, GreasedDateOnlyModel::class, '2026-01-02'], [VanillaUnixModel::class, GreasedUnixModel::class, '1767323045']] as [$vanillaClass, $greasedClass, $stored]) {
            $vanilla = (new $vanillaClass)->newFromBuilder(['id' => 1, 'created_at' => $stored])->created_at;
            $greased = (new $greasedClass)->newFromBuilder(['id' => 1, 'created_at' => $stored])->created_at;

            $this->assertSame(get_class($vanilla), get_class($greased), $greasedClass);
            $this->assertSame($vanilla->format('Y-m-d H:i:s.u e'), $greased->format('Y-m-d H:i:s.u e'), $greasedClass);
        }
    }

    /** Writes format the value back to storage the same way. */
    public function test_writes_round_trip(): void
    {
        $vanilla = (new VanillaCarbonModel)->newFromBuilder(['id' => 1, 'created_at' => '2026-01-02 03:04:05']);
        $greased = (new GreasedCarbonModel)->newFromBuilder(['id' => 1, 'created_at' => '2026-01-02 03:04:05']);

        $vanilla->event_at = $vanilla->created_at->addDay();
        $greased->event_at = $greased->created_at->addDay();

        $this->assertSame($vanilla->getAttributes()['event_at'], $greased->getAttributes()['event_at']);
        $this->assertSame($vanilla->fromDateTime('2026-07-08 09:10:11'), $greased->fromDateTime('2026-07-08 09:10:11'));
    }

    private function assertSameJsonForms(Carbon $vanilla, GreasedCarbon $greased, string $label): void
    {
        $this->assertSame($vanilla->toISOString(), $greased->toISOString(), "toISOString $label");
        $this->assertSame($vanilla->toJSON(), $greased->toJSON(), "toJSON $label");
        $this->assertSame(json_encode($vanilla), json_encode($greased), "json_encode $label");
    }
}

class VanillaCarbonModel extends Model
{
    protected $table = 'carbon';

    protected $casts = ['event_at' => 'datetime', 'born_on' => 'date', 'archived_at' => 'immutable_datetime'];

    public function pubAsDateTime($value)
    {
        return $this->asDateTime($value);
    }
}

class GreasedCarbonModel extends Model
{
    use HasGreasedCarbon;

    protected $table = 'carbon';

    protected $casts = ['event_at' => 'datetime', 'born_on' => 'date', 'archived_at' => 'immutable_datetime'];

    public function pubAsDateTime($value)
    {
        return $this->asDateTime($value);
    }
}

class GreasedCarbonFullModel extends Model
{
    use HasGrease;
    use HasGreasedCarbon;

    protected $table = 'carbon';

    protected $casts = ['event_at' => 'datetime', 'born_on' => 'date', 'archived_at' => 'immutable_datetime'];
}

class VanillaMicroModel extends Model
{
    protected $table = 'carbon';

    protected $dateFormat = 'Y-m-d H:i:s.u';
}

class GreasedMicroModel extends Model
{
    use HasGreasedCarbon;

    protected $table = 'carbon';

    protected $dateFormat = 'Y-m-d H:i:s.u';
}

class VanillaDateOnlyModel extends Model
{
    protected $table = 'carbon';

    protected $dateFormat = 'Y-m-d';
}

class GreasedDateOnlyModel extends Model
{
    use HasGreasedCarbon;

    protected $table = 'carbon';

    protected $dateFormat = 'Y-m-d';
}

class VanillaUnixModel extends Model
{
    protected $table = 'carbon';

    protected $dateFormat = 'U';
}

class GreasedUnixModel extends Model
{
    use HasGreasedCarbon;

    protected $table = 'carbon';

    protected $dateFormat = 'U';
}
