<?php

/**
 * verify-syncplay-golden-vectors.php — reproduce the SyncPlay lift's parity claim.
 *
 * ## The claim this file exists to keep honest (finding console-playback-046,
 * ## step S-playback-038, r2 fix round)
 *
 * `tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php` is frozen data whose
 * entire authority is that its values were CAPTURED FROM THE PRE-LIFT
 * phlix-console-client math at commit
 * `ad09d8d324063a6e56b82b7267316ac54dedc0fa` — not written by reading the new
 * shared class. That is a claim about history, and until this file the only
 * evidence for it was a throwaway harness in a run's scratch directory, which
 * outlived nothing. The r2 verdict found exactly the hole an uncheckable pin
 * leaves: the analyzer cure `58d2a40` moved the stability variance into the
 * double domain and flipped `isStable()` at 1e18 magnitudes, the corpus scored
 * 135/135 green anyway because no case combined a >2^53 magnitude with a
 * `stable` expectation, and "corpus re-green" was being cited as the proof of
 * value-identity. A pin nobody can re-derive is an article of faith (the same
 * posture `scripts/harvest-migration-corpus.php` was written against, for the
 * same reason).
 *
 * ## What it does
 *
 *  1. Locates the console checkout the way the harvest script does: an
 *     explicit `PHLIX_CONSOLE_REPO` pointer, else a sibling of this package,
 *     else it FAILS LOUD. There is no mode that grades the SSOT against itself.
 *  2. Extracts the PRE-LIFT `Framing` + `TimeSync` sources out of that repo's
 *     git object store at {@see PRELIFT_COMMIT} (`git show`), rewrites the one
 *     namespace line, and loads them from a temp directory. Nothing in the
 *     estate is modified; the temp tree is removed on exit.
 *  3. Replays every corpus group (constants, framing, timesync — including the
 *     scripted-clock op driver) against BOTH the pre-lift reference and this
 *     package's `Phlix\Shared\SyncPlay\*`, then reports three numbers: checks,
 *     expectations the pre-lift reference REFUSES (the pin is wrong), and
 *     outputs where shared and pre-lift DIVERGE (the lift broke behavior).
 *     Either non-zero and the exit is 1.
 *  4. `--sweep=N` adds the r2 acceptance measurement: N randomized
 *     five-sample windows whose offsets sum to an exactly-divisible total,
 *     across magnitude bands from 1e13 past 2^53 and into 1e18, compared field
 *     by field between the pre-lift reference and shared. The integer/double
 *     domain split in `computeIsStable()` is what makes this 0; the casts
 *     `58d2a40` added measured 6,278 divergences per 1,000,000 windows, every
 *     one of them in `isStable()`.
 *
 * ## Usage
 *
 *     php scripts/verify-syncplay-golden-vectors.php
 *     php scripts/verify-syncplay-golden-vectors.php --sweep=1000000
 *     php scripts/verify-syncplay-golden-vectors.php --live
 *
 * `--live` swaps the reference for the console's CURRENT autoloader instead of
 * its pinned pre-lift blobs — the delegation-preservation proof the console
 * rider runs against after the wrapper flip, when the pre-lift blobs and the
 * wrappers are the same code by a different name.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

use Phlix\Shared\SyncPlay\Framing as SharedFraming;
use Phlix\Shared\SyncPlay\TimeSync as SharedTimeSync;

/** The console commit the corpus was captured against — the pre-lift tip. */
const PRELIFT_COMMIT = 'ad09d8d324063a6e56b82b7267316ac54dedc0fa';

/**
 * Where the pre-lift sources live inside the console repo.
 *
 * @var array<string, string>
 */
const PRELIFT_PATHS = [
    'Framing' => 'src/Api/SyncPlay/Framing.php',
    'TimeSync' => 'src/Api/SyncPlay/TimeSync.php',
];

