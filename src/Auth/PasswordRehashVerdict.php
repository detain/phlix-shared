<?php

/**
 * Password Rehash Verdict.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Auth;

/**
 * One {@see PasswordHasher::hashOrRehash()} answer as a shaped value
 * instead of a positional pair.
 *
 * The rehash-on-login composition returns two facts: the hash to
 * persist and whether it was re-minted. They shipped as
 * `array{0: string, 1: bool}` because that is the shape the server and
 * hub login seams destructured at the lift. The estate's sibling kits
 * answer the same "one composed outcome" question with a shaped DTO
 * ({@see AuthResult}, {@see \Phlix\Shared\Security\JwtTokenParts},
 * {@see \Phlix\Shared\Http\EnvelopeVerdict}), and finding
 * phlix-shared-031c names a positional pair as the drift's second
 * instance: a consumer that swaps `[$hash, $rehashed]` into
 * `[$rehashed, $hash]` still type-checks and silently persists a bool
 * into the credential column. Named properties cannot be transposed.
 *
 * This DTO is the shaped half of that cure, added ADDITIVELY:
 * {@see PasswordHasher::hashOrRehash()} keeps returning the exact pair
 * it always did (live consumers destructure it), and
 * {@see PasswordHasher::hashOrRehashVerdict()} returns this object.
 * During the BC window both are published; the pair is the doomed half
 * and retires only on the next major. {@see self::toPair()} is the
 * bridge — it reproduces the legacy positional array, which the suite
 * pins, so a call site can adopt the object without rewriting the
 * destructure.
 *
 * @see PasswordHasher::hashOrRehashVerdict() the producer.
 *
 * @package Phlix\Shared\Auth
 * @since S-shared-022 (phlix-shared-031c — shaped verdict DTO over the
 *        rehash-on-login composition; ships in the next coordinated
 *        release)
 */
final readonly class PasswordRehashVerdict
{
    /**
     * @param string $hash     the hash to persist — the stored one when
     *                         nothing changed, a canonical re-mint when
     *                         $rehashed is true
     * @param bool   $rehashed whether this call re-minted the credential
     */
    public function __construct(
        public string $hash,
        public bool $rehashed,
    ) {
    }

    /**
     * The legacy positional shape, byte-for-byte: the same two members
     * in the same order {@see PasswordHasher::hashOrRehash()} has always
     * returned them in.
     *
     * @return array{0: string, 1: bool}
     */
    public function toPair(): array
    {
        return [$this->hash, $this->rehashed];
    }
}
