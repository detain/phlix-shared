<?php

/**
 * Sodium Token Cipher.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Security;

use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * libsodium-backed {@see TokenCipherInterface} for encrypting OAuth tokens
 * at rest.
 *
 * Ported from the phlix-server `Phlix\Server\Integrations\Trakt\SodiumToken-
 * Cipher` in v0.60.0 as the shared SSOT (S-lastfm-18b disposition (i)). The
 * crypto envelope is byte-compatible with the server original on purpose:
 * `"v1:" . base64( nonce || ciphertext )`, so rows written by either
 * implementation read in the other through the whole rewiring window. The
 * two deliberate divergences are host-neutrality ones, never crypto ones:
 *  - logging goes through an injected PSR-3 {@see LoggerInterface} instead
 *    of the server-internal LoggerFactory/AUTH channel (shared carries no
 *    log framework; a null logger keeps the throttle counters but drops the
 *    lines — hosts SHOULD pass a logger so the degrade posture below is
 *    observable, which is the point of the posture); and
 *  - libsodium is optional at load time and mandatory at use time, the
 *    {@see Ed25519Pem} house posture: the probe seam
 *    ({@see self::hasSodiumSupport()}) decides once per entry point, a
 *    sodium-less `new` throws a named RuntimeException instead of a fatal
 *    undefined-function error, and the factory degrades to "no cipher"
 *    (null) instead of throwing inside a resident worker.
 *
 * Uses authenticated symmetric encryption (sodium_crypto_secretbox(),
 * XSalsa20-Poly1305) with a fresh random 24-byte nonce per call so:
 *  - the version tag lets {@see self::decrypt()} distinguish its own
 *    ciphertext from a legacy plaintext token (written before encryption was
 *    enabled) and pass the latter through unchanged, and
 *  - the random nonce is recovered from the head of the payload on decrypt.
 *
 * The 32-byte secret key is supplied by the host (a config value threaded
 * into {@see self::fromConfig()} as `$rawKey`, accepted as raw 32 bytes,
 * 64-char hex, or standard base64) or, when none is usable, auto-derived
 * into a 0600 key file passed as `$keyFile`. Construct via
 * {@see self::fromConfig()} in production code; the constructor is the
 * deterministic test/build seam.
 *
 * Charter note: that key-file custody door ({@see self::fromKeyFile()} and
 * {@see self::cipherFromKeyFileContents()}) is one of the package's two
 * sanctioned exceptions to the zero-I/O charter (the other is the `Arr/`
 * namespace; see `AGENTS.md`) — and it is filesystem-only, never network:
 * `is_file`/`mkdir`/`tempnam`/`file_put_contents`/`chmod`/`link`/`unlink`
 * on the derive leg, `file_get_contents`/`fileperms` on the read leg. The
 * crypto, logging and token round-trip arms of this class stay pure. Every
 * filesystem outcome degrades to `null` with a throttled warning rather
 * than throwing inside a resident worker, and no key material ever reaches
 * a log line. Unlike the {@see Ed25519Pem} precedent, which left key
 * custody host-side, this custody door shipped in-package with the v0.60.0
 * promotion, so the charter names it.
 *
 * Failure posture (phlix-server findings -013/-043, throttle law shared-058):
 *  - decrypt() returns NULL (never the stored envelope) when a `v1:`-tagged
 *    value fails authentication, so a corrupt or key-rotated row can never
 *    be forwarded upstream as a bearer token;
 *  - untagged values still pass through byte-identical (legacy plaintext),
 *    with a throttled notice per worker process (first occurrence, then every
 *    Nth occurrence or once the re-fire interval elapses) so the migration
 *    path stays visible in long-lived workers without flooding the log;
 *  - fromConfig() degrading to "no cipher" warns on the same throttle instead
 *    of falling to silent plaintext at rest.
 *
 * @package Phlix\Shared\Security
 * @since   0.60.0
 */
final class SodiumTokenCipher implements TokenCipherInterface
{
    /**
     * Marker prefix identifying a value encrypted by this cipher. A stored
     * token lacking this prefix is treated as legacy plaintext on decrypt.
     * Frozen wire format — shared with the phlix-server original.
     */
    private const PREFIX = 'v1:';

