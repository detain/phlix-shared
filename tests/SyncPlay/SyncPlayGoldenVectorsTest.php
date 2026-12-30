<?php

/**
 * SyncPlay Golden Vectors Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\SyncPlay;

use Phlix\Shared\SyncPlay\Framing;
use Phlix\Shared\SyncPlay\TimeSync;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the canonical SyncPlay golden-vector corpus against the estate SSOT
 * framing + time-sync math (finding console-playback-046, step
 * S-playback-038).
 *
 * The corpus at `__fixtures__/SyncPlayGoldenVectors.php` is the frozen
 * contract: every value was pinned against the shipped
 * phlix-console-client math at commit
 * `ad09d8d324063a6e56b82b7267316ac54dedc0fa` (post-S-playback-012/-013)
 * BEFORE the lift, and the lift had to preserve all of it byte-exact. It
 * carries the twin-divisor regression case (the legacy `max(1, weightSum)`
 * crush the server shipped), the SPEC §5 strict-variance vector, the
 * `Math.round` negative-tie law, the S-playback-012 trained-clock bounds,
 * the S-playback-013 monotonic-pong and wild-stamp-clamp fuzz arms
 * (1e18 / 2^62 / PHP_INT_MAX / -1e18), the framing envelope arms
 * (SRV-46 floor, deprecated-lane exemption, strict-int version law), and the
 * r2 fix-round arms that make the cure's integer domain visible to the
 * corpus: five rtt-0 samples at 1e18 whose exactly-divisible offset sum must
 * keep the variance in int arithmetic (a double mean at that magnitude has a
 * spacing of 128 ms, which flattens every difference to 0 and reports a
 * wildly-stamping clock STABLE), the §5 strict-variance arm re-run at that
 * magnitude, its mirror arm where the double mean MANUFACTURES spread, and
 * controls for the indivisible sum and for just below the 2^53 boundary.
 * Those five expectations were captured from the pre-lift console class at
 * ad09d8d, as the original vectors were — see the fixture header.
 *
 * This is the canonical runner. The console runs a byte-identical vendored
 * copy of the fixture against its delegating wrappers
 * (`phlix-console-client/tests/fixtures/SyncPlayGoldenVectors.php`), and
 * every runner pins the SAME sha256 below, so a diverged copy reddens its
 * own battery — the structural answer to the mirror-by-comment drift this
 * seat exists to end. The server and hub legs are the deferred riders
 * named in the landing: they copy the fixture verbatim and point their own
 * runners at it.
 */
