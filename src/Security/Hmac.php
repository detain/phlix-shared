<?php

/**
 * Hmac.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Security;

use InvalidArgumentException;

/**
 * HMAC-SHA256 signature computation and verification helper.
 *
 * Timing-safe `sha256:<hex>` (colon-hex) keyed-HMAC seam. Honest consumer
 * status: phlix-server webhooks import this class today — the legacy
 * `sha256=<hex>` header arms route through `compute()`/`verify()` with
 * `SEPARATOR_EQUALS` (`WebhookEvent::getSignature()` signs,
 * `WebhookEvent::verify()` accepts the legacy arm). Not yet migrated: the
 * timestamped V2 (`t=<unix>,v1=<hex>`) sign/verify pair, which still calls
 * raw `hash_hmac()`, and plugin-manifest checking, which is a
 * trusted-digest allowlist, not a keyed HMAC verification. The class
 * remains the single-source, timing-safe implementation of the
 * `sha256:<hex>` convention for future keyed consumers (relay token signing
 * is the canonical candidate). The exposed surface is `compute()` and
 * `verify()` — there is no `sign()` method.
 *
 * Single contract: {@see self::verify()} is the canonical entry point and
 * {@see self::verifySha256Hex()} is a deprecated alias delegating to it
 * verbatim — one comparison, no duplicated logic that could diverge.
 *
 * Envelope separator (v0.56.0). The class documented exactly one envelope,
 * `sha256:<hex>`, while the estate carries a second, wire-frozen sibling:
 * the webhook legacy header `sha256=<hex>`, which receivers gate on
 * literally. The separator is a trailing parameter defaulting to the
 * historical colon, so every existing call shape stays byte-true to the
 * documented `sha256:` contract above. The equals arm lets the webhook
 * signer/verifier adoption in phlix-server (`src/Webhooks/WebhookEvent.php`,
 * red-first byte-pinned against recorded `sha256=` fixtures there) reuse
 * this one audited primitive instead of hand-rolling the envelope — the
 * "false-SSOT with zero importers is itself the defect" debt, paid forward.
 * Both public entry points additionally enforce that the separator is one
 * of the two constants: a computed separator could in principle collide
 * across arms, and two constants exist to be enforced. The guard is a true
 * throw (`InvalidArgumentException`), not an `assert()` — shared-063
 * (FUZZ-007) convicted the old form: an `assert()` is compiled out under
 * `zend.assertions=0`/`-1`, the production default, so the check silently
 * vanished exactly where it mattered. Valid calls never reach the throw, so
 * the wire behavior of the frozen envelopes is unchanged in either mode.
 *
 * Argument order (known wart). `compute()` takes the secret second
 * (`compute(payload, secret, separator)`) while `verify()` takes it third,
 * behind the signature (`verify(payload, signature, secret, separator)`);
 * the phlix-server wrapper leads with the secret outright
 * (`WebhookEvent::verify()`), a third shape again. The flip is frozen by BC
 * law, so it is documented terrain, not a rename: a named `sign()`/`match()`
 * re-pair was weighed and declined — named arguments (`secret:` and
 * friends) neutralize the wart at every call site without widening the
 * surface this class exposes.
 *
 * @package Phlix\Shared\Security
 * @since 0.10.0
 */
final class Hmac
{
    /** Colon envelope — the original documented convention (`sha256:<hex>`). */
    public const string SEPARATOR_COLON = ':';

    /** Equals envelope — the webhook legacy wire literal (`sha256=<hex>`). */
    public const string SEPARATOR_EQUALS = '=';

    /**
     * Prevent instantiation — this class is a static utility only.
     */
    private function __construct()
    {
    }

