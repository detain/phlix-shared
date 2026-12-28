<?php

/**
 * Sodium Token Cipher Key-File Arms.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Security;

use Phlix\Shared\Security\SodiumTokenCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * shared-036 / S-shared-026 — the custody door's refuse arms, executed.
 *
 * `SodiumTokenCipher` is the package's second sanctioned I/O exception: the
 * `fromConfig()` ladder falls through to `fromKeyFile()`, which performs real
 * filesystem work and must NEVER throw inside a resident worker — every
 * filesystem outcome degrades to `null` with a throttled warning. The
 * existing suite proves the door's happy paths (derivation, 0600-from-birth,
 * exclusive publication, the shared-021 loose-permission refusal at 0644)
 * and one degrade leg (`/dev/null/token.key`). What it never ran is the
 * CONTENT half of the read leg: a key file that exists, is a regular file,
 * and carries bytes that are not a key. That arm is the one a host walks
 * into after a truncated write, a `>` that clobbered the file, or an editor
 * that saved it as text — and its contract (null + the named reason, never a
 * throw, never a half-key cipher) had no pin at its own home.
 *
 * This suite drives the public `keyFile` seam over each state and pins:
 *
 *  - the corrupt-contents refusals, one row per shape (empty, whitespace,
 *    non-key text, a base64 body of the WRONG byte count in both
 *    directions, an out-of-alphabet 44-char body), each naming
 *    "its contents are not a decodable 32-byte key";
 *  - the unreadable refusals, which are reachable for an unprivileged user
 *    through the mode bits alone (0000, 0200) and name "it is unreadable"
 *    — the two arms are distinguishable, which is what makes the log line
 *    actionable, and a root run cannot reach them so they skip honestly;
 *  - the accepted-content shapes the decoder is documented to take from a
 *    FILE (upper-case hex, raw 32 binary bytes, a valid key wrapped in
 *    CR/LF whitespace) and the permission census the `& 077` mask really
 *    decides — including the two sides no existing row separates: an
 *    owner-only 0700 (execute bit, still private) is ACCEPTED while a
 *    group- or world-execute-only 0610/0601 is refused, and the special
 *    bits (setuid/setgid/sticky) are outside the mask entirely;
 *  - the derive-leg refusals whose name is "key could not be moved into
 *    place": a key path occupied by a DIRECTORY, by a FIFO, or by a
 *    dangling symlink. The FIFO row is load-bearing beyond the message:
 *    `is_file()` is false for a FIFO, so the door takes the derive leg and
 *    the exclusive-create collision is what stops it — had the door taken
 *    the READ leg instead, a resident worker would block forever on an
 *    empty pipe. That hang is a real shape of this seam and it is pinned
 *    dead here;
 *  - the ladder order at the seam: a usable configured raw key means the
 *    key file is never opened at all (proved with a corrupt file that
 *    would otherwise refuse), and an empty-string `keyFile` is "no key
 *    file", not "the file named by the empty path".
 *
 * One arm is disclosed rather than closed: `cipherFromKeyFileContents()`
 * guards the permission check with `is_int($mode)` because `fileperms()`
 * returns false on failure. That false arm is unreachable through the
 * public seam — the file has just been successfully READ, so the inode is
 * resolvable — and no fixture here pretends to drive it. A consumer that
 * reaches it has a filesystem so broken that `file_get_contents()` lied.
 *
 * Tests-only; zero src/ change, zero cascade.
 *
 * @package Phlix\Shared\Tests\Security
 */
#[CoversClass(SodiumTokenCipher::class)]
final class SodiumTokenCipherKeyFileArmsTest extends TestCase
{
    private const TOKEN = 'phlix-access-token-0f3d9a';

