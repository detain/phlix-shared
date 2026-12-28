<?php

/**
 * Trusted Proxy Resolver CIDR Boundary Arms.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Http;

use Phlix\Shared\Http\TrustedProxyResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * shared-036 / S-shared-026 — the CIDR compare, boundary by boundary.
 *
 * The existing 28-row provider in `TrustedProxyResolverTest` pins the
 * family-collapse law (shared-054) and a handful of interior hits and
 * misses. The BOUNDARY arms of the same function — the ones where the
 * prefix falls inside a byte rather than on a byte line, where the width
 * guard decides, where the digits are malformed, where the raw-equality
 * fallback is the only arm left — were never executed. Those are exactly
 * the arms a trusted-proxy list lives or dies by: a /17 whose remainder
 * bit lands on the wrong byte silently trusts a whole extra /1, and a
 * bounds guard that goes missing silently trusts NOTHING (the r1-major
 * shape the fix round already produced once here).
 *
 * What this suite pins, in the order the function runs:
 *
 *  - the byte-line boundaries (/8, /9, /16, /17, /24, /31, /32) on both
 *    sides of the line, including the interior-bit boundaries /1 and /17
 *    where `intdiv()` and the remainder mask must agree;
 *  - the IPv6 boundaries (/32, /63, /64, /96, /121, /128), again on both
 *    sides, so a mask computed off-by-one shows up as a hit on the first
 *    address of the next block;
 *  - the width guard: bits above `strlen(bytes) * 8` refuse, and the
 *    saturation of a monstrous digit run into `PHP_INT_MAX` lands on
 *    that same arm (the lower guard `$bits < 0` is UNREACHABLE through
 *    the public seam — `ctype_digit()` has already refused every sign,
 *    which is what the sign rows below prove);
 *  - the malformed-range arms: empty range, empty subnet, non-ASCII
 *    digits, a padded BITS field (refused) versus a padded SUBNET field
 *    (trimmed and accepted) — the asymmetry is real and now pinned;
 *  - the raw-equality fallback for values neither side can canonicalize;
 *  - the mapped re-base at its own boundary: /95 compares raw bytes,
 *    /96 re-bases to v4 semantics, so one bit of prefix difference flips
 *    the family the range means.
 *
 * Tests-only; zero src/ change, zero cascade.
 *
 * @package Phlix\Shared\Tests\Http
 */
