<?php

/**
 * SyncPlay TimeSync Float-Clock Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\SyncPlay;

use Phlix\Shared\SyncPlay\TimeSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Pins the r2 MAJOR on the lifted SSOT: `getSampleAgeMs()` must TRUNCATE a
 * fractional monotonic reading to whole milliseconds — the shipped console
 * twin's `return (int) max(0, ...)` law at ad09d8d — instead of raising an
 * uncaught TypeError through its `: ?int` return type.
 *
 * The `\Closure(): int` promise on the mono property is a docblock, not a
 * runtime law: the constructor accepts ANY closure, and a float-returning
 * one (a scripted test clock, a decorator, a wrapper over a seconds-scale
 * host timer) reaches the accessor unchanged. A TypeError at that seam is a
 * crash above a resident worker's pump, not a lint — which is why the
 * truncation rides the typed `truncMs()` helper instead of a cast the
 * analysers can prove "redundant" from the docblock model.
 *
 * The float closures are injected through `ReflectionProperty` on purpose:
 * handing `static fn (): float => ...` to the constructor is a PHPStan
 * level-9 argument error at the call site (the docblock says int), and the
 * whole point of this file is the RUNTIME hole the docblock cannot close.
 * The golden-vector corpus cannot carry these arms either — its scripted
 * clocks are integer by construction (`intArg` refuses a float) — so this
 * is the companion pin, per the r2 verdict's "pin it with a test that
 * drives a float clock value".
 */
#[CoversClass(TimeSync::class)]
final class TimeSyncFloatClockTest extends TestCase
{
    /**
     * A clock whose monotonic leg answers `$monoNow` after one accepted
     * sample (stored `monoMs` 0, rtt 0, offset 10), wall parked at the epoch
     * of the corpus fixtures.
     */
    private function syncWithFloatMono(int|float $monoNow): TimeSync
    {
        $wall = 1_700_000_000_000;
        $sync = new TimeSync(
            static function () use (&$wall): int {
                return $wall;
            },
            static fn (): int => 0,
        );
        $sync->addSample(0, 10, 10, 0);

        $mono = new ReflectionProperty(TimeSync::class, 'mono');
        $mono->setValue($sync, static fn () => $monoNow);

        return $sync;
    }

    /**
     * @return iterable<string, array{0: int|float, 1: int}>
     */
    public static function ageArms(): iterable
    {
        // [mono reading after the sample, expected truncated age in ms]
        yield 'fractional 100.9 truncates to 100' => [100.9, 100];
        yield 'fractional 2.5 truncates to 2' => [2.5, 2];
        yield 'fractional 61000.7 truncates to 61000' => [61000.7, 61000];
        yield 'sub-millisecond 0.5 truncates to 0' => [0.5, 0];
        yield 'int leg passes through byte-identical' => [100, 100];
        yield 'backwards float still clamps at 0' => [-3.7, 0];
    }

    #[DataProvider('ageArms')]
    public function testFloatMonoClockTruncatesToWholeMs(int|float $monoNow, int $expected): void
    {
        self::assertSame($expected, $this->syncWithFloatMono($monoNow)->getSampleAgeMs());
    }

    public function testEmptyWindowStillAnswersNull(): void
    {
        $sync = new TimeSync(static fn (): int => 1_700_000_000_000);

        $mono = new ReflectionProperty(TimeSync::class, 'mono');
        $mono->setValue($sync, static fn (): float => 12.5);

        self::assertNull($sync->getSampleAgeMs());
    }

    /**
     * The truncation is VALUE semantics, not just type hygiene: a fossil
     * reading of 60000.9 ms truncates to exactly the trained bound (<=), so
     * the clock still vouches — exactly what the pre-lift console twin
     * answered. Rounding or rejecting the float would flip this arm.
     */
    public function testFloatAgeAtTheTrainedBoundaryIsStillTrained(): void
    {
        self::assertTrue($this->syncWithFloatMono(60_000.9)->isTrained());
        self::assertFalse($this->syncWithFloatMono(60_001.9)->isTrained());
    }
}