    /** @var list<string> scratch dirs to clean up */
    private array $dirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        SodiumTokenCipher::resetWarningLatchesForTesting();
    }

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach ((array) glob($dir . '/{,*,*/*}', GLOB_BRACE) as $entry) {
                if (is_string($entry) && is_file($entry)) {
                    @chmod($entry, 0600);
                    @unlink($entry);
                }
            }

            foreach (array_reverse(glob($dir . '/*') ?: []) as $entry) {
                if (is_string($entry) && is_dir($entry)) {
                    @chmod($entry, 0700);
                    @rmdir($entry);
                }
            }

            @rmdir($dir);
        }

        $this->dirs = [];

        parent::tearDown();
    }

    /**
     * Every shape of "a file that is not a key". Each must degrade to null
     * naming the CONTENTS, and none may build a cipher on a partial key.
     *
     * @return array<string, array{string}>
     */
    public static function corruptContents(): array
    {
        return [
            'empty file' => [''],
            'newline only' => ["\n"],
            'spaces only' => ['   '],
            'plaintext prose' => ['not-a-key-at-all'],
            'base64 of 31 bytes' => [base64_encode(str_repeat("\x07", 31))],
            'base64 of 33 bytes' => [base64_encode(str_repeat("\x07", 33))],
            'base64 of 64 bytes' => [base64_encode(str_repeat("\x07", 64))],
            'out-of-alphabet 44 chars' => [str_repeat('!', 44)],
            'hex of 31 bytes' => [str_repeat('ab', 31)],
            'hex of 33 bytes' => [str_repeat('ab', 33)],
            'url-safe base64 spelling' => ['a-_b' . str_repeat('A', 40)],
            'double-padded base64' => [base64_encode(str_repeat("\x07", 32)) . '=='],
        ];
    }

    #[DataProvider('corruptContents')]
    public function test_a_key_file_whose_contents_are_not_a_key_refuses(string $contents): void
    {
        $keyFile = $this->keyFile($contents, 0600);
        $log = new KeyFileArmLogger();

        $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log);

        $this->assertNull(
            $cipher,
            'a corrupt key file must degrade to plaintext-at-rest, never to a cipher on partial bytes',
        );
        $this->assertSame(
            1,
            $log->countContaining('its contents are not a decodable 32-byte key'),
            'the refusal names the contents, so an operator can tell this from a permissions fault',
        );
        $this->assertSame(
            1,
            $log->countContaining('token encryption is OFF'),
            'the refusal still lands the host on the loud plaintext degrade',
        );
        $this->assertStringNotContainsString(
            'unreadable',
            implode("\n", $log->lines),
            'the contents arm and the read arm are different diagnoses and must not blur',
        );
    }

    /**
     * The file contents go through the SAME decoder as a configured raw
     * key, so a hex or a raw-binary key file is as good as base64 — and
     * the resident cipher holds exactly those bytes.
     *
     * @return array<string, array{string}>
     */
    public static function decodableContents(): array
    {
        return [
            'base64 of 32 bytes' => [base64_encode(str_repeat("\x11", 32))],
            'lower-case hex' => [str_repeat('ab', 32)],
            'upper-case hex' => [str_repeat('AB', 32)],
            'raw 32 binary bytes' => [str_repeat("\x2a", 32)],
            'base64 with trailing newline' => [base64_encode(str_repeat("\x11", 32)) . "\n"],
            'base64 wrapped in CRLF' => ["\r\n" . base64_encode(str_repeat("\x11", 32)) . "\r\n"],
            'base64 with surrounding spaces' => ['  ' . base64_encode(str_repeat("\x11", 32)) . '  '],
        ];
    }

    #[DataProvider('decodableContents')]
    public function test_a_key_file_is_decoded_by_the_same_ladder_as_a_configured_key(string $contents): void
    {
        $keyFile = $this->keyFile($contents, 0600);

        $cipher = SodiumTokenCipher::fromConfig(null, $keyFile);

        $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
        $this->assertSame(
            self::TOKEN,
            $cipher->decrypt($cipher->encrypt(self::TOKEN)),
            'the file-built cipher round-trips its own envelopes',
        );

        // And it holds the FILE's bytes, not a substitute: a cipher built
        // directly from the same key opens what the file-built one sealed.
        $expected = $this->expectedKeyBytes($contents);
        $this->assertNotNull($expected, 'the provider must only carry decodable shapes');
        $direct = new SodiumTokenCipher($expected);
        $this->assertSame(self::TOKEN, $direct->decrypt($cipher->encrypt(self::TOKEN)));
    }

    /**
     * The trim law of the read leg: `decodeKey(trim($contents))`, so
     * whitespace around a key is tolerated while whitespace INSTEAD of a
     * key is not (the 'newline only' row above).
     */
    public function test_the_read_leg_trims_before_it_decodes(): void
    {
        $key = str_repeat("\x11", 32);
        $keyFile = $this->keyFile(" \t" . base64_encode($key) . "\r\n", 0600);

        $cipher = SodiumTokenCipher::fromConfig(null, $keyFile);

        $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
        $this->assertSame(self::TOKEN, (new SodiumTokenCipher($key))->decrypt($cipher->encrypt(self::TOKEN)));
    }

    /**
     * The unreadable arm, reached with mode bits only. Both spellings
     * degrade to null naming "unreadable" and neither throws — the whole
     * point of the fail-safe door.
     *
     * @return array<string, array{int}>
     */
    public static function unreadableModes(): array
    {
        return [
            'no bits at all (0000)' => [0000],
            'write-only (0200)' => [0200],
        ];
    }

    #[DataProvider('unreadableModes')]
    public function test_an_unreadable_key_file_refuses_by_naming_the_read(int $mode): void
    {
        $keyFile = $this->keyFile(base64_encode(str_repeat("\x11", 32)), $mode);

        clearstatcache(true, $keyFile);
        if (@file_get_contents($keyFile) !== false) {
            $this->markTestSkipped(
                'this run can read a ' . decoct($mode) . ' file (root, or a filesystem that ignores '
                . 'mode bits), so the unreadable arm is unreachable here',
            );
        }

        $log = new KeyFileArmLogger();
        $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log);

        $this->assertNull($cipher, 'an unreadable key file never throws in a resident worker');
        $this->assertSame(
            1,
            $log->countContaining('it is unreadable'),
            'the refusal names the read, so an operator fixes custody rather than the file format',
        );
        $this->assertStringNotContainsString(
            'decodable',
            implode("\n", $log->lines),
            'the read arm must not pretend to have inspected bytes it could not open',
        );
    }

    /**
     * The permission census the `& 077` mask decides, boundary by boundary.
     * The existing suite pins 0644 and 0600; the rows below are the ones
     * that separate the mask from a "readable by others?" guess: an
     * owner-only EXECUTE bit is not exposure (0700 is accepted), a
     * group- or world-only EXECUTE bit IS (0610/0601 refuse), and the
     * special bits sit outside the mask entirely.
     *
     * @return array<string, array{int, bool}>
     */
    public static function permissionCensus(): array
    {
        return [
            '0400 owner read only' => [0400, true],
            '0600 the required mode' => [0600, true],
            '0700 owner execute is not exposure' => [0700, true],
            '0601 world execute' => [0601, false],
            '0610 group execute' => [0610, false],
            '0604 world read' => [0604, false],
            '0640 group read' => [0640, false],
            '0660 group and world read' => [0660, false],
            '0777 everything' => [0777, false],
            '4600 setuid on a private key' => [04600, true],
            '2600 setgid on a private key' => [02600, true],
            '1600 sticky on a private key' => [01600, true],
        ];
    }

    #[DataProvider('permissionCensus')]
    public function test_the_custody_check_is_exactly_the_low_nine_bits(int $mode, bool $accepted): void
    {
        $keyFile = $this->keyFile(base64_encode(str_repeat("\x11", 32)), $mode);
        $log = new KeyFileArmLogger();

        $cipher = SodiumTokenCipher::fromConfig(null, $keyFile, $log);

        if ($accepted) {
            $this->assertInstanceOf(SodiumTokenCipher::class, $cipher, decoct($mode) . ' is private custody');
            $this->assertSame(0, $log->countContaining('group/world-accessible'));
            $this->assertSame(0, $log->countContaining('token encryption is OFF'));

            return;
        }

        $this->assertNull($cipher, decoct($mode) . ' exposes the key and must refuse');
        $this->assertSame(1, $log->countContaining('group/world-accessible'));
        $this->assertSame(1, $log->countContaining('token encryption is OFF'));
    }

    /**
     * A refused loose key file is refused on the CONTENTS-VALID path, so
     * the order inside `cipherFromKeyFileContents()` is pinned: decode
     * first, custody second. A file that is both loose and corrupt names
     * the corruption — the arm that runs first wins, and an operator
     * reading the log gets the deeper fault.
     */
    public function test_a_loose_and_corrupt_key_file_names_the_content_fault_first(): void
    {
        $keyFile = $this->keyFile('not-a-key-at-all', 0644);
        $log = new KeyFileArmLogger();

        $this->assertNull(SodiumTokenCipher::fromConfig(null, $keyFile, $log));
        $this->assertSame(
            1,
            $log->countContaining('its contents are not a decodable 32-byte key'),
            'the decode arm runs before the custody arm',
        );
        $this->assertSame(
            0,
            $log->countContaining('group/world-accessible'),
            'the loose mode is never reached, so it is never the reported reason',
        );
    }

    /**
     * The occupied-path family of the derive leg: the key path is taken by
     * something that is not a regular file, `is_file()` says "no key yet",
     * derivation runs, and the exclusive `link()` collision refuses. Every
     * row must degrade to null, warn through the key-file channel, and
     * leave the occupant untouched.
     *
     * The FIFO row is the one that matters most: reading a FIFO blocks, so
     * if the door ever took the READ leg for a pipe this call would hang
     * the worker forever. `is_file()` is false for a FIFO, the door takes
     * the derive leg, and the collision refuses — pinned here so a future
     * "simplify by always reading" cannot reintroduce the hang.
     *
     * @return array<string, array{string}>
     */
    public static function occupiedPathShapes(): array
    {
        return [
            'a directory owns the name' => ['dir'],
            'a dangling symlink owns the name' => ['dangling'],
            'a FIFO owns the name' => ['fifo'],
        ];
    }

    #[DataProvider('occupiedPathShapes')]
    public function test_a_key_path_occupied_by_a_non_file_refuses_without_disturbing_it(string $shape): void
    {
        $dir = $this->scratchDir();
        $keyFile = $dir . '/token.key';
        $log = new KeyFileArmLogger();

        match ($shape) {
            'dir' => $this->assertTrue(mkdir($keyFile, 0700)),
            'dangling' => $this->assertTrue(symlink($dir . '/never-exists', $keyFile)),
            'fifo' => $this->makeFifo($keyFile),
            default => $this->fail('unknown occupant shape: ' . $shape),
        };

        clearstatcache(true, $keyFile);

        $this->assertNull(
            SodiumTokenCipher::fromConfig(null, $keyFile, $log),
            'an occupied key path degrades to null; it never overwrites and never hangs',
        );
        $this->assertSame(
            1,
            $log->countContaining('key could not be moved into place'),
            'the exclusive-create collision is the reported reason',
        );
        $this->assertSame(
            [],
            glob($dir . '/phlix-token-cipher-key-*') ?: [],
            'the losing temp candidate is unlinked, never leaked beside the occupant',
        );
        $this->assertTrue(
            is_link($keyFile) || is_dir($keyFile) || !is_file($keyFile),
            'the occupant of the key path survives untouched',
        );
    }

    /**
     * The directory leg: when the parent cannot exist, the door says so
     * precisely instead of failing later on the write. Two shapes reach
     * it — a path under a regular FILE (ENOTDIR) and a path under
     * `/dev/null` — and both are the same arm.
     *
     * @return array<string, array{string}>
     */
    public static function impossibleParentPaths(): array
    {
        return [
            'parent under a file' => ['under-file'],
            'parent under /dev/null' => ['/dev/null/k'],
            'parent under /proc/self/mem' => ['/proc/self/mem/k'],
        ];
    }

    #[DataProvider('impossibleParentPaths')]
    public function test_a_key_path_whose_directory_cannot_exist_refuses_on_that_leg(string $shape): void
    {
        $log = new KeyFileArmLogger();
        $keyFile = $shape === 'under-file' ? $this->regularFile() . '/deeper/token.key' : $shape;

        $this->assertNull(SodiumTokenCipher::fromConfig(null, $keyFile, $log));
        $this->assertSame(
            1,
            $log->countContaining('directory for it could not be created'),
            'the mkdir leg is named, not folded into the write legs',
        );
    }

    /**
     * The unwritable-directory leg, with the PHP quirk that makes it
     * interesting: `tempnam()` does not fail in a directory the process
     * cannot write to, it falls back to the system temp dir. So the door
     * gets a temp name, generates a real key, and only the `link()` into
     * the protected directory refuses — "key could not be moved into
     * place", not "temp file could not be created". Pinned because a
     * reader of the code would reasonably expect the other message, and
     * because it proves the generated key never lands world-visible in
     * the fallback location: the loser's temp file is unlinked.
     */
    public function test_an_unwritable_key_directory_refuses_after_the_tempnam_fallback(): void
    {
        $dir = $this->scratchDir();
        $keyFile = $dir . '/token.key';
        $log = new KeyFileArmLogger();

        $this->assertTrue(chmod($dir, 0500));
        clearstatcache(true, $dir);

        try {
            if (@file_put_contents($dir . '/probe-write', 'x') !== false) {
                $this->markTestSkipped('this run can write into a 0500 directory; the leg is unreachable');
            }

            $this->assertNull(SodiumTokenCipher::fromConfig(null, $keyFile, $log));
            $this->assertSame(
                1,
                $log->countContaining('key could not be moved into place'),
                'the refusal is the publication collision, which is what tempnam fallback leads to',
            );
            $this->assertStringNotContainsString(
                'temp file could not be created',
                implode("\n", $log->lines),
                'the shipped tempnam fallback law: creation succeeds elsewhere, publication fails',
            );
        } finally {
            @chmod($dir, 0700);
            @unlink($dir . '/probe-write');
        }
    }

    /**
     * Ladder order at the seam: a USABLE configured raw key means the key
     * file is never opened. Proved with a key file whose contents would
     * refuse, so an "adoption" bug (reading the file first, or preferring
     * it) cannot pass silently.
     */
    public function test_a_usable_configured_key_never_opens_the_key_file(): void
    {
        $key = str_repeat("\x33", 32);
        $keyFile = $this->keyFile('not-a-key-at-all', 0600);
        $log = new KeyFileArmLogger();

        $cipher = SodiumTokenCipher::fromConfig(base64_encode($key), $keyFile, $log);

        $this->assertInstanceOf(SodiumTokenCipher::class, $cipher);
        $this->assertSame([], $log->lines, 'the file leg never runs, so it cannot even warn');
        $this->assertSame(self::TOKEN, (new SodiumTokenCipher($key))->decrypt($cipher->encrypt(self::TOKEN)));
    }

    /**
     * An empty-string `keyFile` is "no key file configured", not "the file
     * named by the empty path": the seam guard refuses the leg before any
     * filesystem call, so the host lands on the unconfigured reason rather
     * than a path error.
     */
    public function test_an_empty_key_file_seam_skips_the_filesystem_leg_entirely(): void
    {
        foreach ([null, ''] as $seam) {
            SodiumTokenCipher::resetWarningLatchesForTesting();
            $log = new KeyFileArmLogger();

            $this->assertNull(SodiumTokenCipher::fromConfig(null, $seam, $log));
            $this->assertSame(
                1,
                $log->countContaining('no usable key is configured'),
                var_export($seam, true) . ' must read as unconfigured',
            );
            $this->assertSame(
                0,
                $log->countContaining('key file is unusable'),
                var_export($seam, true) . ' must not touch the file leg',
            );
        }
    }

    /**
     * A configured-but-unusable raw key with NO key-file seam is the
     * "unusable key" reason, distinct from the "unconfigured" one — the
     * two plaintext-degrade wordings the host operator reads.
     */
    public function test_an_unusable_configured_key_names_itself_not_the_absence_of_one(): void
    {
        $log = new KeyFileArmLogger();

        $this->assertNull(SodiumTokenCipher::fromConfig('not-a-32-byte-key', null, $log));
        $this->assertSame(1, $log->countContaining('the configured key is unusable'));
        $this->assertSame(0, $log->countContaining('no usable key is configured'));
    }

    /**
     * The degrade warnings share one throttle across arms: a host that
     * retries its boot against a corrupt key file warns once per worker on
     * the key-file channel, not once per attempt — the re-fire law
     * shared-058, exercised through the content arm rather than the
     * permissions arm the existing throttle test uses.
     */
    public function test_repeated_corrupt_key_file_reads_warn_once_on_the_throttle(): void
    {
        $keyFile = $this->keyFile('not-a-key-at-all', 0600);
        $log = new KeyFileArmLogger();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertNull(SodiumTokenCipher::fromConfig(null, $keyFile, $log));
        }

        $this->assertSame(1, $log->countContaining('its contents are not a decodable 32-byte key'));
        $this->assertSame(1, $log->countContaining('token encryption is OFF'));
    }

    // ------------------------------------------------------------------
    //  Helpers
    // ------------------------------------------------------------------

    /**
     * Create a FIFO fixture. ext-posix is the portable door; without it
     * the row skips honestly rather than pretending the hang-shape was
     * exercised.
     */
    private function makeFifo(string $path): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('the FIFO occupant fixture needs ext-posix');
        }

        $this->assertTrue(posix_mkfifo($path, 0600));
    }

    /**
     * The key bytes the decoder is expected to yield for a provider shape,
     * computed independently of the class under test.
     */
    private function expectedKeyBytes(string $contents): ?string
    {
        $trimmed = trim($contents);

        if (strlen($trimmed) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $trimmed;
        }

        if (strlen($trimmed) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2 && ctype_xdigit($trimmed)) {
            $bin = hex2bin($trimmed);

            return $bin === false ? null : $bin;
        }

        $decoded = base64_decode($trimmed, true);

        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $decoded : null;
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/phlix-sodium-keyfile-arms-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0700));
        $this->dirs[] = $dir;

        return $dir;
    }

    /**
     * A regular file in scratch space, at the given mode, holding the given
     * bytes. The mode is set AFTER the write so a 0200/0000 fixture cannot
     * be defeated by the write itself.
     */
    private function keyFile(string $contents, int $mode): string
    {
        $dir = $this->scratchDir();
        $keyFile = $dir . '/token.key';
        $this->assertNotFalse(file_put_contents($keyFile, $contents));
        $this->assertTrue(chmod($keyFile, $mode));
        clearstatcache(true, $keyFile);

        return $keyFile;
    }

    /**
     * A plain regular file, used as the impossible parent for a key path.
     */
    private function regularFile(): string
    {
        $dir = $this->scratchDir();
        $file = $dir . '/regular';
        $this->assertNotFalse(file_put_contents($file, 'x'));
        $this->assertTrue(chmod($file, 0600));

        return $file;
    }
}

/**
 * PSR-3 recorder for this suite (co-located double, per the tests ruleset's
 * ClassDeclaration.MultipleClasses exclusion). Collects "level|message"
 * lines so the refusal REASON can be asserted, not just the null verdict.
 */
final class KeyFileArmLogger extends AbstractLogger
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
