<?php

/**
 * RowMap Reader-Family Disambiguation.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Database;

use Phlix\Shared\Database\RowMap;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * S-shared-045 (finding shared-073) — the three-way nullable-string family is
 * a selection hazard, so this suite pins both halves of the cure:
 *
 * 1. the class-head COMPARISON TABLE, executed as a per-shape expectation
 *    matrix over the three intent-named canonical readers; and
 * 2. the ALIAS-SHIM contract, i.e. that each legacy spelling (`nullableStr`,
 *    `nullableStringFromScalar`, `nullableScalarStr`) delegates
 *    byte-identically onto its canonical alias, stays public, and carries the
 *    `@internal` tag that marks it for the later BC deletion cut.
 *
 * The differential is the proof: the same row goes to the shim and to the
 * alias and the two outputs must be identical for every value shape, so the
 * rename cannot have moved a byte of behavior. `RowMapAccessorsTest.php`
 * guards each vocabulary's SEMANTICS (and keeps calling the legacy spellings,
 * which is itself the shim-still-works pin); this file guards the NAMING law
 * that keeps the three from being confused.
 */
#[CoversClass(RowMap::class)]
final class RowMapReaderFamilyTest extends TestCase
{
    /**
     * One row of the class-head comparison table.
     *
     * @return array<string, array{row: array<string, mixed>, strict: ?string, orEmpty: ?string, orNull: ?string}>
     */
    public static function tableShapes(): array
    {
        return [
            'real string' => [
                'row' => ['x' => 'abc'],
                'strict' => 'abc',
                'orEmpty' => 'abc',
                'orNull' => 'abc',
            ],
            'empty string' => [
                'row' => ['x' => ''],
                'strict' => '',
                'orEmpty' => '',
                'orNull' => '',
            ],
            'int' => [
                'row' => ['x' => 55],
                'strict' => null,
                'orEmpty' => '55',
                'orNull' => '55',
            ],
            'float' => [
                'row' => ['x' => 7.9],
                'strict' => null,
                'orEmpty' => '7.9',
                'orNull' => '7.9',
            ],
            'bool true' => [
                'row' => ['x' => true],
                'strict' => null,
                'orEmpty' => '1',
                'orNull' => '1',
            ],
            'bool false' => [
                'row' => ['x' => false],
                'strict' => null,
                'orEmpty' => '',
                'orNull' => '',
            ],
            'array' => [
                'row' => ['x' => ['a']],
                'strict' => null,
                'orEmpty' => '',
                'orNull' => null,
            ],
            'object' => [
                'row' => ['x' => new \stdClass()],
                'strict' => null,
                'orEmpty' => '',
                'orNull' => null,
            ],
        ];
    }

    /**
     * The class-head table, executed: each shape must land on exactly the
     * value the docblock column promises for that reader.
     *
     * @param array<string, mixed> $row
     */
    #[DataProvider('tableShapes')]
    public function testTheComparisonTableHoldsForEveryValueShape(
        array $row,
        ?string $strict,
        ?string $orEmpty,
        ?string $orNull
    ): void {
        $this->assertSame(
            $strict,
            RowMap::nullableStrictString($row, 'x'),
            'the STRICT reader never casts'
        );
        $this->assertSame(
            $orEmpty,
            RowMap::nullableScalarStringOrEmpty($row, 'x'),
            "the OrEmpty reader casts scalars and collapses non-scalars to ''"
        );
        $this->assertSame(
            $orNull,
            RowMap::nullableScalarStringOrNull($row, 'x'),
            'the OrNull reader casts scalars and collapses non-scalars to null'
        );
    }

    public function testTheMissingKeyAndExplicitNullColumnsHydrateNullInAllThreeReaders(): void
    {
        foreach ([[], ['x' => null]] as $row) {
            $this->assertNull(RowMap::nullableStrictString($row, 'x'));
            $this->assertNull(RowMap::nullableScalarStringOrEmpty($row, 'x'));
            $this->assertNull(RowMap::nullableScalarStringOrNull($row, 'x'));
        }
    }

    public function testTheThreeReadersStillDisagreeWhereTheTableSaysTheyMust(): void
    {
        // The E-09 no-harmonization law restated for the alias family: one
        // non-scalar input, three pinned outcomes, never collapsed together.
        $nonScalar = ['x' => ['a']];
        $this->assertNull(RowMap::nullableStrictString($nonScalar, 'x'));
        $this->assertSame('', RowMap::nullableScalarStringOrEmpty($nonScalar, 'x'));
        $this->assertNull(RowMap::nullableScalarStringOrNull($nonScalar, 'x'));

        $numeric = ['x' => 55];
        $this->assertNull(RowMap::nullableStrictString($numeric, 'x'), 'STRICT is not a cast');
        $this->assertSame('55', RowMap::nullableScalarStringOrEmpty($numeric, 'x'));
        $this->assertSame('55', RowMap::nullableScalarStringOrNull($numeric, 'x'));
    }

