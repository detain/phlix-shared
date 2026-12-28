<?php

declare(strict_types=1);

namespace Phlix\Shared\Support;

use InvalidArgumentException;

/**
 * Reconnect Backoff Math - Stepped and Jittered Curves
 *
 * The arithmetic of "wait longer after each failure", shared; the SCHEDULES
 * stay per-role (DESIGN M-15, `C-08`): the server's relay tunnel jitters a
 * 5 -> 300 s exponential, the hub's federation ladder steps a deterministic
 * 5 -> 60 s doubling and parks at the cap across a disabled window - the
 * timer arm/cancel glue is Workerman-side and stays in the repos
 * (`F-10`). What must not drift is the MATH: two hand-copied formulas that
 * disagree are how "thundering herd without jitter can't be reasoned
 * cross-side" stays unfixed, and every new worker now has one law to copy.
 *
 * Both curves are pure arithmetic over ints/floats with an injectable
 * `rng` seam on the jittered arm, which makes the spread bounds testable
 * without a clock or a random draw.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 * @package   Phlix\Shared\Support
 * @since     0.56.0
 */
final class Backoff
{
    /**
     * The deterministic doubling curve: `min(base * factor^attempt, cap)`.
     *
     * This is the hub federation ladder's math (base 5, factor 2, cap 60;
     * `reconnectDelaySeconds = min($delay * 2, CAP)` expressed per-attempt),
     * kept free of the park-at-cap STATE, which belongs to the caller's
     * gate logic.
     *
     * A negative attempt reads as 0 (the first retry); the cap always
     * wins over a base that already exceeds it.
     */
    public static function stepped(int $attempt, int $base, int $cap, int $factor = 2): int
    {
        if ($attempt < 0) {
            $attempt = 0;
        }

        if ($attempt > 62) {
            return $cap;
        }

        $power = $factor ** $attempt;

        // A float power means the doubling passed the integer range; such
        // growth dwarfs any legal cap, so clamp straight to the cap and keep
        // the multiply below provably int (psalm strict binary operands).
        if (!is_int($power)) {
            return $cap;
        }

        return min($base * $power, $cap);
    }

    /**
     * The server relay-consumer curve: the stepped exponential (factor 2)
     * scaled by a `1 +/- jitterRatio` multiplier - the exact live math of
     * `RelayConsumer::scheduleReconnect()`
     * (`$exponential * (1 + $jitter * ((mt_rand() / mt_getrandmax()) * 2 - 1))`),
     * lifted with the random draw behind an injectable seam.
     *
     * The CAP is a ceiling on the ANSWER, not only on the exponential: the
     * post-jitter product is clamped back with `min(..., $cap)`, so the high
     * edge of a capped attempt answers the cap instead of
     * `cap * (1 + jitterRatio)` (shared-049). This reshapes the top of the
     * retry-storm distribution — a schedule-shape change, disclosed at tag.
     *
     * MT-seed law across forks (shared-075): the default draw is
     * `mt_rand() / mt_getrandmax()`, and a forked child inherits the
     * PARENT'S MT SEED — children that fail on the same attempt therefore
     * draw the SAME jitter unit and their retry storms stay correlated (the
     * thundering-herd residue the SHARED-HANDLE law already reasons about
     * for curl). Production consumers that fork workers and want
     * independent jitter should pass an `$rng` built on the OS CSPRNG,
     * which carries no inherited state:
     * `static fn (): float => random_int(0, PHP_INT_MAX) / PHP_INT_MAX`.
     * The default stays `mt_rand()` for behavior compatibility; the
     * fork-correlation is now a documented law rather than a surprise.
     *
     * @param callable():float|null $rng Returns a unit reading in [0, 1];
     *                                   null uses `mt_rand() / mt_getrandmax()`
     *                                   (see the fork-seed law above).
     *                                   0 pins the low edge of the spread,
     *                                   1 the high edge, 0.5 the un-jittered
     *                                   center.
     *
     * @throws InvalidArgumentException when $jitterRatio lies outside
     *                                   [0, 1]. This class is static-only
     *                                   (private constructor), so the
     *                                   seat's "ctor rejects the ratio" law
     *                                   lands at this entry seam.
     */
    public static function jittered(
        int $attempt,
        int $base,
        int $cap,
        float $jitterRatio = 0.3,
        ?callable $rng = null,
    ): int {
        // Fail loud before the draw: a ratio outside [0, 1] is not a wider
        // spread but nonsense arithmetic — 5.0 multiplied a capped 60 s up
        // into 360, -2.0 manufactured a -60 s "wait" (the absurd-ratio arm of
        // shared-049). Refuse both at the entry seam.
        if ($jitterRatio < 0.0 || $jitterRatio > 1.0) {
            throw new InvalidArgumentException(sprintf(
                'Backoff::jittered() requires a jitterRatio within [0, 1]; got %s.',
                (string) $jitterRatio
            ));
        }

        // The rng seam can land on exact int (PHP's `/` yields int when
        // int/int divides evenly), so read it explicitly as the float the
        // jitter math below always meant.
        $unit = (float) ($rng === null ? mt_rand() / mt_getrandmax() : $rng());
        $exponential = self::stepped($attempt, $base, $cap);
        $multiplier = 1.0 + $jitterRatio * ((2.0 * $unit) - 1.0);

        // Clamp after the multiplier: the cap wins over the jittered answer
        // too, so no draw can push a reconnect past the ceiling it documents.
        return min((int) round((float) $exponential * $multiplier), $cap);
    }

    /**
     * The delay-from-state sibling of {@see self::stepped()}: the next
     * step of a backoff whose state is the CURRENT DELAY rather than an
     * attempt index — `min($current * $factor, $cap)`, parking at the
     * cap. Minted for the federation reconnect lane the hub holds as
     * hub-local state (`FederationPeerManager`: `min($delay * 2, CAP)`
     * over the byte-pinned park-at-cap ladder [5, 10, 20, 40, 60, 60]),
     * so that shape finally has a kernel home; the attempt-indexed
     * forms stay untouched.
     *
     * Degenerate state reads as no-wait, mirroring `stepped()`'s
     * `attempt < 0 → 0` convention: a non-positive current delay, a
     * non-positive factor, or a non-positive cap all yield 0 — the
     * curve never manufactures a wait from a state that carries none.
     * Overflow saturates to the cap by comparison (the widened float
     * product simply exceeds it), never to a negative.
     *
     * @param int $current the delay the state machine currently holds, in seconds
     * @param int $factor the step multiplier (the hub ladder uses 2)
     * @param int $cap the park ceiling, in seconds
     */
    public static function nextStepped(int $current, int $factor, int $cap): int
    {
        if ($current <= 0 || $factor <= 0 || $cap <= 0) {
            return 0;
        }

        return min($current * $factor, $cap);
    }

    private function __construct()
    {
    }
}