#[CoversClass(Framing::class)]
#[CoversClass(TimeSync::class)]
final class SyncPlayGoldenVectorsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/__fixtures__/SyncPlayGoldenVectors.php';

    /**
     * sha256 of the frozen corpus. Editing the fixture is a queue event,
     * never a quiet edit: the pin below reddens first.
     */
    private const FIXTURE_SHA256 = '8b49461964d25066ebd12b4a1c1ceb228b131023a20999197c71328d94d522c5';

    public function testFixtureBytesMatchTheFrozenCorpus(): void
    {
        $hash = hash_file('sha256', self::FIXTURE);
        self::assertIsString($hash);

        self::assertSame(
            self::FIXTURE_SHA256,
            $hash,
            'The golden-vector corpus changed without a re-pin. The vectors are frozen data: '
            . 'a value that moves means the lift broke behavior or a repo found a genuine '
            . 'divergence — either way it goes through the queue, not through a silent edit.'
        );
    }

    public function testCorpusShapeCensusIsStable(): void
    {
        $vectors = $this->corpus();

        self::assertSame(
            ['constants', 'framing', 'timesync'],
            array_keys($vectors),
            'The corpus is exactly the three case groups every runner must interpret.'
        );
        self::assertSame(
            ['framing', 'timesync'],
            array_keys($vectors['constants']),
            'The constants group covers exactly the two lifted classes.'
        );
        self::assertCount(2, $vectors['constants']['framing']);
        self::assertCount(8, $vectors['constants']['timesync']);
        self::assertCount(24, $vectors['framing']);
        self::assertCount(34, $vectors['timesync']);

        $names = array_map(static fn (array $case): string => self::nameArg($case), $vectors['framing']);
        self::assertSame($names, array_values(array_unique($names)), 'Framing case names must be unique.');
        $names = array_map(static fn (array $case): string => self::nameArg($case), $vectors['timesync']);
        self::assertSame($names, array_values(array_unique($names)), 'TimeSync case names must be unique.');
    }

    public function testLawConstantsAreThePinnedValues(): void
    {
        $vectors = $this->corpus();

        self::assertSame($vectors['constants']['framing'], [
            'PROTOCOL_VERSION' => Framing::PROTOCOL_VERSION,
            'LEGACY_TYPE_ERROR' => Framing::LEGACY_TYPE_ERROR,
        ], 'Framing constant drift is the bug class this corpus exists to catch.');

        self::assertSame($vectors['constants']['timesync'], [
            'OFFSET_SAMPLE_COUNT' => TimeSync::OFFSET_SAMPLE_COUNT,
            'MAX_ACCEPTABLE_RTT' => TimeSync::MAX_ACCEPTABLE_RTT,
            'STABILITY_VARIANCE_THRESHOLD' => TimeSync::STABILITY_VARIANCE_THRESHOLD,
            'DRIFT_CORRECTION_FACTOR' => TimeSync::DRIFT_CORRECTION_FACTOR,
            'DRIFT_RATE_MIN' => TimeSync::DRIFT_RATE_MIN,
            'DRIFT_RATE_MAX' => TimeSync::DRIFT_RATE_MAX,
            'MAX_OFFSET_MS' => TimeSync::MAX_OFFSET_MS,
            'TRAINED_SAMPLE_MAX_AGE_MS' => TimeSync::TRAINED_SAMPLE_MAX_AGE_MS,
        ], 'TimeSync constant drift is the bug class this corpus exists to catch.');
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('framingCases')]
    public function testFramingVector(string $name, array $case): void
    {
        /** @var list<mixed> $args */
        $args = $case['args'];

        try {
            $actual = match ($case['op']) {
                'encode' => Framing::encode(self::msgArg($args[0])),
                'frame' => Framing::frame(self::strArg($args[0]), self::msgArg($args[1])),
                'decode' => Framing::decode(self::strArg($args[0])),
                'validate' => Framing::validateEnvelope(self::msgArg($args[0])),
                default => self::fail('unknown framing op in the corpus: ' . var_export($case['op'], true)),
            };

            self::assertFalse(
                array_key_exists('expectThrows', $case),
                "case '$name' must throw per the corpus but returned normally",
            );
            /** @var mixed $expect */
            $expect = $case['expect'];
            self::assertSame($expect, $actual, "case '$name'");
        } catch (\JsonException $e) {
            self::assertTrue(
                array_key_exists('expectThrows', $case),
                "case '$name' must not throw but threw JsonException('{$e->getMessage()}')",
            );
            /** @var mixed $expectThrows */
            $expectThrows = $case['expectThrows'];
            self::assertIsString($expectThrows);
            self::assertSame($expectThrows, $e->getMessage(), "case '$name' throw message");
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function framingCases(): iterable
    {
        foreach (self::load()['framing'] as $case) {
            $name = self::nameArg($case);
            yield str_replace(' ', '_', $name) => [$name, $case];
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('timesyncCases')]
    public function testTimesyncVector(string $name, array $case): void
    {
        $wall = self::intArg($case['wall']);
        $mono = self::intArg($case['mono']);
        $sync = new TimeSync(
            static function () use (&$wall): int {
                return $wall;
            },
            static function () use (&$mono): int {
                return $mono;
            },
        );

        /** @var list<array<string, mixed>> $ops */
        $ops = $case['ops'];
        foreach ($ops as $op) {
            /** @var list<mixed> $adv */
            $adv = $op['adv'];
            $wall += self::intArg($adv[0]);
            $mono += self::intArg($adv[1]);

            /** @var list<mixed> $args */
            $args = $op['args'];
            match ($op['op']) {
                'sample' => $sync->addSample(
                    self::intArg($args[0]),
                    self::intArg($args[1]),
                    self::intArg($args[2]),
                    self::intArg($args[3]),
                ),
                'ping' => $sync->stampPing(),
                'pong' => $sync->processPong(self::intArg($args[0]), self::intArg($args[1])),
                'advance' => null,
                'reset' => $sync->reset(),
                default => self::fail('unknown timesync op in the corpus: ' . var_export($op['op'], true)),
            };
        }

        /** @var array<string, mixed> $e */
        $e = $case['expect'];
        $context = "case '$name'";

        if (array_key_exists('offset', $e)) {
            self::assertSame(self::intArg($e['offset']), $sync->getOffset(), "$context offset");
        }
        if (array_key_exists('latency', $e)) {
            self::assertSame(self::intArg($e['latency']), $sync->getLatency(), "$context latency");
        }
        if (array_key_exists('stable', $e)) {
            self::assertSame(self::boolArg($e['stable']), $sync->isStable(), "$context stable");
        }
        if (array_key_exists('count', $e)) {
            self::assertSame(self::intArg($e['count']), $sync->getSampleCount(), "$context count");
        }
        if (array_key_exists('drift', $e)) {
            self::assertEqualsWithDelta(self::floatArg($e['drift']), $sync->getDriftRate(), 1e-9, "$context drift");
        }
        if (array_key_exists('trained', $e)) {
            self::assertSame(self::boolArg($e['trained']), $sync->isTrained(), "$context trained");
        }
        if (array_key_exists('syncTime', $e)) {
            self::assertSame(self::intArg($e['syncTime']), $sync->getSynchronizedTime(), "$context syncTime");
        }

        /** @var list<array<int, int>> $probes */
        $probes = $e['adjusted'] ?? [];
        foreach ($probes as $probe) {
            self::assertSame(
                $probe[3],
                $sync->getAdjustedPosition($probe[0], $probe[1], $probe[2]),
                "$context adjusted({$probe[0]},{$probe[1]},{$probe[2]})",
            );
        }

        /** @var list<array<int, int>> $probes */
        $probes = $e['appliedDrift'] ?? [];
        foreach ($probes as $probe) {
            self::assertSame(
                $probe[2],
                $sync->applyDriftCorrection($probe[0], $probe[1]),
                "$context appliedDrift({$probe[0]},{$probe[1]})",
            );
        }

        // Purity law (finding phlix-console-once-040): the projection must
        // mutate NOTHING — re-assert the offset after the probes ran.
        if (array_key_exists('offset', $e) && $probes !== []) {
            self::assertSame(self::intArg($e['offset']), $sync->getOffset(), "$context offset survives applyDriftCorrection");
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function timesyncCases(): iterable
    {
        foreach (self::load()['timesync'] as $case) {
            $name = self::nameArg($case);
            yield str_replace(' ', '_', $name) => [$name, $case];
        }
    }

    /**
     * @return array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>}
     */
    private function corpus(): array
    {
        return self::load();
    }

    /**
     * @return array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>}
     */
    private static function load(): array
    {
        /** @var array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>} $vectors */
        $vectors = require self::FIXTURE;

        return $vectors;
    }

    /**
     * @param array<string, mixed> $case
     */
    private static function nameArg(array $case): string
    {
        $name = $case['name'];
        self::assertIsString($name);

        return $name;
    }

    /**
     * @return array<string, mixed>
     */
    private static function msgArg(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function strArg(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function intArg(mixed $value): int
    {
        self::assertIsInt($value);

        return $value;
    }

    private static function boolArg(mixed $value): bool
    {
        self::assertIsBool($value);

        return $value;
    }

    private static function floatArg(mixed $value): float
    {
        if (is_int($value)) {
            return (float) $value;
        }
        self::assertIsFloat($value);

        return $value;
    }
}
