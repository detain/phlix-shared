<?php

/**
 * Envelope Verdict.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Http;

/**
 * One {@see Envelope::classify()} answer as a shaped value instead of a
 * raw string-keyed array.
 *
 * The envelope kernel's parse law has always produced three facts —
 * which category the body is, which server-supplied message the
 * category nominates, and which payload to carry forward. They shipped
 * as `array{kind, message, payload}` because that is what the console
 * `decode()` seam needed at the lift. The estate's sibling kits answer
 * the same "one classified outcome" question with a shaped DTO
 * ({@see \Phlix\Shared\Database\MysqlRetryVerdict},
 * {@see \Phlix\Shared\Auth\AuthResult},
 * {@see \Phlix\Shared\Security\JwtTokenParts}), and finding
 * phlix-shared-031c names that drift: a raw array lets a consumer typo
 * `$v['kindd']` into null and miss the branch, while a property read
 * fails at analysis time.
 *
 * This DTO is the shaped half of that cure, added ADDITIVELY:
 * {@see Envelope::classify()} keeps returning the exact array it always
 * did (the console consumer is LIVE on that shape and the estate
 * byte-check law forbids moving a wire-visible decision), and
 * {@see Envelope::classifyVerdict()} returns this object. During the BC
 * window both are published; the array is the doomed half of the pair
 * and retires only on the next major, after the console flip is proven
 * against the shaped verb. {@see self::toArray()} is the bridge — it
 * reproduces the legacy array key-for-key and key-order-for-key-order,
 * which the suite pins, so a consumer can adopt the object without
 * rewriting the code that reads the array.
 *
 * The kind vocabulary is unchanged: {@see Envelope::KIND_UNWRAP},
 * {@see Envelope::KIND_BARE}, {@see Envelope::KIND_ERROR} and
 * {@see Envelope::KIND_INVALID_DATA} stay the members, and they stay
 * internal PHP parse vocabulary — never wire bytes (the estate "no new
 * wire codes" law).
 *
 * @see Envelope::classifyVerdict() the producer.
 *
 * @package Phlix\Shared\Http
 * @since S-shared-022 (phlix-shared-031c — shaped verdict DTO over the
 *        envelope classification kernel; ships in the next coordinated
 *        release)
 */
final readonly class EnvelopeVerdict
{
    /**
     * @param Envelope::KIND_*         $kind    the category the envelope law picked
     * @param string|null              $message the RAW server-supplied string the
     *                                          category nominates, or null when the
     *                                          caller's own fallback copy applies
     * @param array<array-key, mixed>  $payload the `data` member for UNWRAP, the
     *                                          whole decoded body otherwise
     */
    public function __construct(
        public string $kind,
        public ?string $message,
        public array $payload,
    ) {
    }

    /**
     * Is this body the success envelope's unwrapped `data` payload?
     */
    public function isUnwrap(): bool
    {
        return $this->kind === Envelope::KIND_UNWRAP;
    }

    /**
     * Is this body read as an error by the envelope law?
     */
    public function isError(): bool
    {
        return $this->kind === Envelope::KIND_ERROR;
    }

    /**
     * Is this body a bare (non-success-envelope) shape?
     */
    public function isBare(): bool
    {
        return $this->kind === Envelope::KIND_BARE;
    }

    /**
     * Did the server break its contract (`success:true` with a non-array
     * `data`)? This is the fail-closed arm console-api-012 named.
     */
    public function isInvalidData(): bool
    {
        return $this->kind === Envelope::KIND_INVALID_DATA;
    }

    /**
     * The legacy array shape, byte-for-byte: same three keys in the same
     * order {@see Envelope::classify()} has always returned them in.
     *
     * @return array{kind: Envelope::KIND_*, message: string|null, payload: array<array-key, mixed>}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'message' => $this->message,
            'payload' => $this->payload,
        ];
    }
}