#[CoversClass(TrustedProxyResolver::class)]
final class TrustedProxyResolverCidrBoundaryArmsTest extends TestCase
{
    /**
     * Prefix boundaries on both sides of the line, IPv4 and IPv6.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function boundaryCases(): array
    {
        return [
            // /8 — the byte line: 10/8 ends at 10.255.255.255.
            'v4 /8 last of block' => ['10.255.255.255', '10.0.0.0/8', true],
            'v4 /8 first of next' => ['11.0.0.0', '10.0.0.0/8', false],
            // /9 — one bit INTO the second byte: the block is
            // 10.0.0.0-10.127.255.255, so 127 and 128 are the pair.
            'v4 /9 last of block' => ['10.127.255.255', '10.0.0.0/9', true],
            'v4 /9 first of next' => ['10.128.0.0', '10.0.0.0/9', false],
            // /1 — the top bit of the first byte.
            'v4 /1 low half' => ['127.255.255.255', '10.0.0.0/1', true],
            'v4 /1 high half' => ['128.0.0.1', '10.0.0.0/1', false],
            // /16 and /17 — the same second byte, one bit apart.
            'v4 /16 last of block' => ['192.168.255.255', '192.168.0.0/16', true],
            'v4 /16 first of next' => ['192.169.0.0', '192.168.0.0/16', false],
            'v4 /17 last of block' => ['10.0.127.255', '10.0.0.0/17', true],
            'v4 /17 first of next' => ['10.0.128.0', '10.0.0.0/17', false],
            // /24 and /25 — third-byte boundary, the shape nginx uses.
            'v4 /24 last of block' => ['192.168.10.255', '192.168.10.0/24', true],
            'v4 /24 first of next' => ['192.168.11.0', '192.168.10.0/24', false],
            'v4 /25 last of block' => ['192.168.10.127', '192.168.10.0/25', true],
            'v4 /25 first of next' => ['192.168.10.128', '192.168.10.0/25', false],
            // /31 — the point-to-point pair, and the neighbour above it.
            'v4 /31 low of pair' => ['10.0.0.0', '10.0.0.0/31', true],
            'v4 /31 high of pair' => ['10.0.0.1', '10.0.0.0/31', true],
            'v4 /31 next block' => ['10.0.0.2', '10.0.0.0/31', false],
            'v4 /31 second pair' => ['10.0.0.3', '10.0.0.2/31', true],
            // /32 — the width line: exact, and one off.
            'v4 /32 exact' => ['10.0.0.5', '10.0.0.5/32', true],
            'v4 /32 one off' => ['10.0.0.5', '10.0.0.6/32', false],
            'v4 /32 network address' => ['10.0.0.1', '10.0.0.0/32', false],
            // /0 — every v4 address, including the extremes.
            'v4 /0 network address' => ['0.0.0.0', '0.0.0.0/0', true],
            'v4 /0 broadcast address' => ['255.255.255.255', '0.0.0.0/0', true],

            // IPv6 byte lines and interior bits.
            'v6 /32 last of block' => ['2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', '2001:db8::/32', true],
            'v6 /32 first of next' => ['2001:db9::', '2001:db8::/32', false],
            'v6 /64 last of block' => ['fe80::ffff:ffff:ffff:ffff', 'fe80::/64', true],
            'v6 /64 first of next' => ['fe80:0:0:1::', 'fe80::/64', false],
            // /63 — one bit INTO the fourth group's low byte: the block is
            // fe80:0:0:0 - fe80:0:0:1, so the fifth group's `1` is the line.
            'v6 /63 last of block' => ['fe80:0:0:1:ffff:ffff:ffff:ffff', 'fe80::/63', true],
            'v6 /63 first of next' => ['fe80:0:0:2::', 'fe80::/63', false],
            // /121 — remainder bits in the final byte.
            'v6 /121 last of block' => ['2001:db8::7f', '2001:db8::/121', true],
            'v6 /121 first of next' => ['2001:db8::80', '2001:db8::/121', false],
            // /128 — the width line for v6.
            'v6 /128 exact' => ['2001:db8::1', '2001:db8::1/128', true],
            'v6 /128 one off' => ['2001:db8::1', '2001:db8::2/128', false],
            'v6 /0 every v6' => ['2001:db8::1', '::/0', true],
            'v6 /0 loopback' => ['::', '::/0', true],
        ];
    }

    #[DataProvider('boundaryCases')]
    public function test_prefix_boundaries_match_on_the_inside_and_refuse_on_the_outside(
        string $ip,
        string $range,
        bool $expected
    ): void {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * The width guard: a prefix cannot exceed the family the SUBNET is
     * written in. This is the arm the r1-major fix round turned on — a
     * v6-scale prefix on a collapsed 4-byte subnet tripped it and silently
     * trusted nothing — so both the in-bounds line and the first
     * out-of-bounds step are pinned, for each family.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function widthGuardCases(): array
    {
        return [
            'v4 at its width line' => ['10.0.0.5', '10.0.0.5/32', true],
            'v4 one past its width' => ['10.0.0.5', '10.0.0.0/33', false],
            'v4 far past its width' => ['10.0.0.5', '10.0.0.0/256', false],
            'v4 at 255 (one past 32, still a byte)' => ['10.0.0.5', '10.0.0.5/255', false],
            'v6 at its width line' => ['2001:db8::1', '2001:db8::1/128', true],
            'v6 one past its width' => ['2001:db8::1', '2001:db8::/129', false],
            'v6 with a v4-scale prefix' => ['2001:db8::1', '2001:db8::/33', true],
        ];
    }

    #[DataProvider('widthGuardCases')]
    public function test_the_prefix_width_guard_is_the_subnets_own_family(
        string $ip,
        string $range,
        bool $expected
    ): void {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * A digit run too long for the platform int saturates to
     * `PHP_INT_MAX` rather than wrapping negative, so it lands on the
     * upper bound of the width guard for BOTH families. Pinned because a
     * future `(int)` removal or a `filter_var` rewrite would silently
     * change which arm answers.
     *
     * @return array<string, array{string, string}>
     */
    public static function saturatingPrefixCases(): array
    {
        return [
            'v4 saturating prefix' => ['10.0.0.5', '10.0.0.0/999999999999999999999'],
            'v6 saturating prefix' => ['2001:db8::1', '2001:db8::/999999999999999999999'],
        ];
    }

