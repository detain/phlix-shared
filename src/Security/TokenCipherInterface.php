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
