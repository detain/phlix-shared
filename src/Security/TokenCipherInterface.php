<?php

/**
 * Token Cipher Interface.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Security;

/**
 * Encryptor seam for OAuth tokens at rest.
 *
 * Promoted verbatim (semantics, not bytes) from the phlix-server interface
 * `Phlix\Server\Integrations\Trakt\TokenCipher` in v0.60.0: this is the
 * shared cipher interface the estate's encryption-at-rest plan calls for
 * (S-lastfm-18b disposition (i) — "promote the cipher contract to
 * phlix-shared"), so plugins and hosts can type against ONE contract
 * instead of the plan-forbidden cross-repo import of a server-internal
 * class. The server's own interface/implementation retire onto this pair in
 * a follow-up rewiring leg; envelope bytes are unchanged by the promotion —
 * a value encrypted by the server's `SodiumTokenCipher` opens under
 * {@see SodiumTokenCipher} here and vice versa (the `v1:` wire format is
 * pinned cross-compatibility in tests/Security/SodiumTokenCipherTest.php).
 *
 * A holder uses this to encrypt tokens before they are written to a settings
 * or session column and to decrypt them again on load. Keeping the seam tiny
 * and injectable lets the host provide the libsodium-backed default
 * ({@see SodiumTokenCipher}) while unit tests pass a deterministic fake, and
 * lets a consumer degrade gracefully (store as-is) when no cipher is
 * available.
 *
 * Implementations MUST round-trip: `decrypt(encrypt($plain)) === $plain` for
 * any UTF-8 token string.
 *
 * DIVERGENT CONSUMER — phlix-plugin-trakt (finding shared-030). The trakt
 * plugin still carries its OWN seam under the same name,
 * `Phlix\Plugins\Scrobbler\Trakt\TokenCipher`
 * (`phlix-plugin-trakt/src/TokenCipher.php:66`), and its
 * `decrypt(string $cipher): string` is NON-nullable: a value that IS
 * recognised as that cipher's own envelope but cannot be opened is reported
 * by throwing `TokenDecryptionFailedException` (their M-TRAKT-20 law),
 * where this contract reports the same failure by returning null. The
 * plugin pins `detain/phlix-shared ^0.60.0` yet never imports this
 * namespace, and its `SodiumTokenCipher` implements only its own interface
 * (`phlix-plugin-trakt/src/SodiumTokenCipher.php:43`), so it is not an
 * instance of this type and is NOT a drop-in for it.
 *
 * The incompatibility is one-directional. PHP return covariance lets a
 * trakt-shaped cipher declare `: string` where this contract permits
 * `?string`, but a cipher that honours the null law here can never
 * implement trakt's `: string` — and even the legal direction is wrong in
 * behavior, because a host typed against this interface branches on null
 * for "credential invalid" (see {@see TokenCipherInterface::decrypt()})
 * while a trakt cipher throws through that branch instead. Any server/hub
 * site that type-hints this interface therefore cannot accept trakt's
 * cipher without an adapter.
 *
 * Aligning trakt — adopting this contract, or renaming their seam so one
 * name stops meaning two laws — is filed as a phlix-plugin-trakt ticket on
 * the owner's reel, not a shared-side change. This header records the
 * divergence so a reader meets it here rather than as a fatal TypeError at
 * a substitution site.
 *
 * @package Phlix\Shared\Security
 * @since   0.60.0
 */
interface TokenCipherInterface
{
    /**
     * Encrypt a plaintext token for storage.
     *
     * @param string $plain Plaintext token value
     *
     * @return string Opaque ciphertext suitable for storage in a settings or
     *                session column
     *
     * @since 0.60.0
     */
    public function encrypt(string $plain): string;

    /**
     * Decrypt a previously-encrypted token.
     *
     * Implementations should tolerate a value that is NOT recognised as their
     * own ciphertext (e.g. a legacy plaintext token written before
     * encryption was enabled) by returning it unchanged, so an upgrade does
     * not lock the user out of their stored credentials.
     *
     * A value that IS recognised as the implementation's own envelope but
     * cannot be authenticated (corrupt payload, rotated key) must return
     * null — never the stored envelope. Callers treat null as "credential
     * invalid": the row is flagged for re-authorization instead of the raw
     * ciphertext being sent upstream as a bearer token, which would fail
     * with silent permanent 401s (phlix-server finding -043).
     *
     * @param string $cipher Ciphertext produced by {@see TokenCipherInterface::encrypt()}
     *
     * @return string|null The decrypted plaintext token, the input unchanged
     *                     for unrecognised (legacy plaintext) values, or null
     *                     when a recognised envelope fails authentication
     *
     * @since 0.60.0
     */
    public function decrypt(string $cipher): ?string;
}