    /**
     * Count arm of the posture-warning re-fire law (finding shared-058): a
     * warning fires on its first occurrence in this worker, then re-fires
     * every Nth occurrence OR once the interval arm elapses — whichever
     * comes first. The old once-per-worker latch hid a persistently broken
     * posture behind a single boot-time line; a plain per-call warn floods
     * hot paths. The throttle keeps long-lived workers honest, and every
     * emitted line carries its cumulative occurrence count so operators see
     * the volume evidence, not just a re-statement of the condition.
     */
    private const WARN_REFIRE_EVERY = 1000;

    /** Interval arm of the re-fire law, in seconds (monotonic clock). */
    private const WARN_REFIRE_INTERVAL_SECONDS = 3600.0;

    /** Throttle channel for the plaintext-at-rest degrade warning. */
    private const WARN_CHANNEL_PLAINTEXT = 'plaintext';

    /** Throttle channel for the key-file posture warnings (all reasons). */
    private const WARN_CHANNEL_KEYFILE = 'keyfile';

    /** Throttle channel for the legacy-plaintext passthrough notice. */
    private const WARN_CHANNEL_LEGACY = 'legacy';

    /** Live count arm of the re-fire law (shipped default; test seam may shrink it). */
    private static int $warnRefireEvery = self::WARN_REFIRE_EVERY;

    /** Live interval arm of the re-fire law in seconds (shipped default; test seam may shrink it). */
    private static float $warnRefireIntervalSeconds = self::WARN_REFIRE_INTERVAL_SECONDS;

    /**
     * Per-channel throttle state: cumulative occurrences in this worker and
     * the monotonic time of the last emission.
     *
     * @var array<string, array{count: int, lastFiredTime: float}>
     */
    private static array $warnThrottleStates = [];

