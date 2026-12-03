<?php

namespace Grease\Serialized;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * Thrown in verify mode when the fast path's JSON differs from the ordinary query's. It names the
 * first place they differ, so the case can be reproduced and either fixed or added to the plan's
 * fallback list.
 */
class SerializedMismatch extends LogicException
{
    /**
     * @param  array<int, mixed>  $expected  what `->get()->toArray()` returned
     * @param  array<int, mixed>  $actual  what the fast path returned
     */
    public static function assertSame(array $expected, array $actual, Builder $builder): void
    {
        if (json_encode($expected) === json_encode($actual)) {
            return;
        }

        $path = self::firstDifference($expected, $actual, '');

        throw new self(sprintf(
            'greased() output differs from Eloquent for %s at %s: expected %s, got %s. SQL: %s',
            $builder->getModel()::class,
            $path['path'] === '' ? '(root)' : $path['path'],
            self::describe($path['expected']),
            self::describe($path['actual']),
            $builder->toRawSql(),
        ));
    }

    /** @return array{path: string, expected: mixed, actual: mixed} */
    private static function firstDifference(mixed $expected, mixed $actual, string $path): array
    {
        if (is_array($expected) && is_array($actual)) {
            if (array_keys($expected) !== array_keys($actual)) {
                return ['path' => $path.' (keys)', 'expected' => array_keys($expected), 'actual' => array_keys($actual)];
            }

            foreach ($expected as $key => $value) {
                if (json_encode($value) !== json_encode($actual[$key])) {
                    return self::firstDifference($value, $actual[$key], $path.'.'.$key);
                }
            }
        }

        return ['path' => $path, 'expected' => $expected, 'actual' => $actual];
    }

    private static function describe(mixed $value): string
    {
        $json = json_encode($value);

        return strlen((string) $json) > 200 ? substr($json, 0, 200).'…' : (string) $json;
    }
}