/** Namespace the extracted pre-lift copies are re-homed into. */
const PRELIFT_NS = 'PxPreLift';

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$opts = getopt('', ['sweep::', 'live', 'help']);
if (array_key_exists('help', $opts)) {
    fwrite(STDOUT, "usage: php scripts/verify-syncplay-golden-vectors.php [--sweep=N] [--live]\n");
    exit(0);
}
$sweep = (int) ($opts['sweep'] ?? 0);
$live = array_key_exists('live', $opts);

/** @var array{constants: array{framing: array<string, mixed>, timesync: array<string, mixed>}, framing: list<array<string, mixed>>, timesync: list<array<string, mixed>>} $vectors */
$vectors = require $root . '/tests/SyncPlay/__fixtures__/SyncPlayGoldenVectors.php';

$scratch = $live ? null : tempnam(sys_get_temp_dir(), 'pxsyncplay');
if (!$live) {
    if ($scratch === false) {
        fwrite(STDERR, "verify-syncplay-golden-vectors: cannot allocate a scratch path\n");
        exit(1);
    }
    unlink($scratch);
    $scratch = $scratch . '.d';
    if (!mkdir($scratch, 0700, true)) {
        fwrite(STDERR, "verify-syncplay-golden-vectors: cannot create $scratch\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($scratch): void {
        foreach (glob($scratch . '/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($scratch);
    });
}

$console = resolveConsoleRepo();
if ($live) {
    $autoload = $console . '/vendor/autoload.php';
    if (!is_readable($autoload)) {
        fwrite(STDERR, "verify-syncplay-golden-vectors: --live needs $autoload\n");
        exit(1);
    }
    require $autoload;
    $refFraming = 'Phlix\Console\Api\SyncPlay\Framing';
    $refTimeSync = 'Phlix\Console\Api\SyncPlay\TimeSync';
    $reference = 'console LIVE checkout at ' . shortHead($console);
} else {
    foreach (PRELIFT_PATHS as $class => $path) {
        $source = gitShow($console, PRELIFT_COMMIT . ':' . $path);
        $rewritten = preg_replace(
            '/^namespace\s+Phlix\\\\Console\\\\Api\\\\SyncPlay;/m',
            'namespace ' . PRELIFT_NS . ';',
            $source,
        );
        if (!is_string($rewritten) || !str_contains($rewritten, 'namespace ' . PRELIFT_NS . ';')) {
            fwrite(STDERR, "verify-syncplay-golden-vectors: could not re-home $path into " . PRELIFT_NS . "\n");
            exit(1);
        }
        if (file_put_contents($scratch . '/' . $class . '.php', $rewritten) === false) {
            fwrite(STDERR, "verify-syncplay-golden-vectors: could not write the scratch copy of $path\n");
            exit(1);
        }
        require $scratch . '/' . $class . '.php';
    }
    $refFraming = PRELIFT_NS . '\\Framing';
    $refTimeSync = PRELIFT_NS . '\\TimeSync';
    $reference = 'console ' . PRELIFT_COMMIT . ' (pre-lift blobs from ' . $console . ')';
}

fwrite(STDOUT, "reference: $reference\n");
fwrite(STDOUT, "subject:   Phlix\\Shared\\SyncPlay\\{Framing, TimeSync}\n\n");

$checks = 0;
$refFails = 0;
$divergences = 0;

// ---- constants ----
foreach ([['framing', $refFraming, SharedFraming::class], ['timesync', $refTimeSync, SharedTimeSync::class]] as [$group, $refClass, $subClass]) {
    foreach ($vectors['constants'][$group] as $name => $want) {
        $refVal = (new ReflectionClass($refClass))->getConstant($name);
        $subVal = (new ReflectionClass($subClass))->getConstant($name);
        $checks++;
        if ($refVal !== $want) {
            $refFails++;
            fwrite(STDOUT, "FAIL  pin: $group::$name expected " . var_export($want, true) . ", the reference answers " . var_export($refVal, true) . "\n");
        }
        if ($refVal !== $subVal) {
            $divergences++;
            fwrite(STDOUT, "DIVERGE $group::$name reference=" . var_export($refVal, true) . ' shared=' . var_export($subVal, true) . "\n");
        }
    }
}

// ---- framing ----
foreach ($vectors['framing'] as $case) {
    $ref = framingOutcome($refFraming, $case);
    $sub = framingOutcome(SharedFraming::class, $case);
    $checks++;
    if ($ref !== outcomeExpectation($case)) {
        $refFails++;
        fwrite(STDOUT, "FAIL  pin: framing '{$case['name']}' — the reference answers $ref\n");
    }
    if ($ref !== $sub) {
        $divergences++;
        fwrite(STDOUT, "DIVERGE framing '{$case['name']}' reference=$ref shared=$sub\n");
    }
}

// ---- timesync ----
foreach ($vectors['timesync'] as $case) {
    $ref = timesyncOutcome($refTimeSync, $case);
    $sub = timesyncOutcome(SharedTimeSync::class, $case);
    foreach ($case['expect'] as $key => $want) {
        $checks++;
        $got = $ref[$key] ?? null;
        /** Probe lists carry the expected answer as their trailing element. */
        $want = match ($key) {
            'adjusted' => array_map(static fn (array $p): int => (int) $p[3], $want),
            'appliedDrift' => array_map(static fn (array $p): int => (int) $p[2], $want),
            default => $want,
        };
        if ($key === 'drift') {
            $bad = !is_float($got) && !is_int($got) || abs((float) $got - (float) $want) >= 1e-9;
        } else {
            $bad = $got !== $want;
        }
        if ($bad) {
            $refFails++;
            fwrite(STDOUT, "FAIL  pin: timesync '{$case['name']}' $key expected " . var_export($want, true)
                . ', the reference answers ' . var_export($got, true) . "\n");
        }
        if (($sub[$key] ?? null) !== $got && !($key === 'drift' && isset($sub[$key]) && abs((float) $sub[$key] - (float) $got) < 1e-9)) {
            $divergences++;
            fwrite(STDOUT, "DIVERGE timesync '{$case['name']}' $key reference=" . var_export($got, true)
                . ' shared=' . var_export($sub[$key] ?? null, true) . "\n");
        }
    }
}

fwrite(STDOUT, "\ncorpus: checks=$checks pin-failures=$refFails divergences=$divergences\n");

if ($sweep > 0) {
    $sweepResult = varianceSweep($refTimeSync, SharedTimeSync::class, $sweep);
    fwrite(STDOUT, sprintf(
        "sweep:  windows=%d divergences=%d (fields: %s)\n",
        $sweepResult['windows'],
        $sweepResult['divergences'],
        $sweepResult['fields'] === []
            ? 'none'
            : implode(', ', array_map(
                static fn (string $f, int $n): string => "$f=$n",
                array_keys($sweepResult['fields']),
                array_values($sweepResult['fields']),
            )),
    ));
    foreach ($sweepResult['examples'] as $example) {
        fwrite(STDOUT, "  eg $example\n");
    }
    $divergences += $sweepResult['divergences'];
}

if ($refFails > 0 || $divergences > 0) {
    fwrite(STDERR, "\nverify-syncplay-golden-vectors: FAILED (pin-failures=$refFails divergences=$divergences)\n");
    exit(1);
}

fwrite(STDOUT, "\nverify-syncplay-golden-vectors: OK — the corpus is the pre-lift console math's own answers and shared reproduces every one.\n");
exit(0);

// ---------------------------------------------------------------------------

/** @return class-string */
function resolveConsoleRepo(): string
{
    $env = getenv('PHLIX_CONSOLE_REPO');
    $candidates = [];
    if (is_string($env) && $env !== '') {
        $candidates[] = $env;
    }
    $candidates[] = dirname(__DIR__, 2) . '/phlix-console-client';

    foreach ($candidates as $dir) {
        if (is_dir($dir . '/.git') || is_file($dir . '/.git')) {
            return $dir;
        }
    }

    fwrite(STDERR, "verify-syncplay-golden-vectors: no phlix-console-client checkout found (tried "
        . 'PHLIX_CONSOLE_REPO and the sibling of this package). The parity claim is not'
        . " checkable without it — refusing to grade the SSOT against itself.\n");
    exit(1);
}

function gitShow(string $repo, string $spec): string
{
    $cmd = sprintf('git -C %s show %s 2>/dev/null', escapeshellarg($repo), escapeshellarg($spec));
    $out = shell_exec($cmd);
    if (!is_string($out) || $out === '') {
        fwrite(STDERR, "verify-syncplay-golden-vectors: `git show $spec` in $repo returned nothing"
            . " — the pin commit " . PRELIFT_COMMIT . " must be reachable in that checkout.\n");
        exit(1);
    }

    return $out;
}

function shortHead(string $repo): string
{
    $out = shell_exec(sprintf('git -C %s rev-parse --short HEAD 2>/dev/null', escapeshellarg($repo)));

    return is_string($out) ? trim($out) : 'unknown';
}

/**
 * @param class-string                       $class
 * @param array<string, mixed>               $case
 * @return array<string, mixed>|string       the value map, or 'THROW:<message>'
 */
function framingOutcome(string $class, array $case): array|string
{
    /** @var list<mixed> $args */
    $args = $case['args'];
    try {
        /** @var mixed $actual */
        $actual = match ($case['op']) {
            'encode' => $class::encode($args[0]),
            'frame' => $class::frame($args[0], $args[1]),
            'decode' => $class::decode($args[0]),
            'validate' => $class::validateEnvelope($args[0]),
            default => throw new RuntimeException('unknown framing op ' . var_export($case['op'], true)),
        };

        return ['value' => $actual];
    } catch (\JsonException $e) {
        return 'THROW:' . $e->getMessage();
    }
}

/**
 * The corpus's own expectation, in the same shape framingOutcome returns.
 *
 * @param array<string, mixed> $case
 *
 * @return array<string, mixed>|string
 */
function outcomeExpectation(array $case): array|string
{
    if (array_key_exists('expectThrows', $case)) {
        return 'THROW:' . (string) $case['expectThrows'];
    }

    return ['value' => $case['expect']];
}

/**
 * Drive one timesync case: scripted wall/mono clocks through the op list, then
 * read every key the case pins off the estimator's public API.
 *
 * @param class-string<SharedTimeSync> $class
 * @param array<string, mixed>         $case
 *
 * @return array<string, mixed>
 */
function timesyncOutcome(string $class, array $case): array
{
    $wall = (int) $case['wall'];
    $mono = (int) $case['mono'];
    $sync = new $class(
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
        $wall += (int) $adv[0];
        $mono += (int) $adv[1];
        /** @var list<mixed> $args */
        $args = $op['args'];
        match ($op['op']) {
            'sample' => $sync->addSample((int) $args[0], (int) $args[1], (int) $args[2], (int) $args[3]),
            'ping' => $sync->stampPing(),
            'pong' => $sync->processPong((int) $args[0], (int) $args[1]),
            'advance' => null,
            'reset' => $sync->reset(),
            default => throw new RuntimeException('unknown timesync op ' . var_export($op['op'], true)),
        };
    }

    $out = [];
    /** @var array<string, mixed> $expect */
    $expect = $case['expect'];
    foreach (array_keys($expect) as $key) {
        $out[$key] = match ($key) {
            'offset' => $sync->getOffset(),
            'latency' => $sync->getLatency(),
            'stable' => $sync->isStable(),
            'count' => $sync->getSampleCount(),
            'drift' => $sync->getDriftRate(),
            'trained' => $sync->isTrained(),
            'syncTime' => $sync->getSynchronizedTime(),
            'adjusted' => array_map(
                static fn (array $p): int => $sync->getAdjustedPosition((int) $p[0], (int) $p[1], (int) $p[2]),
                /** @var list<array<int, int>> $expect['adjusted'] */
                $expect['adjusted'],
            ),
            'appliedDrift' => array_map(
                static fn (array $p): int => $sync->applyDriftCorrection((int) $p[0], (int) $p[1]),
                /** @var list<array<int, int>> $expect['appliedDrift'] */
                $expect['appliedDrift'],
            ),
            default => throw new RuntimeException('unknown expectation key ' . $key),
        };
    }

    return $out;
}

/**
 * The r2 acceptance measurement: exactly-divisible five-sample windows at
 * large magnitudes, pre-lift reference vs shared, field by field.
 *
 * @param class-string<SharedTimeSync> $refClass
 * @param class-string<SharedTimeSync> $subClass
 *
 * @return array{windows: int, divergences: int, fields: array<string, int>, examples: list<string>}
 */
function varianceSweep(string $refClass, string $subClass, int $cases): array
{
    mt_srand(20261229);
    $bands = [1e13, 1e14, 1e15, 1e16, 1e17, 1e18, 2.0 ** 53, 2.0 ** 60];
    $cap = intdiv(PHP_INT_MAX, 6);
    $windows = 0;
    $divergences = 0;
    $fields = [];
    $examples = [];

    for ($i = 0; $i < $cases; $i++) {
        $band = min($bands[mt_rand(0, count($bands) - 1)], (float) $cap);
        $sign = mt_rand(0, 1) === 0 ? 1 : -1;
        $base = (int) ($sign * (mt_rand(0, 1000000) / 1000000.0) * $band);
        $step = mt_rand(1, 200);

        if ($i % 3 === 0) {
            // Arithmetic window B, B+s, ..., B+4s: sum = 5B + 10s, always divisible.
            $offsets = [];
            for ($k = 0; $k < 5; $k++) {
                $offsets[] = $base + $k * $step;
            }
        } else {
            $offsets = [];
            $sum = 0;
            for ($k = 0; $k < 5; $k++) {
                $offsets[] = $base + mt_rand(-$step * 10, $step * 10);
            }
            foreach ($offsets as $o) {
                $sum += $o;
            }
            $offsets[4] -= ((($sum % 5) + 5) % 5);
        }

        $bad = false;
        foreach ($offsets as $o) {
            if (!is_int($o) || abs($o) > $cap) {
                $bad = true;
                break;
            }
        }
        if ($bad) {
            continue;
        }

        $ref = sweepOutcome($refClass, $offsets);
        $sub = sweepOutcome($subClass, $offsets);
        $windows++;

        foreach ($ref as $field => $value) {
            if ($value === $sub[$field]) {
                continue;
            }
            $divergences++;
            $fields[$field] = ($fields[$field] ?? 0) + 1;
            if (count($examples) < 8) {
                $examples[] = sprintf(
                    'base=%d step=%d field=%s reference=%s shared=%s',
                    $base,
                    $step,
                    $field,
                    var_export($value, true),
                    var_export($sub[$field], true),
                );
            }
        }
    }

    return ['windows' => $windows, 'divergences' => $divergences, 'fields' => $fields, 'examples' => $examples];
}

/**
 * Drive a five-sample rtt-0 window and read the estimator's outputs.
 *
 * @param class-string<SharedTimeSync> $class
 * @param list<int>                    $offsets
 *
 * @return array<string, mixed>
 */
function sweepOutcome(string $class, array $offsets): array
{
    $wall = 1_700_000_000_000;
    $clock = static function () use (&$wall): int {
        return $wall;
    };
    $sync = new $class($clock, $clock);
    foreach ($offsets as $offset) {
        // t1 = t4 = 0 (rtt 0 is admitted by design), t2 = t3 = the offset.
        $sync->addSample(0, $offset, $offset, 0);
    }

    return [
        'offset' => $sync->getOffset(),
        'latency' => $sync->getLatency(),
        'stable' => $sync->isStable(),
        'count' => $sync->getSampleCount(),
        'drift' => $sync->getDriftRate(),
        'trained' => $sync->isTrained(),
        'age' => $sync->getSampleAgeMs(),
        'syncTime' => $sync->getSynchronizedTime(),
    ];
}
