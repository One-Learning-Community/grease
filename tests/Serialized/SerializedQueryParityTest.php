<?php

namespace Grease\Tests\Serialized;

use Grease\Concerns\HasGrease;
use Grease\Serialized\Fallback;
use Grease\Serialized\GreaseSerializedServiceProvider;
use Grease\Serialized\SerializationPlan;
use Grease\Serialized\SerializedMismatch;
use Grease\Serialized\SerializedQuery;
use Grease\Tests\Fixtures\Status;
use Grease\Tests\TestCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class SqAuthor extends Model
{
    protected $table = 'sq_authors';

    public function posts(): HasMany
    {
        return $this->hasMany(SqPost::class, 'author_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(SqProfile::class, 'author_id');
    }
}

class SqPost extends Model
{
    protected $table = 'sq_posts';

    protected $casts = ['published' => 'boolean', 'published_at' => 'datetime', 'meta' => 'array', 'status' => Status::class];

    public function author(): BelongsTo
    {
        return $this->belongsTo(SqAuthor::class, 'author_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(SqComment::class, 'post_id');
    }

    public function authorWithDefault(): BelongsTo
    {
        return $this->belongsTo(SqAuthor::class, 'author_id')->withDefault(['name' => 'nobody']);
    }
}

class SqComment extends Model
{
    protected $table = 'sq_comments';

    protected $hidden = ['secret'];
}

class SqProfile extends Model
{
    protected $table = 'sq_profiles';
}

class GreasedSqPost extends SqPost
{
    use HasGrease;

    public function author(): BelongsTo
    {
        return $this->belongsTo(GreasedSqAuthor::class, 'author_id');
    }
}

class GreasedSqAuthor extends SqAuthor
{
    use HasGrease;
}

/** Every cast kind the fixture suite covers, minus the class-castable one. */
class SqRich extends Model
{
    use HasGrease;

    protected $table = 'sq_rich';

    protected $casts = [
        'int_val' => 'integer', 'real_val' => 'real', 'float_val' => 'double', 'dec_val' => 'decimal:2',
        'str_val' => 'string', 'bool_val' => 'boolean', 'obj_val' => 'object', 'arr_val' => 'array',
        'json_val' => 'json', 'coll_val' => 'collection', 'date_val' => 'date', 'dt_val' => 'datetime',
        'cdt_val' => 'datetime:Y-m-d', 'imm_date_val' => 'immutable_date', 'imm_dt_val' => 'immutable_datetime',
        'icdt_val' => 'immutable_datetime:Y-m-d', 'ts_val' => 'timestamp', 'hashed_val' => 'hashed',
        'status_val' => Status::class,
    ];
}

class SqAppends extends SqPost
{
    protected $appends = ['shout'];

    public function getShoutAttribute(): string
    {
        return strtoupper($this->title);
    }
}

class SqAccessor extends SqPost
{
    public function getTitleAttribute(string $value): string
    {
        return ucfirst($value);
    }
}

/** Like the platform's BaseModel: jsonSerialize() does more than toArray(). */
class SqJsonSerialize extends SqPost
{
    public function jsonSerialize(): mixed
    {
        return $this->toArray() + ['serialized_by' => 'jsonSerialize'];
    }
}

/**
 * The contract for `->greased()`: for every query shape it supports, the JSON of the result is
 * byte-identical to the JSON of the ordinary Eloquent query. Strict mode is on throughout, so a
 * passing test also proves the fast path ran rather than the fallback.
 */
class SerializedQueryParityTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [GreaseSerializedServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        SerializedQuery::$strict = true;
        SerializationPlan::flush();

        Schema::create('sq_authors', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name');
            $t->timestamps();
        });
        Schema::create('sq_profiles', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('author_id');
            $t->string('bio');
        });
        Schema::create('sq_posts', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('author_id')->nullable();
            $t->string('title');
            $t->boolean('published')->nullable();
            $t->dateTime('published_at')->nullable();
            $t->text('meta')->nullable();
            $t->string('status')->nullable();
            $t->timestamps();
        });
        Schema::create('sq_comments', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('post_id');
            $t->string('body');
            $t->string('secret');
        });

        foreach ([1, 2, 3] as $a) {
            DB::table('sq_authors')->insert(['name' => "author $a", 'created_at' => '2026-01-0'.$a.' 10:00:00', 'updated_at' => '2026-02-01 00:00:00']);
        }
        DB::table('sq_profiles')->insert([['author_id' => 1, 'bio' => 'first'], ['author_id' => 3, 'bio' => 'third']]);

        foreach (range(1, 12) as $p) {
            DB::table('sq_posts')->insert([
                'author_id' => $p === 12 ? null : ($p % 3) + 1,
                'title' => "post $p",
                'published' => $p % 2,
                'published_at' => $p % 4 === 0 ? null : '2026-03-'.str_pad((string) $p, 2, '0', STR_PAD_LEFT).' 08:30:00',
                'meta' => $p % 5 === 0 ? null : json_encode(['n' => $p, 'tags' => ['a', 'b']]),
                'status' => $p % 3 === 0 ? 'inactive' : 'active',
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-02 03:04:05',
            ]);
        }

        foreach (range(1, 20) as $c) {
            DB::table('sq_comments')->insert(['post_id' => ($c % 7) + 1, 'body' => "comment $c", 'secret' => 'x']);
        }
    }

    protected function tearDown(): void
    {
        SerializedQuery::$strict = false;
        SerializedQuery::$verify = false;
        SerializedQuery::$reportFallback = null;
        SerializationPlan::forgetTrustedAppends();

        parent::tearDown();
    }

    /** @param  callable(): Builder  $query */
    private function assertGreasedGetMatches(callable $query): void
    {
        $this->assertSame($query()->get()->toJson(), $query()->greased()->get()->toJson());
    }

    public function test_plain_get_matches_vanilla(): void
    {
        $this->assertGreasedGetMatches(fn () => SqPost::query()->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => GreasedSqPost::query()->orderBy('id'));
    }

    public function test_belongs_to_matches_vanilla_including_a_null_foreign_key(): void
    {
        $this->assertGreasedGetMatches(fn () => SqPost::with('author')->orderByDesc('id'));
        $this->assertGreasedGetMatches(fn () => GreasedSqPost::with('author')->orderByDesc('id'));
    }

    public function test_has_many_and_has_one_match_vanilla(): void
    {
        $this->assertGreasedGetMatches(fn () => SqAuthor::with('posts')->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => SqAuthor::with('profile')->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => SqAuthor::with(['profile', 'posts'])->orderBy('id'));
    }

    public function test_nested_eager_loads_and_hidden_columns_match_vanilla(): void
    {
        $this->assertGreasedGetMatches(fn () => SqAuthor::with('posts.comments')->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => SqPost::with(['author.profile', 'comments'])->orderBy('id'));
    }

    public function test_constrained_eager_load_matches_vanilla(): void
    {
        $this->assertGreasedGetMatches(fn () => SqAuthor::with(['posts' => fn ($q) => $q->where('published', true)->orderByDesc('id')])->orderBy('id'));
    }

    public function test_selected_columns_and_with_count_match_vanilla(): void
    {
        $this->assertGreasedGetMatches(fn () => SqPost::query()->select('id', 'author_id', 'title')->with('author:id,name')->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => SqAuthor::query()->withCount('posts')->orderBy('id'));
    }

    public function test_every_supported_cast_matches_vanilla(): void
    {
        Schema::create('sq_rich', function (Blueprint $t) {
            $t->increments('id');
            foreach (['int_val', 'real_val', 'float_val', 'dec_val', 'str_val', 'bool_val', 'obj_val', 'arr_val', 'json_val',
                'coll_val', 'date_val', 'dt_val', 'cdt_val', 'imm_date_val', 'imm_dt_val', 'icdt_val', 'ts_val', 'hashed_val', 'status_val'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
        });

        DB::table('sq_rich')->insert([
            'int_val' => '10', 'real_val' => '2.5', 'float_val' => '3.14159', 'dec_val' => '12.345', 'str_val' => 'row',
            'bool_val' => '1', 'obj_val' => '{"x":1}', 'arr_val' => '{"a":[1,2]}', 'json_val' => '[1,2,3]',
            'coll_val' => '[4,5]', 'date_val' => '2026-03-04', 'dt_val' => '2026-03-04 09:10:11',
            'cdt_val' => '2026-03-04 09:10:11', 'imm_date_val' => '2026-03-04', 'imm_dt_val' => '2026-03-04 09:10:11',
            'icdt_val' => '2026-03-04 09:10:11', 'ts_val' => '2026-03-04 09:10:11', 'hashed_val' => 'stored',
            'status_val' => 'active', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00.123',
        ]);
        DB::table('sq_rich')->insert(['created_at' => null, 'updated_at' => null]);

        $this->assertGreasedGetMatches(fn () => SqRich::query()->orderBy('id'));
    }

    public function test_paginate_matches_vanilla(): void
    {
        foreach ([1, 2, 3] as $page) {
            $this->assertSame(
                SqPost::with('author')->orderBy('id')->paginate(5, ['*'], 'page', $page)->toJson(),
                SqPost::with('author')->orderBy('id')->greased()->paginate(5, ['*'], 'page', $page)->toJson(),
            );
        }

        $this->assertSame(
            SqPost::where('id', '>', 999)->paginate(5)->toJson(),
            SqPost::where('id', '>', 999)->greased()->paginate(5)->toJson(),
            'an empty page',
        );
    }

    public function test_first_and_find_match_vanilla(): void
    {
        $this->assertSame(json_encode(SqPost::with('author')->orderBy('id')->first()), json_encode(SqPost::with('author')->orderBy('id')->greased()->first()));
        $this->assertSame(json_encode(SqPost::with('author')->find(4)), json_encode(SqPost::with('author')->greased()->find(4)));
        $this->assertNull(SqPost::query()->greased()->find(999));
    }

    public function test_global_scopes_and_soft_constraints_still_apply(): void
    {
        $scoped = fn () => SqPost::query()->withGlobalScope('published', fn (Builder $q) => $q->where('published', true))->with('author')->orderBy('id');

        $this->assertGreasedGetMatches($scoped);
    }

    /** @return array<string, array{0: callable(): Builder, 1: string}> */
    public static function fallbackCases(): array
    {
        return [
            'appends' => [fn () => SqAppends::query()->orderBy('id'), 'appends'],
            'accessor on a column' => [fn () => SqAccessor::query()->orderBy('id'), 'accessor'],
            'withDefault()' => [fn () => SqPost::with('authorWithDefault')->orderBy('id'), 'withDefault'],
            'afterQuery()' => [fn () => SqPost::query()->afterQuery(fn ($posts) => $posts)->orderBy('id'), 'afterQuery'],
        ];
    }

    /**
     * @dataProvider fallbackCases
     *
     * @param  callable(): Builder  $query
     */
    #[DataProvider('fallbackCases')]
    public function test_unsupported_shapes_fall_back_with_identical_output(callable $query, string $reason): void
    {
        try {
            $query()->greased()->get();
            $this->fail('strict mode should have refused this query');
        } catch (Fallback $fallback) {
            $this->assertStringContainsString($reason, $fallback->getMessage());
        }

        SerializedQuery::$strict = false;

        $this->assertSame($query()->get()->toJson(), $query()->greased()->get()->toJson());
    }

    public function test_retrieved_listener_falls_back(): void
    {
        $seen = 0;
        SqProfile::retrieved(function () use (&$seen) {
            $seen++;
        });

        $this->expectException(Fallback::class);

        SqProfile::query()->greased()->get();
    }

    public function test_verify_mode_passes_on_matching_output(): void
    {
        SerializedQuery::$verify = true;

        $result = SqAuthor::with('posts.comments')->orderBy('id')->greased()->paginate(2);

        $this->assertCount(2, $result->items());
    }

    public function test_mismatch_names_the_first_difference(): void
    {
        $expected = [['id' => 1, 'author' => ['name' => 'a', 'created_at' => '2026-01-01T00:00:00.000000Z']]];
        $actual = [['id' => 1, 'author' => ['name' => 'a', 'created_at' => '2026-01-01 00:00:00']]];

        try {
            SerializedMismatch::assertSame($expected, $actual, SqPost::query()->where('id', 1));
            $this->fail('a mismatch should throw');
        } catch (SerializedMismatch $mismatch) {
            $this->assertStringContainsString('SqPost at .0.author.created_at', $mismatch->getMessage());
            $this->assertStringContainsString('"2026-01-01 00:00:00"', $mismatch->getMessage());
        }

        SerializedMismatch::assertSame($expected, $expected, SqPost::query());
    }

    public function test_fallbacks_are_reported_with_their_reason(): void
    {
        SerializedQuery::$strict = false;
        $reported = [];
        SerializedQuery::$reportFallback = function (Fallback $reason, Builder $query) use (&$reported) {
            $reported[] = [$reason->getMessage(), $query->getModel()::class];
        };

        SqAppends::query()->greased()->get();
        SqPost::query()->greased()->get();

        $this->assertSame([['appends (shout)', SqAppends::class]], $reported);
    }

    public function test_jsonserialize_override_falls_back_for_get_but_not_paginate(): void
    {
        // get() results are encoded through each model's jsonSerialize(), so its override counts.
        try {
            SqJsonSerialize::query()->greased()->get();
            $this->fail('strict mode should refuse get() on a jsonSerialize() override');
        } catch (Fallback $fallback) {
            $this->assertStringContainsString('jsonSerialize', $fallback->getMessage());
        }

        SerializedQuery::$strict = false;
        $this->assertSame(SqJsonSerialize::query()->orderBy('id')->get()->toJson(), SqJsonSerialize::query()->orderBy('id')->greased()->get()->toJson());
        $this->assertSame(json_encode(SqJsonSerialize::query()->find(3)), json_encode(SqJsonSerialize::query()->greased()->find(3)));

        // A paginator encodes items with toArray(), so the fast path applies and still matches.
        SerializedQuery::$strict = true;
        $this->assertSame(
            SqJsonSerialize::with('author')->orderBy('id')->paginate(5)->toJson(),
            SqJsonSerialize::with('author')->orderBy('id')->greased()->paginate(5)->toJson(),
        );
    }

    public function test_trusted_append_takes_the_fast_path_and_matches(): void
    {
        // 'shout' reads only the row's own title, so trusting it is a true promise.
        SerializedQuery::trustAppends(SqPost::class, ['shout']);

        $this->assertGreasedGetMatches(fn () => SqAppends::query()->orderBy('id'));
        $this->assertGreasedGetMatches(fn () => SqAppends::with('author')->orderByDesc('id'));
        $this->assertSame(
            SqAppends::with('comments')->orderBy('id')->paginate(4)->toJson(),
            SqAppends::with('comments')->orderBy('id')->greased()->paginate(4)->toJson(),
        );
    }

    public function test_trust_covers_only_the_named_appends(): void
    {
        SerializedQuery::trustAppends(SqPost::class, ['something_else']);

        $this->expectException(Fallback::class);
        $this->expectExceptionMessage('appends (shout)');

        SqAppends::query()->greased()->get();
    }
}
