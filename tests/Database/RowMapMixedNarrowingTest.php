<?php

/**
 * RowMap Mixed-Narrowing Arms.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Database;

use ArrayObject;
use Phlix\Shared\Database\RowMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * shared-036 / S-shared-026 — the row-NARROWING half of RowMap had zero
 * direct tests.
 *
 * `RowMapAccessorsTest` and `RowMapReaderFamilyTest` guard the E-09
 * value-coercion accessors, but every one of those accessors consumes a
 * map that `fromMixed()` already produced, and every result set passes
 * through `listFromMixed()` first — the two entry points both consumers
 * (phlix-server, phlix-hub) stand on were only ever exercised from the
 * outside, in each host's own tree. This suite pins them at their own
 * home: the non-array arms, the key-narrowing arms (including the
 * numeric-string-key asymmetry no caller reasons about explicitly), the
 * value-verbatim law, and the list re-indexing `listFromMixed()` performs
 * on a result set whose rows arrive under non-list keys.
 *
 * These are characterization pins: the shapes below are what the estate
 * drivers hand this kernel (Workerman returns `array<int, array>` rows,
 * each row an `array<mixed, mixed>` as far as the type system is
 * concerned), and the outputs are frozen here so a refactor of the loop
 * cannot silently widen or narrow what a `fromRow()` cohort sees.
 *
 * @package Phlix\Shared\Tests\Database
 */
#[CoversClass(RowMap::class)]
final class RowMapMixedNarrowingTest extends TestCase
{
    /**
     * Every non-array value collapses to the empty map — the arm that
     * keeps a driver returning `false`, `null` or a bare string from
     * exploding inside a DTO hydrator.
     *
     * @return array<string, array{mixed}>
     */
    public static function nonArrayValues(): array
    {
        return [
            'null' => [null],
            'true' => [true],
            'false' => [false],
            'zero int' => [0],
            'positive int' => [42],
            'negative int' => [-7],
            'float' => [1.5],
            'empty string' => [''],
            'non-empty string' => ['id=1'],
            'object' => [new stdClass()],
            'array-like object' => [new ArrayObject(['a' => 1])],
            'list-shaped string map' => ['[]'],
        ];
    }

    #[DataProvider('nonArrayValues')]
    public function test_from_mixed_collapses_every_non_array_to_the_empty_map(mixed $value): void
    {
        $this->assertSame([], RowMap::fromMixed($value));
    }

    #[DataProvider('nonArrayValues')]
    public function test_list_from_mixed_collapses_every_non_array_to_the_empty_list(mixed $value): void
    {
        $this->assertSame([], RowMap::listFromMixed($value));
    }

    public function test_from_mixed_of_an_empty_array_is_an_empty_map(): void
    {
        $this->assertSame([], RowMap::fromMixed([]));
    }

    /**
     * The narrowing law in one assertion: string keys are kept, integer
     * keys are DISCARDED (not stringified), and the values ride through
     * untouched — including a NULL value, which stays a present key.
     */
    public function test_from_mixed_keeps_string_keys_and_discards_integer_keys(): void
    {
        $row = [
            'id' => 7,
            0 => 'first',
            'name' => 'phlix',
            3 => 'sparse',
            'nullable' => null,
        ];

        $this->assertSame(['id' => 7, 'name' => 'phlix', 'nullable' => null], RowMap::fromMixed($row));
    }

    /**
     * The asymmetry a caller cannot see coming: PHP normalises an integer
     * STRING key to a real int key at array-literal time, so a column
     * literally named `7` is dropped while one named `07` (not a canonical
     * int spelling) survives. Pinned because `fromMixed()` filters on
     * `is_string($key)` and nothing else can restore the distinction.
     */
    public function test_from_mixed_drops_canonical_numeric_names_and_keeps_padded_ones(): void
    {
        $row = ['7' => 'dropped', '07' => 'kept', '-1' => 'dropped', '1e2' => 'kept'];

        $this->assertSame(['07' => 'kept', '1e2' => 'kept'], RowMap::fromMixed($row));
    }