    /**
     * Separator membership law: exactly the two wire-frozen envelope
     * constants, never a computed string (one could collide across arms).
     *
     * A true throw called at each public boundary — promoted from
     * `assert()` (shared-063 / FUZZ-007), which the production default
     * `zend.assertions=0`/`-1` compiled away entirely. Every live call
     * site in the estate already hands over a constant or the default, so
     * no valid wire behavior moves; a foreign separator is now refused in
     * every mode instead of only in development.
     *
     * @param string $separator The separator handed to a public entry point.
     *
     * @throws InvalidArgumentException In every mode, when the separator is
     *                                  foreign to the two constants.
     */
    private static function assertFrozenSeparator(string $separator): void
    {
        if (!in_array($separator, [self::SEPARATOR_COLON, self::SEPARATOR_EQUALS], true)) {
            throw new InvalidArgumentException(
                'Hmac $separator must be Hmac::SEPARATOR_COLON or Hmac::SEPARATOR_EQUALS (the two frozen envelopes).'
            );
        }
    }

    /**
     * Verify an HMAC-SHA256 signature against a payload.
     *
     * The canonical contract of this class: compares the provided signature
     * with a computed HMAC-SHA256 over the payload using one timing-safe
     * `hash_equals` over the full prefixed string. A wrong prefix or
     * length fails inside `hash_equals` — no pre-check can add safety here,
     * and earlier ones were decoration.
     *
     * @param string $payload The data that was signed.
     * @param string $signature The signature to verify (expecting `sha256<separator><hex>` format).
     * @param string $secret The shared secret key.
     * @param string $separator The envelope separator; defaults to the historical colon, and must be one of the two
     *                          frozen constants (guarded by {@see self::assertFrozenSeparator()}).
     *
     * @return bool True when the signature is valid, false otherwise.
     *
     * @since 0.10.0
     */
    public static function verify(
        string $payload,
        string $signature,
        string $secret,
        string $separator = self::SEPARATOR_COLON
    ): bool {
        self::assertFrozenSeparator($separator);

        $expected = self::compute($payload, $secret, $separator);

        return hash_equals($expected, $signature);
    }

    /**
     * Compute the HMAC-SHA256 signature for a payload.
     *
     * Returns the signature in `sha256<separator><hex>` format — with the
     * default colon this is the `sha256:<hex>` convention this class was
     * built for (see the class header for honest consumer status); the
     * equals arm reproduces the webhook legacy envelope byte-for-byte.
     *
     * @param string $payload The data to sign.
     * @param string $secret The shared secret key.
     * @param string $separator The envelope separator; defaults to the historical colon, and must be one of the two
     *                          frozen constants (guarded by {@see self::assertFrozenSeparator()}).
     *
     * @return string The computed signature in `sha256<separator><hex>` format.
     *
     * @since 0.10.0
     */
    public static function compute(string $payload, string $secret, string $separator = self::SEPARATOR_COLON): string
    {
        self::assertFrozenSeparator($separator);

        $hash = hash_hmac('sha256', $payload, $secret, true);

        return 'sha256' . $separator . bin2hex($hash);
    }

    /**
     * Verify an HMAC-SHA256 signature in `sha256:<hex>` format.
     *
     * @deprecated Use {@see self::verify()} — the single canonical contract of
     *             this class. This alias existed as a duplicate implementation
     *             of the exact same comparison (its prefix pre-check was
     *             decoration: `hash_equals` already rejects a wrong prefix);
     *             it is now a verbatim delegation, kept for source
     *             compatibility, and emits no runtime notice.
     *
     * @param string $payload The data that was signed.
     * @param string $signature The signature in `sha256<separator><hex>` format.
     * @param string $secret The shared secret key.
     * @param string $separator The envelope separator; defaults to the historical colon. The membership guard is
     *                          inherited: this verbatim delegation routes through `verify()`'s boundary check.
     *
     * @return bool True when the signature is valid, false otherwise.
     *
     * @since 0.10.0
     */
    public static function verifySha256Hex(
        string $payload,
        string $signature,
        string $secret,
        string $separator = self::SEPARATOR_COLON
    ): bool {
        return self::verify($payload, $signature, $secret, $separator);
    }
}