    public function testTheResourceShapeCollapsesLikeTheOtherNonScalars(): void
    {
        $handle = fopen('php://memory', 'r');
        $this->assertIsResource($handle);
        $row = ['x' => $handle];

        $this->assertNull(RowMap::nullableStrictString($row, 'x'));
        $this->assertSame('', RowMap::nullableScalarStringOrEmpty($row, 'x'));
        $this->assertNull(RowMap::nullableScalarStringOrNull($row, 'x'));

        fclose($handle);
    }

    public function testNullableStrShimDelegatesByteIdenticallyToItsCanonicalAlias(): void
    {
        foreach ($this->allProbeRows() as $shape => $row) {
            $this->assertSame(
                RowMap::nullableStrictString($row, 'x'),
                RowMap::nullableStr($row, 'x'),
                "the @internal shim nullableStr() must agree with nullableStrictString() on '{$shape}'"
            );
        }
    }

    public function testNullableStringFromScalarShimDelegatesByteIdenticallyToItsCanonicalAlias(): void
    {
        foreach ($this->allProbeRows() as $shape => $row) {
            $this->assertSame(
                RowMap::nullableScalarStringOrEmpty($row, 'x'),
                RowMap::nullableStringFromScalar($row, 'x'),
                "the @internal shim nullableStringFromScalar() must agree with its alias on '{$shape}'"
            );
        }
    }

    public function testNullableScalarStrShimDelegatesByteIdenticallyToItsCanonicalAlias(): void
    {
        foreach ($this->allProbeRows() as $shape => $row) {
            $this->assertSame(
                RowMap::nullableScalarStringOrNull($row, 'x'),
                RowMap::nullableScalarStr($row, 'x'),
                "the @internal shim nullableScalarStr() must agree with nullableScalarStringOrNull() on '{$shape}'"
            );
        }
    }

    public function testEveryCanonicalAliasIsPublicStaticAndNotTaggedInternal(): void
    {
        foreach (self::canonicalReaders() as $method) {
            $reflection = new ReflectionMethod(RowMap::class, $method);
            $this->assertTrue(
                $reflection->isPublic(),
                "RowMap::{$method}() is the canonical form new cohorts write against, so it must be public"
            );
            $this->assertTrue($reflection->isStatic(), "RowMap::{$method}() must stay a static accessor");
            $this->assertStringNotContainsString(
                '@internal',
                (string) $reflection->getDocComment(),
                "RowMap::{$method}() is the surviving name; only the legacy spelling may be doomed"
            );
        }
    }

    public function testEveryLegacySpellingStaysPublicAndCarriesTheInternalShimTag(): void
    {
        foreach (self::legacyShims() as $method) {
            $reflection = new ReflectionMethod(RowMap::class, $method);
            $this->assertTrue(
                $reflection->isPublic(),
                "RowMap::{$method}() is an alias-shim: the old spelling must keep resolving for pinned call sites"
            );
            $this->assertTrue($reflection->isStatic(), "RowMap::{$method}() must stay a static accessor");
            $this->assertStringContainsString(
                '@internal',
                (string) $reflection->getDocComment(),
                "RowMap::{$method}() must carry the @internal tag marking it for the later BC deletion cut"
            );
        }
    }

    public function testShimsAndAliasesShareTheNameEncodedNullPolicySignature(): void
    {
        // The explicit-default mandate family law (see
        // RowMapAccessorsTest::testEveryValueAccessorRequiresItsDefaultArgument):
        // the NULL policy lives in the METHOD NAME, so neither half of an
        // alias pair may grow a hidden default parameter.
        foreach ([...self::canonicalReaders(), ...self::legacyShims()] as $method) {
            $reflection = new ReflectionMethod(RowMap::class, $method);
            $this->assertSame(
                2,
                $reflection->getNumberOfParameters(),
                "RowMap::{$method}() is name-encoded NULL policy: (row, column) only, no default parameter"
            );
            $this->assertSame(
                2,
                $reflection->getNumberOfRequiredParameters(),
                "RowMap::{$method}() must require both parameters"
            );
        }
    }

    /**
     * Every shape the table enumerates, plus the two null arms.
     *
     * @return array<string, array<string, mixed>>
     */
    private function allProbeRows(): array
    {
        $rows = [];
        foreach (self::tableShapes() as $shape => $columns) {
            $rows[$shape] = $columns['row'];
        }
        $rows['missing key'] = [];
        $rows['explicit null'] = ['x' => null];

        return $rows;
    }

    /**
     * @return list<string>
     */
    private static function canonicalReaders(): array
    {
        return ['nullableStrictString', 'nullableScalarStringOrEmpty', 'nullableScalarStringOrNull'];
    }

    /**
     * @return list<string>
     */
    private static function legacyShims(): array
    {
        return ['nullableStr', 'nullableStringFromScalar', 'nullableScalarStr'];
    }
}