    /**
     * Values are never coerced, copied or unwrapped: the map is a key
     * filter, so a nested array, an object and a binary string come back
     * exactly as they went in — the object by IDENTITY, which is what lets
     * a hydrated row keep referencing a shared value object.
     */
    public function test_from_mixed_passes_values_through_verbatim(): void
    {
        $object = new stdClass();
        $row = [
            'nested' => ['a' => ['b' => 1]],
            'list' => [1, 2, 3],
            'object' => $object,
            'binary' => "\x00\xff bytes",
            'float' => 7.0,
            'bool' => false,
        ];

        $narrowed = RowMap::fromMixed($row);

        $this->assertSame($row, $narrowed);
        $this->assertSame($object, $narrowed['object'], 'the value object must not be cloned');
    }

    public function test_from_mixed_preserves_the_key_order_of_the_row(): void
    {
        $row = ['z' => 1, 'a' => 2, 'm' => 3];

        $this->assertSame(['z', 'a', 'm'], array_keys(RowMap::fromMixed($row)));
    }

    /**
     * Fixpoint law: a narrowed map re-narrows to itself, so a consumer may
     * hand a row to `fromMixed()` twice (its own map plus a driver's map)
     * without changing a byte.
     */
    public function test_from_mixed_is_idempotent(): void
    {
        $row = ['id' => 1, 2 => 'dropped', 'name' => 'x'];

        $once = RowMap::fromMixed($row);
        $twice = RowMap::fromMixed($once);

        $this->assertSame($once, $twice);
    }

    /**
     * A result set whose entries are not arrays (a driver that appended a
     * status marker, a `false` from a half-failed fetch) drops them and
     * keeps a LIST — not a filtered copy that preserves the input's keys.
     * The surviving rows re-index to 0..n-1 whether the input was keyed
     * by string, by sparse offset, or by neither.
     */
    public function test_list_from_mixed_drops_non_array_rows_and_reindexes(): void
    {
        $rows = [
            'first' => ['id' => 1],
            ['id' => 2],
            'a status marker',
            false,
            null,
            9 => ['id' => 3],
        ];

        $list = RowMap::listFromMixed($rows);

        $this->assertSame(
            [
                ['id' => 1],
                ['id' => 2],
                ['id' => 3],
            ],
            $list,
            'the surviving rows are re-indexed 0..n-1, never left at their input offsets',
        );
        $this->assertSame([0, 1, 2], array_keys($list), 'the result is a list, not a sparse map');
    }

    public function test_list_from_mixed_of_an_empty_result_set_is_an_empty_list(): void
    {
        $this->assertSame([], RowMap::listFromMixed([]));
    }

    /**
     * The composition law: `listFromMixed()` narrows EACH row through
     * `fromMixed()`, so a driver's `array<int, array>` with integer column
     * keys (a numeric-indexed fetch result) yields a list of EMPTY maps —
     * the shape a `fromRow()` cohort reads as "no columns", never as
     * "column 0".
     */
    public function test_list_from_mixed_narrows_every_row_internally(): void
    {
        $rows = [
            [0 => 'a', 1 => 'b'],
            ['id' => 5, 2 => 'dropped'],
        ];

        $this->assertSame([[], ['id' => 5]], RowMap::listFromMixed($rows));
    }

    /**
     * A row whose value is itself an array keeps that array verbatim — the
     * narrowing is one level deep (keys of the ROW), never recursive into
     * JSON-column payloads.
     */
    public function test_list_from_mixed_does_not_recurse_into_row_values(): void
    {
        $rows = [['meta' => [0 => 'kept as a value', 'k' => 'kept as a key']]];

        $this->assertSame(
            [['meta' => [0 => 'kept as a value', 'k' => 'kept as a key']]],
            RowMap::listFromMixed($rows),
        );
    }

    /**
     * Fixpoint law for the list form: a narrowed list re-narrows to
     * itself, so a consumer may fold a driver result and a cached map
     * through the same door without a second pass changing anything.
     */
    public function test_list_from_mixed_is_idempotent(): void
    {
        $rows = [['id' => 1, 0 => 'x'], 'drop me', ['name' => 'y']];

        $once = RowMap::listFromMixed($rows);
        $twice = RowMap::listFromMixed($once);

        $this->assertSame($once, $twice);
    }

    /**
     * The two entry points agree at the seam: a single row handed to
     * `listFromMixed()` (a one-row result set) yields the same map as
     * `fromMixed()` on that row — no key survives one door and not the
     * other.
     */
    public function test_the_two_narrowings_agree_on_one_row(): void
    {
        $row = ['id' => 9, 0 => 'dropped', 'name' => 'solo'];

        $this->assertSame([RowMap::fromMixed($row)], RowMap::listFromMixed([$row]));
    }
}