    #[DataProvider('saturatingPrefixCases')]
    public function test_a_saturating_prefix_refuses_on_the_width_guard(string $ip, string $range): void
    {
        self::assertFalse(TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * The lower half of the width guard, `$bits < 0`, is UNREACHABLE
     * through the public seam: `ctype_digit()` refuses every spelling of
     * a negative number before the cast happens (it is ASCII-digits-only,
     * so signs, spaces, decimal points, exponents and non-ASCII digits
     * all fail). Each row is the proof that no input can drive the
     * counter negative — the guard is defence in depth, not a live arm.
     *
     * (A trailing space is NOT one of these rows: the whole range is
     * trimmed before it is split, so `10.0.0.0/8 ` is a well-formed /8 —
     * pinned in the trim-asymmetry test below.)
     *
     * @return array<string, array{string}>
     */
    public static function unreachableNegativePrefixSpellings(): array
    {
        return [
            'minus one' => ['10.0.0.0/-1'],
            'plus eight' => ['10.0.0.0/+8'],
            'space then eight' => ['10.0.0.0/ 8'],
            'float spelling' => ['10.0.0.0/8.0'],
            'exponent' => ['10.0.0.0/8e0'],
            'hex' => ['10.0.0.0/0x8'],
            'arabic-indic digit' => ['10.0.0.0/٩'],
            'full-width digit' => ['10.0.0.0/８'],
            'empty prefix' => ['10.0.0.0/'],
            'double suffix' => ['10.0.0.0/8/8'],
        ];
    }

    #[DataProvider('unreachableNegativePrefixSpellings')]
    public function test_no_spelling_of_a_prefix_reaches_the_negative_arm(string $range): void
    {
        self::assertFalse(
            TrustedProxyResolver::ipMatches('10.0.0.5', $range),
            $range . ' must refuse at the digit gate or the width guard, never match',
        );
    }

    /**
     * A leading zero is still a digit run, so `/08` is a valid /8 — the
     * gate is syntactic, not a strict canonical-form check.
     */
    public function test_a_zero_padded_prefix_is_still_its_number(): void
    {
        self::assertTrue(TrustedProxyResolver::ipMatches('10.0.0.5', '10.0.0.0/08'));
        self::assertFalse(TrustedProxyResolver::ipMatches('11.0.0.5', '10.0.0.0/08'));
    }

    /**
     * The trim asymmetry, pinned from both sides: the WHOLE range is
     * trimmed before it is split and the SUBNET field is trimmed again
     * before it is parsed, but the BITS field never is. A host that
     * writes `'10.0.0.0 /8'` or `'10.0.0.0/8 '` gets a working range; one
     * that writes `'10.0.0.0/ 8'` gets nothing. Both behaviours are the
     * shipped law and neither may "drift" into the other without a ruling.
     */
    public function test_a_padded_subnet_field_is_trimmed_while_a_padded_prefix_is_not(): void
    {
        self::assertTrue(TrustedProxyResolver::ipMatches('10.0.0.5', '10.0.0.0 /8'));
        self::assertTrue(TrustedProxyResolver::ipMatches('10.0.0.5', ' 10.0.0.0/8'));
        self::assertTrue(TrustedProxyResolver::ipMatches('10.0.0.5', '10.0.0.0/8 '));
        self::assertFalse(TrustedProxyResolver::ipMatches('10.0.0.5', '10.0.0.0/ 8'));
    }

    /**
     * The empty-range arms: a blank entry (what `explode(',')` leaves
     * behind when a trusted-proxy list has a trailing comma and the
     * reader did not filter) refuses before any parsing, and a range that
     * is only a slash refuses on its empty subnet side.
     *
     * @return array<string, array{string}>
     */
    public static function emptyRangeCases(): array
    {
        return [
            'empty string' => [''],
            'spaces only' => ['   '],
            'tab only' => ["\t"],
            'slash only' => ['/'],
            'slash and bits' => ['/8'],
            'space slash bits' => [' /8'],
        ];
    }

    #[DataProvider('emptyRangeCases')]
    public function test_an_empty_or_headless_range_matches_nothing(string $range): void
    {
        self::assertFalse(TrustedProxyResolver::ipMatches('10.0.0.5', $range));
        self::assertFalse(TrustedProxyResolver::ipMatches('127.0.0.1', $range));
    }

    /**
     * An unparseable SUBNET on the CIDR arm refuses — it does NOT fall
     * back to the raw string-equality arm, which only exists on the
     * no-slash form. `not-a-subnet/8` must never match a literal
     * `not-a-subnet/8` address either, so the pair is pinned together.
     */
    public function test_an_unparseable_subnet_refuses_without_the_equality_fallback(): void
    {
        self::assertFalse(TrustedProxyResolver::ipMatches('10.0.0.5', 'not-a-subnet/8'));
        self::assertFalse(TrustedProxyResolver::ipMatches('not-a-subnet', 'not-a-subnet/8'));
        self::assertFalse(TrustedProxyResolver::ipMatches('garbage', 'garbage/8'));
    }

    /**
     * The raw string-equality fallback: when EITHER side cannot be
     * canonicalized, the no-slash arm compares the trimmed literals. That
     * is what keeps a malformed range matching only its identical string
     * (and nothing else), which is the fail-closed half of the gate.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function equalityFallbackCases(): array
    {
        return [
            'both malformed, identical' => ['garbage', 'garbage', true],
            'both malformed, different' => ['garbage', 'other', false],
            'malformed ip, valid range' => ['garbage', '10.0.0.5', false],
            'valid ip, malformed range' => ['10.0.0.5', 'garbage', false],
            'valid ip, empty range' => ['10.0.0.5', '', false],
            'malformed twins with padding' => [' garbage ', 'garbage', true],
            'one side has a colon' => ['10.0.0.5:80', '10.0.0.5:80', true],
            'a port-bearing ip never canonicalizes' => ['10.0.0.5:80', '10.0.0.5', false],
            'v4 against a v6 literal' => ['10.0.0.1', '::1', false],
            'v6 spelling variants still canonicalize' => ['2001:0DB8::1', '2001:db8::1', true],
        ];
    }

    #[DataProvider('equalityFallbackCases')]
    public function test_the_equality_fallback_only_ever_matches_the_identical_literal(
        string $ip,
        string $range,
        bool $expected
    ): void {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * An address that carries a slash on the IP side is never split: the
     * whole string goes to `inet_pton()`, which refuses it, so a
     * self-CIDRed candidate matches nothing — not even its own block.
     */
    public function test_a_slash_bearing_candidate_address_is_never_split(): void
    {
        self::assertFalse(TrustedProxyResolver::ipMatches('10.0.0.5/8', '10.0.0.0/8'));
        self::assertFalse(TrustedProxyResolver::ipMatches('10.0.0.5/32', '10.0.0.5/32'));
    }

    /**
     * The mapped re-base boundary, one bit apart: a v4-mapped subnet at
     * /96 or deeper is v4 semantics at IPv6 scale (prefix re-based by
     * -96), while /95 and shallower compares RAW bytes. So the same v4
     * candidate is inside a /96 and outside a /95 of the identical
     * mapped subnet — the single most load-bearing bit in the function.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function mappedRebaseBoundaryCases(): array
    {
        return [
            // /95: raw 16-byte compare, so a pure v4 candidate is out.
            'v4 candidate vs mapped /95' => ['10.0.0.5', '::ffff:0:0/95', false],
            'mapped candidate vs mapped /95' => ['::ffff:10.0.0.5', '::ffff:0:0/95', true],
            // /96: re-based to /0 — every v4 is in, whatever the embedded
            // quad of the subnet says (the block is the whole mapped space).
            'v4 candidate vs mapped /96' => ['10.0.0.5', '::ffff:0:0/96', true],
            'other v4 vs mapped /96' => ['11.0.0.5', '::ffff:10.0.0.0/96', true],
            'mapped candidate vs mapped /96' => ['::ffff:11.0.0.5', '::ffff:10.0.0.0/96', true],
            'v6 candidate vs mapped /96' => ['2001:db8::1', '::ffff:0:0/96', false],
            // /97 and /104: re-based to v4 /1 and /8 of the embedded quad —
            // so the discriminating byte is the FIRST one, not the second.
            'v4 inside mapped /97' => ['10.0.0.1', '::ffff:10.0.0.0/97', true],
            'v4 outside mapped /97' => ['128.0.0.1', '::ffff:10.0.0.0/97', false],
            'v4 inside mapped /104' => ['10.99.99.99', '::ffff:10.0.0.0/104', true],
            'v4 outside mapped /104' => ['11.0.0.5', '::ffff:10.0.0.0/104', false],
            // /128: re-based to an exact /32 quad compare.
            'v4 exact mapped /128' => ['10.0.0.5', '::ffff:10.0.0.5/128', true],
            'v4 off by one mapped /128' => ['10.0.0.5', '::ffff:10.0.0.6/128', false],
            // Shallow mapped subnets (bits < 96) never re-base: they are
            // genuine v6 ranges and a pure v4 address is not in them.
            'v4 vs mapped /8' => ['10.0.0.5', '::ffff:10.0.0.0/8', false],
            'mapped vs mapped /8' => ['::ffff:10.0.0.5', '::ffff:10.0.0.0/8', true],
        ];
    }

    #[DataProvider('mappedRebaseBoundaryCases')]
    public function test_the_mapped_re_base_flips_exactly_at_prefix_96(string $ip, string $range, bool $expected): void
    {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * The mapped detector reads the two bytes at offset 10, not "starts
     * with ::ff": `::fffe:` is one bit away and is NOT a mapped form, so
     * it compares as raw IPv6 and refuses a mapped candidate at /96.
     */
    public function test_the_mapped_detector_is_byte_exact_at_offset_ten(): void
    {
        self::assertTrue(TrustedProxyResolver::ipMatches('::ffff:10.0.0.5', '::ffff:0:0/96'));
        self::assertFalse(TrustedProxyResolver::ipMatches('::ffff:10.0.0.5', '::fffe:10.0.0.0/96'));
        self::assertTrue(TrustedProxyResolver::ipMatches('::fffe:10.0.0.5', '::fffe:10.0.0.0/96'));
    }

    /**
     * /0 means "every address OF THIS FAMILY", not "every address": the
     * family compare runs before the zero-bit short-circuit can help, so
     * a v6 candidate never lands in a v4 /0 and vice versa. The existing
     * suite pins `::ffff:1.2.3.4` inside `::/0`; the cross-family
     * refusals below are the other half of that law.
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function wholeSpaceCases(): array
    {
        return [
            'v4 in v4 /0' => ['203.0.113.7', '0.0.0.0/0', true],
            'v6 in v4 /0' => ['::1', '0.0.0.0/0', false],
            'mapped in v4 /0' => ['::ffff:1.2.3.4', '0.0.0.0/0', true],
            'v6 in v6 /0' => ['2001:db8::1', '::/0', true],
            'v4 in v6 /0' => ['10.0.0.1', '::/0', false],
            'garbage in v4 /0' => ['garbage', '0.0.0.0/0', false],
        ];
    }

    #[DataProvider('wholeSpaceCases')]
    public function test_a_zero_length_prefix_still_respects_the_family(string $ip, string $range, bool $expected): void
    {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    /**
     * The consumer-side consequence, executed through the public door: a
     * peer on the last address of a configured block is trusted and walks
     * the XFF chain, while the first address of the next block is not.
     * The two rows differ by one bit of the configured prefix and by
     * whether a client IP can be spoofed at all, which is why the
     * boundary arms above are load-bearing rather than academic.
     */
    public function test_the_boundary_decides_whether_forwarding_headers_are_read(): void
    {
        $resolver = new TrustedProxyResolver(['192.168.10.0/24']);

        self::assertSame(
            '203.0.113.99',
            $resolver->resolve('192.168.10.255', '203.0.113.99', null),
            'the last address of the block is a trusted proxy',
        );
        self::assertSame(
            '192.168.11.0',
            $resolver->resolve('192.168.11.0', '203.0.113.99', null),
            'the first address past the block is a stranger: the peer wins, headers ignored',
        );
    }

    /**
     * And the same one-bit law for the interior case: a /25 host that
     * straddles the line is inside or outside the trust set depending on
     * the remainder mask alone.
     */
    public function test_the_remainder_mask_decides_a_straddling_block(): void
    {
        $resolver = new TrustedProxyResolver(['192.168.10.0/25']);

        self::assertSame(
            '203.0.113.1',
            $resolver->resolve('192.168.10.127', '203.0.113.1', null),
            'the last inside address walks the chain',
        );
        self::assertSame(
            '192.168.10.128',
            $resolver->resolve('192.168.10.128', '203.0.113.1', null),
            'the first outside address does not',
        );
    }
}
