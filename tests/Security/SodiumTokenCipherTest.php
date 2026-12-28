<?php

/**
 * Sodium Token Cipher Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Security;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use RuntimeException;
use Phlix\Shared\Security\SodiumTokenCipher;
use Phlix\Shared\Security\TokenCipherInterface;

/**
 * The v0.60.0 promotion of the phlix-server Trakt token cipher to the shared
 * SSOT (S-lastfm-18b disposition (i)) pins BOTH halves of the promise:
 *
 *  1. every posture law the server original was built on (ported case-for-
 *     case from phlix-server tests/Unit/Server/Integrations/Trakt/
 *     SodiumTokenCipherTest.php): version-tagged round trip; legacy
 *     plaintext pass-through byte-identical with a throttled note; null (never
 *     the envelope) on corrupt/truncated/wrong-key `v1:` material — a raw
 *     'v1:...' string must never reach an upstream as a bearer (finding
 *     -043); the raw/hex/base64 key ladder; the loud throttled degrade
 *     (finding -013, re-fire law shared-058); the auto-derived 0600 key file
 *     with EXCLUSIVE-create publication (never clobber a racing winner) and
 *     fail-safe file legs.
 *
 *  2. WIRE COMPATIBILITY with the server original — the whole point of a
 *     promotion: envelopes are `base64(nonce || secretbox)` under the frozen
 *     `v1:` tag, built here from raw sodium primitives and re-opened with
 *     raw sodium primitives, never through this class's own encoder, so a
 *     row written by the host cipher reads under the shared one and back.
 *
 *  3. the shared divergences: PSR-3 logger injection instead of the
 *     server-internal channel, and the Ed25519Pem-style guarded sodium seam
 *     (probe shape, fail-loud arm convicted by injecting a false verdict,
 *     wiring census).
 *
 * @package Phlix\Shared\Tests\Security
 */
#[CoversClass(SodiumTokenCipher::class)]
final class SodiumTokenCipherTest extends TestCase
{
    private const TOKEN = 'phlix-access-token-0f3d9a';

    protected function setUp(): void
    {
        parent::setUp();
        // The one-shot latches are process-scoped; every test starts from a
        // known-flat state so log assertions never depend on test order.
        SodiumTokenCipher::resetWarningLatchesForTesting();
    }