    /**
     * @param string             $key    Raw 32-byte (SODIUM_CRYPTO_SECRETBOX_KEYBYTES) secret key
     * @param LoggerInterface|null $logger Optional PSR-3 logger for posture notices
     *
     * @throws RuntimeException When the PHP sodium extension is unavailable.
     * @throws \InvalidArgumentException When the key is not exactly 32 bytes.
     */
    public function __construct(private readonly string $key, private readonly ?LoggerInterface $logger = null)
    {
        self::assertSodiumSupport(self::hasSodiumSupport());
        if (strlen($this->key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Token encryption key must be exactly %d bytes, got %d.',
                    SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
                    strlen($this->key),
                )
            );
        }
    }

    /**
     * Build a cipher from a host-config key string, or return null when no
     * usable cipher could be established (so the caller can degrade to
     * store-as-is — now loudly on the shared throttle, never silently).
     *
     * Accepts the key as:
     *  - raw 32 bytes,
     *  - base64 (standard) of 32 bytes, or
     *  - 64-char hex of 32 bytes.
     *
     * When `$rawKey` yields no usable key and `$keyFile` names a path, the
     * cipher is read from (or, on first use, atomically derived into) that
     * file — a 0600 secret created with the same birth-mode discipline as
     * the TLS/Ed25519 key material elsewhere in the estate (finding -013:
     * prefer zero-config encryption-on over silent plaintext). File-system
     * trouble never throws in a resident worker: it degrades to null with a
     * throttled warning. A sodium-less runtime also degrades to null here
     * (never throws from the factory); direct construction throws.
     *
     * @param mixed              $rawKey  The host's configured token-encryption key (any type)
     * @param string|null        $keyFile Optional path to a 0600 at-rest key file
     * @param LoggerInterface|null $logger Optional PSR-3 logger for posture warnings
     *
     * @return self|null A cipher when a valid 32-byte key was decoded or the
     *                   key file succeeded, else null (plaintext at rest,
     *                   warned on a throttle)
     *
     * @since 0.60.0
     */
    public static function fromConfig(mixed $rawKey, ?string $keyFile = null, ?LoggerInterface $logger = null): ?self
    {
        $configured = is_string($rawKey) && $rawKey !== '';

        if (!self::hasSodiumSupport()) {
            self::warnPlaintextDegrade('the PHP sodium extension is unavailable', $logger);
            return null;
        }

        if ($configured) {
            $key = self::decodeKey($rawKey);
            if ($key !== null) {
                return new self($key, $logger);
            }
        }

        // No usable configured key: prefer an auto-derived 0600 key file over
        // silent plaintext (phlix-server S-server-metadata-25).
        if ($keyFile !== null && $keyFile !== '') {
            $fromFile = self::fromKeyFile($keyFile, $logger);
            if ($fromFile !== null) {
                return $fromFile;
            }
        }

        self::warnPlaintextDegrade(
            $configured ? 'the configured key is unusable' : 'no usable key is configured',
            $logger,
        );
        return null;
    }

    /**
     * Host truth of the libsodium availability probe: the three functions
     * this class actually calls. Mirrors the {@see Ed25519Pem}
     * hasSodiumSupport() idiom; every sodium use sits behind a verdict
     * taken from here.
     */
    private static function hasSodiumSupport(): bool
    {
        return function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open')
            && function_exists('sodium_crypto_secretbox_keygen');
    }

    /**
     * The single guarded door for construction: a sodium-less runtime gets
     * a named RuntimeException carrying the install hint instead of a fatal
     * undefined-function/undefined-constant error (probe verdict passed in,
     * the Ed25519Pem::expandSeedToSecret testable-seam idiom).
     *
     * @throws RuntimeException When the extension is absent.
     */
    private static function assertSodiumSupport(bool $sodiumSupported): void
    {
        if ($sodiumSupported) {
            return;
        }

        throw new RuntimeException(
            'Phlix\Shared\Security\SodiumTokenCipher requires the PHP sodium extension (ext-sodium) '
            . 'for at-rest token encryption; install ext-sodium or leave the cipher unset (plaintext at rest).'
        );
    }

    /**
     * Read (or first-use derive) the cipher's key from a 0600 file.
     *
     * Fail-safe by design: every file-system outcome degrades to null with a
     * throttled warning — nothing here throws inside a resident worker, and no
     * key material is ever written to a log line.
     */
    private static function fromKeyFile(string $keyFile, ?LoggerInterface $logger): ?self
    {
        if (is_file($keyFile)) {
            return self::cipherFromKeyFileContents($keyFile, $logger);
        }

        $dir = dirname($keyFile);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            self::warnKeyFile('directory for it could not be created', $logger);
            return null;
        }

        // tempnam() is 0600-from-birth regardless of umask, so the freshly
        // generated secret is world-readable at no point between creation and
        // publication (same discipline as the estate's Ed25519 key writers).
        $tmp = @tempnam($dir, 'phlix-token-cipher-key-');
        if ($tmp === false) {
            self::warnKeyFile('temp file could not be created', $logger);
            return null;
        }

        $written = @file_put_contents($tmp, base64_encode(sodium_crypto_secretbox_keygen()));
        if ($written === false) {
            @unlink($tmp);
            self::warnKeyFile('key could not be written', $logger);
            return null;
        }
        // Belt-and-suspenders: tempnam is already 0600; chmod keeps the
        // guarantee explicit if that ever changes.
        @chmod($tmp, 0600);

        // EXCLUSIVE create, never clobber: link() fails EEXIST when a racing
        // worker already published its key at this path, where rename() would
        // silently REPLACE that winner and leave the racers holding different
        // resident keys. The unlink retires our temp name on either outcome;
        // the read-back below then converges on the file that actually owns
        // the path.
        if (!@link($tmp, $keyFile)) {
            @unlink($tmp);
            // A concurrent worker may have won the race — its file is just as
            // good, so fall through to the read path before giving up.
            if (is_file($keyFile)) {
                return self::cipherFromKeyFileContents($keyFile, $logger);
            }
            self::warnKeyFile('key could not be moved into place', $logger);
            return null;
        }
        @unlink($tmp);

        // Read the FINAL bytes back rather than trusting the in-memory
        // candidate: concurrent derivations converge on the file that ends up
        // in place, not on whatever this worker happened to generate.
        return self::cipherFromKeyFileContents($keyFile, $logger);
    }

    /**
     * Decode an existing key file's contents into a cipher, warning (on the
     * shared key-file throttle) and degrading to null when the file is
     * unreadable, malformed, or looser than 0600.
     */
    private static function cipherFromKeyFileContents(string $keyFile, ?LoggerInterface $logger): ?self
    {
        $contents = @file_get_contents($keyFile);
        if (!is_string($contents)) {
            self::warnKeyFile('it is unreadable', $logger);
            return null;
        }

        $key = self::decodeKey(trim($contents));
        if ($key === null) {
            self::warnKeyFile('its contents are not a decodable 32-byte key', $logger);
            return null;
        }

        $mode = @fileperms($keyFile);
        if (is_int($mode) && ($mode & 077) !== 0) {
            self::warnKeyFile('its permissions are group/world-accessible', $logger);
        }

        return new self($key, $logger);
    }

    /**
     * The shared occurrence-count + interval throttle behind every posture
     * warning channel (finding shared-058): registers one occurrence and
     * decides whether the caller must emit. First occurrence always fires;
     * after that a warning re-fires every Nth occurrence or once the
     * monotonic interval has elapsed since the last emission, whichever
     * comes first (an arm set to 0 disables it).
     *
     * @param string $channel One of the WARN_CHANNEL_* keys.
     *
     * @return int|null The 1-based cumulative occurrence count when the
     *                  warning must fire, or null when suppressed.
     */
    private static function throttlePostureWarning(string $channel): ?int
    {
        $state = self::$warnThrottleStates[$channel] ?? ['count' => 0, 'lastFiredTime' => 0.0];
        $state['count']++;

        $now = (float) hrtime(true) / 1e9;
        $first = $state['count'] === 1;
        $everyNth = self::$warnRefireEvery > 0 && $state['count'] % self::$warnRefireEvery === 0;
        $intervalElapsed = ($now - $state['lastFiredTime']) >= self::$warnRefireIntervalSeconds;

        if ($first || $everyNth || $intervalElapsed) {
            $state['lastFiredTime'] = $now;
            self::$warnThrottleStates[$channel] = $state;

            return $state['count'];
        }

        self::$warnThrottleStates[$channel] = $state;

        return null;
    }

    /**
     * The volume-evidence tail shared by every posture warning line: this
     * worker's cumulative occurrence count plus the live re-fire law, so the
     * log itself shows how noisy the broken posture is.
     */
    private static function postureThrottleNote(int $seen): string
    {
        return sprintf(
            ' (seen %d time%s in this worker; re-logged every %d occurrences or %ds).',
            $seen,
            $seen === 1 ? '' : 's',
            self::$warnRefireEvery,
            (int) ceil(self::$warnRefireIntervalSeconds),
        );
    }

    /**
     * Throttled operator warning for the key-file leg (never names the path's
     * contents): first occurrence, then every Nth occurrence or interval
     * elapsed, each line carrying its cumulative count.
     */
    private static function warnKeyFile(string $reason, ?LoggerInterface $logger): void
    {
        $seen = self::throttlePostureWarning(self::WARN_CHANNEL_KEYFILE);
        if ($seen === null) {
            return;
        }

        $logger?->warning(
            'token-cipher: token encryption key file is unusable because ' . $reason
            . '; continuing without it' . self::postureThrottleNote($seen),
        );
    }

    /**
     * Throttled operator warning when no cipher could be established, so the
     * plaintext-at-rest degrade stays loud in a long-lived worker without
     * flooding the log (finding -013, re-fire law shared-058).
     *
     * @param string $reason Clause naming why no cipher exists (unconfigured,
     *                       unusable key, or missing extension).
     */
    private static function warnPlaintextDegrade(string $reason, ?LoggerInterface $logger): void
    {
        $seen = self::throttlePostureWarning(self::WARN_CHANNEL_PLAINTEXT);
        if ($seen === null) {
            return;
        }

        $logger?->warning(sprintf(
            'token-cipher: token encryption is OFF because %s; OAuth tokens will be stored in PLAINTEXT at rest%s'
            . ' Provide a raw 32-byte, 64-char hex, or base64-of-32-bytes key'
            . ' (host token_encryption_key setting, or a 0600 key file) to enable it.',
            $reason,
            self::postureThrottleNote($seen),
        ));
    }

    /**
     * Reset the posture-warning throttle state: per-channel counters and
     * last-fire times are cleared and the live re-fire parameters return to
     * the shipped defaults. Test seam only (mirrors the estate's
     * reset*ForTesting convention).
     */
    public static function resetWarningLatchesForTesting(): void
    {
        self::$warnThrottleStates = [];
        self::$warnRefireEvery = self::WARN_REFIRE_EVERY;
        self::$warnRefireIntervalSeconds = self::WARN_REFIRE_INTERVAL_SECONDS;
    }

    /**
     * Shrink the posture-warning re-fire law for tests: the count arm fires
     * every Nth occurrence (0 disables it) and the interval arm fires once
     * N monotonic seconds have passed since the last emission (0 fires every
     * occurrence). Counters are NOT reset here — pair with
     * {@see self::resetWarningLatchesForTesting()}. Test seam only.
     *
     * @throws \InvalidArgumentException When an arm is negative.
     */
    public static function setWarningThrottleForTesting(int $everyOccurrences, float $intervalSeconds): void
    {
        if ($everyOccurrences < 0 || $intervalSeconds < 0) {
            throw new \InvalidArgumentException('token-cipher warning throttle arms must not be negative.');
        }

        self::$warnRefireEvery = $everyOccurrences;
        self::$warnRefireIntervalSeconds = $intervalSeconds;
    }

    /**
     * Decode a config key string into raw 32 bytes.
     *
     * @param string $rawKey The configured key (raw/base64/hex)
     *
     * @return string|null Raw 32-byte key, or null when it cannot be decoded
     */
    private static function decodeKey(string $rawKey): ?string
    {
        // Already raw 32 bytes.
        if (strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $rawKey;
        }

        // 64-char hex.
        if (
            strlen($rawKey) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2
            && ctype_xdigit($rawKey)
        ) {
            $bin = @hex2bin($rawKey);
            if (is_string($bin) && strlen($bin) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return $bin;
            }
        }

        // Standard base64.
        $decoded = base64_decode($rawKey, true);
        if (is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $decoded;
        }

        return null;
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plain, $nonce, $this->key);

        return self::PREFIX . base64_encode($nonce . $cipher);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function decrypt(string $cipher): ?string
    {
        // Legacy plaintext (or anything not produced by this cipher): pass
        // through so an upgrade does not lock the user out of existing stored
        // tokens. Throttled, not latched (findings -043/shared-058): a
        // configured cipher seeing untagged rows is expected only during the
        // migration window, so the note fires on the first occurrence and
        // every Nth/interval after that, each line carrying the volume count.
        if (!str_starts_with($cipher, self::PREFIX)) {
            $seen = self::throttlePostureWarning(self::WARN_CHANNEL_LEGACY);
            if ($seen !== null) {
                $this->logger?->notice(
                    'token-cipher: decrypt() received an untagged value and is passing it through as '
                    . 'legacy plaintext' . self::postureThrottleNote($seen),
                );
            }
            return $cipher;
        }

        $payload = base64_decode(substr($cipher, strlen(self::PREFIX)), true);
        if (!is_string($payload) || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            // Corrupt/truncated v1 envelope: the stored value cannot be a
            // usable credential. Returning null lets callers mark the row for
            // re-authorization; handing the raw 'v1:...' envelope back would
            // make it a permanently-401ing bearer token (finding -043).
            return null;
        }

        $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $body = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plain = sodium_crypto_secretbox_open($body, $nonce, $this->key);
        if ($plain === false) {
            // Wrong key (rotation) or tampered ciphertext: null, not the
            // envelope — and still no throw inside a resident worker.
            return null;
        }

        return $plain;
    }
}