    private function cipher(?RecordingTokenCipherLogger $logger = null): SodiumTokenCipher
    {
        return new SodiumTokenCipher(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES), $logger);
    }

    // ------------------------------------------------------------------
    //  1. Envelope posture (ported laws)
    // ------------------------------------------------------------------

    public function test_encrypt_tags_output_with_version_prefix(): void
    {
        $encrypted = $this->cipher()->encrypt(self::TOKEN);

        $this->assertStringStartsWith('v1:', $encrypted);
        $this->assertNotSame(self::TOKEN, $encrypted, 'plaintext must not be stored verbatim');
    }

    public function test_round_trip_recovers_plaintext(): void
    {
        $cipher = $this->cipher();

        $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
    }

    public function test_each_encryption_uses_a_fresh_nonce(): void
    {
        $cipher = $this->cipher();

        $this->assertNotSame($cipher->encrypt(self::TOKEN), $cipher->encrypt(self::TOKEN));
    }

    /**
     * THE load-bearing pin: a token stored BEFORE encryption was wired has
     * no `v1:` prefix; decrypt() must hand it back untouched so existing
     * installs keep working the moment a key is configured.
     */
    public function test_decrypt_passes_legacy_plaintext_through_unchanged(): void
    {
        $legacyPlaintext = 'ghp_LikeStoredTokenBeforeEncryptionWasWired_1234567890';

        $this->assertSame(
            $legacyPlaintext,
            $this->cipher()->decrypt($legacyPlaintext),
            'legacy plaintext must round-trip through decrypt() byte-identical'
        );
    }

    public function test_decrypt_returns_null_on_corrupt_base64_payload(): void
    {
        $corrupt = 'v1:!!!not-valid-base64!!!';

        $this->assertNull(
            $this->cipher()->decrypt($corrupt),
            'a corrupt v1: envelope must read as "credential invalid" (null), never as the stored string (-043)'
        );
    }

    public function test_decrypt_returns_null_on_truncated_payload(): void
    {
        // Valid base64 but shorter than the 24-byte nonce -> cannot decrypt.
        $truncated = 'v1:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES - 1));

        $this->assertNull(
            $this->cipher()->decrypt($truncated),
            'a truncated v1: envelope must yield null so the row is flagged for re-auth'
        );
    }

    public function test_decrypt_returns_null_under_wrong_key(): void
    {
        $writer = $this->cipher();
        $reader = $this->cipher();

        $encrypted = $writer->encrypt(self::TOKEN);

        $this->assertNull(
            $reader->decrypt($encrypted),
            'a failed secretbox_open must return null (re-auth signal) without throwing inside a resident worker'
        );
    }

    public function test_from_config_accepts_raw_hex_and_base64_encodings(): void
    {
        $raw = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);

        foreach (['raw' => $raw, 'hex' => bin2hex($raw), 'base64' => base64_encode($raw)] as $label => $candidate) {
            $cipher = SodiumTokenCipher::fromConfig($candidate);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher, "{$label}-encoded key must build a cipher");
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
        }
    }

    public function test_from_config_returns_null_for_unusable_values(): void
    {
        $this->assertNull(SodiumTokenCipher::fromConfig(null));
        $this->assertNull(SodiumTokenCipher::fromConfig(''));
        $this->assertNull(SodiumTokenCipher::fromConfig(42));
        $this->assertNull(SodiumTokenCipher::fromConfig('too-short'), 'undecodable key must degrade to plaintext storage, not crash');
    }

    public function test_constructor_rejects_non_thirty_two_byte_keys(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SodiumTokenCipher(str_repeat('k', 16));
    }

    // ------------------------------------------------------------------
    //  2. Wire compatibility with the phlix-server original
    // ------------------------------------------------------------------

    /**
     * The server cipher writes "v1:" . base64(nonce || sodium_crypto_secretbox
     * (plain, nonce, key)). Build that byte string from RAW sodium
     * primitives — never through this class — and pin that decrypt() opens
     * it. This is the host-row-reads-under-shared leg of the promotion.
     */
    public function test_decrypt_opens_a_host_shaped_envelope_built_from_raw_primitives(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $hostShaped = 'v1:' . base64_encode(
            $nonce . sodium_crypto_secretbox(self::TOKEN, $nonce, $key),
        );

        $cipher = new SodiumTokenCipher($key);

        $this->assertSame(self::TOKEN, $cipher->decrypt($hostShaped));
    }

    /**
     * The shared-row-reads-under-host leg: split a produced envelope back to
     * raw bytes with plain string surgery and open it with raw sodium. If
     * either the tag, the base64 layout, or the nonce||body order ever
     * changes, this reddens and the estate's cross-deploy window breaks —
     * which is exactly what it is here to prevent.
     */
    public function test_encrypt_emits_the_frozen_v1_wire_format_verifiable_with_raw_sodium(): void
    {
        $key = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
        $cipher = new SodiumTokenCipher($key);

        $envelope = $cipher->encrypt(self::TOKEN);
        $this->assertStringStartsWith('v1:', $envelope);

        $payload = base64_decode(substr($envelope, strlen('v1:')), true);
        $this->assertIsString($payload, 'the envelope body must be strict-valid base64');
        $this->assertGreaterThan(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES, strlen($payload));

        $nonce = substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $body = substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $this->assertSame(
            self::TOKEN,
            sodium_crypto_secretbox_open($body, $nonce, $key),
            'payload must be exactly nonce || secretbox(body) — the host wire format',
        );
    }

    // ------------------------------------------------------------------
    //  3. -013 posture: loud degrade, auto-derived 0600 key file
    // ------------------------------------------------------------------

    public function test_plaintext_degrade_is_warned_exactly_once_per_worker(): void
    {
        $log = new RecordingTokenCipherLogger();

        // Same worker, several degrade opportunities, mixed reasons
        // (no key configured vs configured-but-unusable): one line total.
        SodiumTokenCipher::fromConfig(null, null, $log);
        SodiumTokenCipher::fromConfig('', null, $log);
        SodiumTokenCipher::fromConfig('too-short', null, $log);

        $this->assertSame(
            1,
            $log->countContaining('token encryption is OFF'),
            'the silent-plaintext boot must warn once, never zero times and never per call'
        );
        $joined = implode("\n", $log->lines);
        $this->assertStringContainsString('PLAINTEXT', $joined);
        $this->assertStringContainsString('token_encryption_key', $joined, 'the remedy must name the host config seam');
    }

    public function test_from_config_derives_a_0600_key_file_and_stays_stable_across_instances(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';

        try {
            $first = SodiumTokenCipher::fromConfig(null, $keyFile);
            $this->assertInstanceOf(SodiumTokenCipher::class, $first, 'an absent configured key must prefer the auto-derived key file over plaintext');
            $this->assertFileExists($keyFile);

            clearstatcache(true, $keyFile);
            $mode = fileperms($keyFile);
            $this->assertIsInt($mode);
            $this->assertSame(0, $mode & 077, 'the derived at-rest key must be 0600 from birth — group/world-accessible secret material is the -013 defect');

            // A second "boot" (fresh worker-equivalent) must converge on the
            // SAME key: envelopes from one instance open in the other.
            $second = SodiumTokenCipher::fromConfig('', $keyFile);
            $this->assertInstanceOf(SodiumTokenCipher::class, $second);
            $this->assertSame(self::TOKEN, $second->decrypt($first->encrypt(self::TOKEN)));
            $this->assertSame(self::TOKEN, $first->decrypt($second->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_from_config_key_file_leg_recovers_from_unusable_configured_key(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';

        try {
            // A configured-but-undecodable key must NOT silently disable
            // encryption while a key file can still save the posture.
            $cipher = SodiumTokenCipher::fromConfig('not-a-32-byte-key', $keyFile);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_from_config_key_file_failure_degrades_fail_safe(): void
    {
        // '/dev/null/token.key': its "directory" cannot exist as a directory,
        // so the derive path must return null — no throw in a resident worker.
        $this->assertNull(SodiumTokenCipher::fromConfig(null, '/dev/null/token.key'));
    }

    /**
     * First-use key publication must be an EXCLUSIVE create (the server
     * r1 law). POSIX rename() silently replaces whatever owns the target
     * path, so two racing workers could each end up resident with a
     * DIFFERENT key; link() refuses with EEXIST instead and the leg converges
     * on the winner (or degrades loudly). A broken symlink is the one
     * single-threaded state that drives the derivation leg against an
     * already-occupied path: is_file() reads "no key yet" while the NAME
     * itself is taken.
     */
    public function test_first_use_derivation_never_clobbers_an_occupied_key_path(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';
        $ghost = $dir . '/never-derives-here';
        $log = new RecordingTokenCipherLogger();

        try {
            self::assertTrue(symlink($ghost, $keyFile));

            self::assertNull(
                SodiumTokenCipher::fromConfig(null, $keyFile, $log),
                'a derivation whose path is already taken must degrade to null, never overwrite-and-adopt'
            );

            $this->assertSame(
                1,
                $log->countContaining('key could not be moved into place'),
                'the exclusive-create refusal warns through the existing key-file posture channel'
            );
            $this->assertTrue(
                is_link($keyFile),
                'the race path must never replace the occupant of the key path'
            );
            $this->assertSame(
                $ghost,
                readlink($keyFile),
                'the surviving entry stays the original link, not a freshly derived key'
            );
            $this->assertFalse(
                is_file($keyFile),
                'no fresh key material may materialize at the occupied name'
            );
            $this->assertSame(
                [],
                glob($dir . '/phlix-token-cipher-key-*') ?: [],
                'the losing temp candidate is unlinked, never leaked beside the winner'
            );
        } finally {
            self::removeScratchDir($dir);
        }
    }

    /**
     * The surviving-bytes half of the same law: an already-published key
     * file is READ, never re-derived over — a second "boot" onto the
     * occupied path converges on the winner's key.
     */
    public function test_first_use_derivation_on_an_existing_key_file_keeps_the_original_bytes(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';
        $originalKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));

        try {
            file_put_contents($keyFile, $originalKey);
            chmod($keyFile, 0600);

            $cipher = SodiumTokenCipher::fromConfig(null, $keyFile);

            self::assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $this->assertSame(
                $originalKey,
                (string) file_get_contents($keyFile),
                'the key file bytes survive every derivation leg — no clobber victim'
            );

            // The resident cipher holds the file's key, not a fresh candidate:
            // envelopes open under a cipher built directly from the original.
            $decoded = base64_decode($originalKey, true);
            self::assertIsString($decoded);
            $original = new SodiumTokenCipher($decoded);
            $this->assertSame(self::TOKEN, $original->decrypt($cipher->encrypt(self::TOKEN)));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_key_file_failure_is_warned_exactly_once_per_worker(): void
    {
        $log = new RecordingTokenCipherLogger();

        SodiumTokenCipher::fromConfig(null, '/dev/null/token.key', $log);
        SodiumTokenCipher::fromConfig(null, '/dev/null/token.key', $log);

        $this->assertSame(
            1,
            $log->countContaining('token encryption key file is unusable'),
            'key-file posture trouble warns once per worker, not per attempt'
        );
    }

    /**
     * shared-021 / S-shared-015 contract flip: a group/world-readable key
     * file is a leaked secret, so the loose arm now REFUSES — fromConfig()
     * degrades to null (host falls to plaintext, loudly warned on both the
     * keyfile and plaintext channels) instead of the old warn-and-work that
     * let the exposure ride forever.
     */
    public function test_loose_key_file_permissions_are_refused(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';
        $log = new RecordingTokenCipherLogger();

        try {
            file_put_contents($keyFile, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
            chmod($keyFile, 0644);

            $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log);

            $this->assertNull(
                $cipher,
                'a loose-permission key file must refuse the cipher — warn-and-work was the shared-021 defect'
            );
            $this->assertSame(
                1,
                $log->countContaining('group/world-accessible'),
                'the permission refusal warns once, not per read'
            );
            $this->assertSame(
                1,
                $log->countContaining('token encryption is OFF'),
                'the refusal still lands the host on the loud plaintext-at-rest degrade'
            );
        } finally {
            self::removeScratchDir($dir);
        }
    }

    /**
     * The explicit allowInsecure opt-in: the host that has measured its own
     * posture gets the old warn-and-work arm back — a usable cipher on the
     * loose key — but the exposure still warns once per throttle window, and
     * the line names the knob so the log can never read as an all-clear.
     */
    public function test_loose_key_file_permissions_warn_and_work_under_the_explicit_opt_in(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';
        $log = new RecordingTokenCipherLogger();

        try {
            $originalKey = base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
            file_put_contents($keyFile, $originalKey);
            chmod($keyFile, 0644);

            $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log, true);

            $this->assertInstanceOf(
                SodiumTokenCipher::class,
                $cipher,
                'allowInsecureKeyFile=true restores the warn-and-work arm and changes nothing else'
            );
            $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));
            $this->assertSame(
                1,
                $log->countContaining('group/world-accessible'),
                'the opted-in posture warns once, never zero times'
            );
            $this->assertSame(
                0,
                $log->countContaining('token encryption is OFF'),
                'an opted-in loose key builds a cipher, so there is no plaintext degrade to warn'
            );
            $decoded = base64_decode($originalKey, true);
            self::assertIsString($decoded);
            $original = new SodiumTokenCipher($decoded);
            $this->assertSame(
                self::TOKEN,
                $original->decrypt($cipher->encrypt(self::TOKEN)),
                'the resident cipher holds the file key, not a substitute'
            );
        } finally {
            self::removeScratchDir($dir);
        }
    }

    /**
     * The refusal is keyed on the mode bits, not on the read path: a 0600
     * file needs no opt-in and refuses nothing (complements the derive-leg
     * pin above, which proves 0600-from-birth).
     */
    public function test_tight_key_file_permissions_need_no_opt_in(): void
    {
        $dir = self::makeScratchDir();
        $keyFile = $dir . '/token.key';
        $log = new RecordingTokenCipherLogger();

        try {
            file_put_contents($keyFile, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
            chmod($keyFile, 0600);

            $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log);

            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
            $this->assertSame(0, $log->countContaining('group/world-accessible'));
        } finally {
            self::removeScratchDir($dir);
        }
    }

    public function test_legacy_passthrough_is_noted_exactly_once_per_worker(): void
    {
        $log = new RecordingTokenCipherLogger();
        $cipher = $this->cipher($log);

        $this->assertSame('legacy-one', $cipher->decrypt('legacy-one'));
        $this->assertSame('legacy-two', $cipher->decrypt('legacy-two'));
        // A recognised envelope must not churn the note either way.
        $this->assertSame(self::TOKEN, $cipher->decrypt($cipher->encrypt(self::TOKEN)));

        $this->assertSame(
            1,
            $log->countContaining('untagged value'),
            'a small burst collapses to one line under the shipped throttle, visible but never a flood'
        );
    }

    // ------------------------------------------------------------------
    //  3b. shared-058: the throttle re-fires (count arm, interval arm) and
    //      every emitted line carries its cumulative volume count.
    // ------------------------------------------------------------------

    /**
     * The count arm: with the re-fire law shrunk to every 3rd occurrence (and
     * the interval arm parked far out so only the count law can drive a
     * re-fire), a sustained degrade re-fires on the first occurrence and every
     * 3rd after it — never silently, never per call. The shipped 1000/3600s
     * default is what makes the small-burst tests above collapse to one line.
     */
    public function test_plaintext_degrade_refires_every_nth_occurrence(): void
    {
        $log = new RecordingTokenCipherLogger();
        SodiumTokenCipher::setWarningThrottleForTesting(3, 3_600_000.0);

        for ($i = 0; $i < 6; $i++) {
            SodiumTokenCipher::fromConfig(null, null, $log);
        }

        // Fires at occurrence 1 (first), 3 and 6 (every 3rd) = 3 lines, and
        // each line states how many times this worker has seen the condition.
        $this->assertSame(
            3,
            $log->countContaining('token encryption is OFF'),
            'a persistently broken posture must re-surface, not hide behind one boot-time line'
        );
        $joined = implode("\n", $log->lines);
        $this->assertStringContainsString('seen 1 time in this worker', $joined, 'the first line reports a single occurrence');
        $this->assertStringContainsString('seen 6 times in this worker', $joined, 'the last line carries the cumulative volume evidence');
    }

    /**
     * The interval arm: with the count arm disabled (0) and the interval set to
     * 0s, every occurrence re-fires — proving the interval law, not just the
     * count law, can drive a re-fire. The default (large) interval is what
     * suppresses the second/third calls in the once-per-worker tests.
     */
    public function test_key_file_warning_refires_on_the_interval_arm(): void
    {
        $log = new RecordingTokenCipherLogger();
        SodiumTokenCipher::setWarningThrottleForTesting(0, 0.0);

        SodiumTokenCipher::fromConfig(null, '/dev/null/token.key', $log);
        SodiumTokenCipher::fromConfig(null, '/dev/null/token.key', $log);
        SodiumTokenCipher::fromConfig(null, '/dev/null/token.key', $log);

        $this->assertSame(
            3,
            $log->countContaining('token encryption key file is unusable'),
            'the interval arm re-fires the key-file posture warning independently of the count arm'
        );
    }

    /**
     * The passthrough notice rides the same throttle: a migration window that
     * keeps serving untagged rows re-fires on the Nth occurrence and the
     * latest line reports the cumulative count, so operators see the volume.
     */
    public function test_legacy_passthrough_notice_refires_and_reports_volume(): void
    {
        $log = new RecordingTokenCipherLogger();
        SodiumTokenCipher::setWarningThrottleForTesting(2, 3_600_000.0);
        $cipher = $this->cipher($log);

        $cipher->decrypt('legacy-a'); // occurrence 1 — fires (first)
        $cipher->decrypt('legacy-b'); // occurrence 2 — fires (every 2nd)
        $cipher->decrypt('legacy-c'); // occurrence 3 — suppressed
        $cipher->decrypt('legacy-d'); // occurrence 4 — fires (every 2nd)

        $this->assertSame(
            3,
            $log->countContaining('untagged value'),
            'the migration-window passthrough re-fires on the count arm, not once and never again'
        );
        $this->assertStringContainsString(
            'seen 4 times in this worker',
            implode("\n", $log->lines),
            'the newest note reports the cumulative untagged-row volume'
        );
    }

    /**
     * The reset seam must restore BOTH the shipped throttle parameters and the
     * per-channel counters — a leaked shrunk throttle would otherwise let a
     * later test see re-fires the production default forbids.
     */
    public function test_reset_warning_latches_restores_the_shipped_throttle_and_counters(): void
    {
        $log = new RecordingTokenCipherLogger();
        SodiumTokenCipher::setWarningThrottleForTesting(1, 0.0); // fire every occurrence
        SodiumTokenCipher::fromConfig(null, null, $log);
        SodiumTokenCipher::fromConfig('', null, $log);
        $this->assertSame(2, $log->countContaining('token encryption is OFF'));

        SodiumTokenCipher::resetWarningLatchesForTesting();

        // Defaults restored + counters cleared: a fresh single burst collapses
        // back to one line (count arm 1000, interval arm 3600s).
        $after = new RecordingTokenCipherLogger();
        SodiumTokenCipher::fromConfig(null, null, $after);
        SodiumTokenCipher::fromConfig('', null, $after);
        $this->assertSame(
            1,
            $after->countContaining('token encryption is OFF'),
            'reset returns the shipped throttle, not the test-shrunk one'
        );
    }

    // ------------------------------------------------------------------
    //  4. Shared-divergence pins: the guarded sodium seam (Ed25519Pem idiom)
    // ------------------------------------------------------------------

    public function test_assert_sodium_support_refuses_loudly_without_sodium(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/requires the PHP sodium extension \(ext-sodium\)/');

        self::invokeSodiumAssertion(false);
    }

    public function test_assert_sodium_support_positive_arm_is_a_noop(): void
    {
        self::invokeSodiumAssertion(true);

        $this->addToAssertionCount(1);
    }

    public function test_has_sodium_support_is_a_static_probe_answering_true_on_host(): void
    {
        // The fail-loud arm must be a decision surface, not a tautology over
        // a missing-extension fixture (LW-056 third-leg shape).
        $probe = new ReflectionMethod(SodiumTokenCipher::class, 'hasSodiumSupport');

        $this->assertTrue($probe->isStatic());
        $this->assertTrue($probe->invoke(null));
    }

    public function test_sodium_calls_are_confined_behind_probe_guarded_legs(): void
    {
        // Wiring census: the ctor takes its verdict from the probe, the
        // factory asks the probe before ANY key leg, and the extension-
        // dependent primitives appear only in the guarded use sites.
        $constructor = self::methodBody('__construct');
        $this->assertStringContainsString('self::assertSodiumSupport(self::hasSodiumSupport(', $constructor);

        $factory = self::methodBody('fromConfig');
        $this->assertStringContainsString('self::hasSodiumSupport()', $factory);

        $assertion = self::methodBody('assertSodiumSupport');
        $this->assertStringContainsString('throw new RuntimeException(', $assertion);

        $probe = self::methodBody('hasSodiumSupport');
        $this->assertStringContainsString("function_exists('sodium_crypto_secretbox')", $probe);

        $keyFileLeg = self::methodBody('fromKeyFile');
        $this->assertStringContainsString('sodium_crypto_secretbox_keygen()', $keyFileLeg);

        $encoder = self::methodBody('encrypt');
        $this->assertStringContainsString('sodium_crypto_secretbox(', $encoder);

        $decoder = self::methodBody('decrypt');
        $this->assertStringContainsString('sodium_crypto_secretbox_open(', $decoder);

        // decodeKey is pure string surgery: it must never call into sodium,
        // which is what keeps it usable under the factory guard order.
        $decode = self::methodBody('decodeKey');
        $this->assertStringNotContainsString('sodium_crypto_', $decode);
    }

    public function test_cipher_implements_the_promoted_contract(): void
    {
        $cipher = $this->cipher();

        $this->assertInstanceOf(TokenCipherInterface::class, $cipher);
    }

    // ------------------------------------------------------------------
    //  Helpers
    // ------------------------------------------------------------------

    /**
     * Reach the class's private construction guard exactly as the ctor
     * reaches it, with a chosen probe verdict (reflection, not a fixture
     * that fakes the extension away).
     */
    private static function invokeSodiumAssertion(bool $sodiumSupported): void
    {
        $seam = new ReflectionMethod(SodiumTokenCipher::class, 'assertSodiumSupport');
        $seam->invoke(null, $sodiumSupported);
    }

    /**
     * Source slice of one SodiumTokenCipher method: declaration line through
     * its closing brace (reflection brackets exclude the docblock), so the
     * wiring census greps bodies, not prose.
     */
    private static function methodBody(string $method): string
    {
        $reflection = new ReflectionMethod(SodiumTokenCipher::class, $method);

        $file = $reflection->getFileName();
        $start = $reflection->getStartLine();
        $end = $reflection->getEndLine();
        if (!is_string($file) || !is_int($start) || !is_int($end)) {
            self::fail('No source line range for ' . $method . '()');
        }

        $lines = file($file);
        if (!is_array($lines)) {
            self::fail('Cannot read source for ' . $method . '()');
        }

        return implode('', array_slice($lines, $start - 1, $end - $start + 1));
    }

    private static function makeScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-sodiumtokencipher-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700));

        return $dir;
    }

    private static function removeScratchDir(string $dir): void
    {
        foreach ((array) glob($dir . '/*') as $leftover) {
            if (is_string($leftover)) {
                @unlink($leftover);
            }
        }
        @rmdir($dir);
    }
}

/**
 * PSR-3 recorder: the shared port's stand-in for the server test's
 * LoggerFactory capture harness (shared carries no log framework — the
 * logger is injected). Collects "level|message" lines. Co-located double
 * next to its only consumer per this repo's tests ruleset (the
 * ClassDeclaration.MultipleClasses exclusion).
 */
final class RecordingTokenCipherLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->lines[] = print_r($level, true) . '|' . (string) $message;
    }

    public function countContaining(string $needle): int
    {
        $count = 0;
        foreach ($this->lines as $line) {
            if (str_contains($line, $needle)) {
                $count++;
            }
        }

        return $count;
    }
}
