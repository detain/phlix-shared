<?php

declare(strict_types=1);

namespace Phlix\Shared\Tests\Http;

use Phlix\Shared\Http\TrustedProxyResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * TrustedProxyResolver Test.
 *
 * Ported from the estate twins' suites, byte-identical modulo namespace
 * (diff proven): phlix-server `tests/Unit/Common/Http/TrustedProxyResolverTest.php`
 * + phlix-hub `tests/Unit/Common/Http/TrustedProxyResolverTest.php` — 12
 * case methods + a 13-row CIDR data provider, case-name census EQUAL on both
 * hosts. SV-4.15 HIGH lineage: trusted-proxy-aware client-IP resolution for
 * spoof-resistant rate-limit keys.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
#[CoversClass(TrustedProxyResolver::class)]
final class TrustedProxyResolverTest extends TestCase
{
    /**
     * A direct (untrusted) peer: forwarding headers are attacker-controlled and
     * MUST be ignored — the peer address wins.
     */
    public function testUntrustedPeerIgnoresForwardingHeaders(): void
    {
        $resolver = new TrustedProxyResolver(); // default: loopback only

        self::assertSame(
            '198.51.100.10',
            $resolver->resolve('198.51.100.10', '1.2.3.4, 5.6.7.8', '9.9.9.9'),
        );
    }

    /**
     * The shipped topology: loopback proxy peer, XFF = `<forged>, <real client>`
     * (nginx appends `$remote_addr`). The rightmost untrusted entry is the client.
     */
    public function testLoopbackPeerReturnsRightmostUntrustedXffEntry(): void
    {
        $resolver = new TrustedProxyResolver();

        self::assertSame(
            '203.0.113.9',
            $resolver->resolve('127.0.0.1', '198.51.100.66, 203.0.113.9', null),
        );
    }

    /**
     * A forged leftmost value cannot mint a fresh bucket: distinct forged prefixes
     * with the same appended real client resolve to the SAME address.
     */
    public function testForgedLeftmostDoesNotChangeResolution(): void
    {
        $resolver = new TrustedProxyResolver();

        $a = $resolver->resolve('127.0.0.1', '1.1.1.1, 203.0.113.50', null);
        $b = $resolver->resolve('127.0.0.1', '9.9.9.9, 203.0.113.50', null);
        $c = $resolver->resolve('127.0.0.1', 'garbage-not-ip, 203.0.113.50', null);

        self::assertSame('203.0.113.50', $a);
        self::assertSame($a, $b);
        self::assertSame($a, $c);
    }

    /**
     * A trusted-proxy hop appearing in the chain is skipped right-to-left.
     */
    public function testTrustedHopInChainIsSkipped(): void
    {
        $resolver = new TrustedProxyResolver(['127.0.0.0/8', '10.0.0.0/8']);

        // client(203.0.113.7) -> trusted 10.0.0.2 -> loopback peer.
        self::assertSame(
            '203.0.113.7',
            $resolver->resolve('127.0.0.1', '203.0.113.7, 10.0.0.2', null),
        );
    }

    /**
     * When XFF is absent, the proxy-set X-Real-IP (overwritten by nginx, not
     * client-spoofable) is used.
     */
    public function testFallsBackToXRealIpWhenXffAbsent(): void
    {
        $resolver = new TrustedProxyResolver();

        self::assertSame(
            '203.0.113.20',
            $resolver->resolve('127.0.0.1', null, '203.0.113.20'),
        );
    }

    /**
     * When XFF has only trusted hops and X-Real-IP is absent, the peer is used.
     */
    public function testFallsBackToPeerWhenNoUntrustedSource(): void
    {
        $resolver = new TrustedProxyResolver();

        self::assertSame(
            '127.0.0.1',
            $resolver->resolve('127.0.0.1', '127.0.0.1', null),
        );
    }

    /**
     * Key-length safety: a malformed/oversized forwarded value can never produce a
     * value longer than the IPv6 max (45 chars), protecting the VARCHAR(191) PK.
     */
    public function testMalformedOrOversizedValueCannotOverflow(): void
    {
        $resolver = new TrustedProxyResolver();

        // Oversized non-IP XFF entry with a loopback peer -> falls back to peer.
        $resolved = $resolver->resolve('127.0.0.1', str_repeat('B', 4000), null);
        self::assertSame('127.0.0.1', $resolved);
        self::assertLessThanOrEqual(45, strlen($resolved));

        // Even a malformed PEER is hard-truncated to <=45 chars.
        $peer = $resolver->resolve(str_repeat('Z', 4000), null, null);
        self::assertLessThanOrEqual(45, strlen($peer));
    }

    /**
     * IPv6 clients resolve correctly through a loopback (`::1`) proxy.
     */
    public function testIpv6ClientThroughLoopbackProxy(): void
    {
        $resolver = new TrustedProxyResolver();

        self::assertSame(
            '2001:db8::42',
            $resolver->resolve('::1', 'dead::beef, 2001:db8::42', null),
        );
    }

    /**
     * S-shared-038 (shared-054): every resolved address is the `inet_pton()`
     * round-trip, so spelling variants of one client land in ONE rate-limit
     * bucket instead of one bucket per spelling.
     */
    public function testIpv6SpellingVariantsCanonicalizeToOneAddress(): void
    {
        $resolver = new TrustedProxyResolver();

        self::assertSame(
            '2001:db8::42',
            $resolver->resolve('127.0.0.1', '2001:0DB8:0000:0000:0000:0000:0000:0042', null),
        );
        self::assertSame(
            '2001:db8::42',
            $resolver->resolve('127.0.0.1', '2001:db8:0:0:0:0:0:42', null),
        );
    }

    /**
     * S-shared-038 (shared-054): a v4-mapped `::ffff:a.b.c.d` client compares
     * as its embedded IPv4 — here it canonicalizes to the dotted quad, and a
     * v4-mapped LOOPBACK peer is trusted (the mapped-chain miss the finding
     * names) instead of failing the family compare.
     */
    public function testV4MappedAddressesCompareAsIpv4(): void
    {
        $resolver = new TrustedProxyResolver();

        // Mapped client spelling canonicalizes to v4.
        self::assertSame(
            '203.0.113.9',
            $resolver->resolve('127.0.0.1', '::ffff:203.0.113.9', null),
        );

        // Mapped loopback peer is trusted: the XFF walk runs.
        self::assertSame(
            '203.0.113.7',
            $resolver->resolve('::ffff:127.0.0.1', '203.0.113.7', null),
        );
    }

    public function testCustomCidrTrustedProxy(): void
    {
        $resolver = new TrustedProxyResolver(['192.168.10.0/24']);

        // Peer inside the trusted CIDR -> walk XFF -> real client.
        self::assertSame(
            '203.0.113.99',
            $resolver->resolve('192.168.10.5', '203.0.113.99', null),
        );

        // Peer outside the CIDR -> direct -> ignore XFF.
        self::assertSame(
            '203.0.113.1',
            $resolver->resolve('203.0.113.1', '203.0.113.99', null),
        );
    }

    /**
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    public static function cidrCases(): array
    {
        return [
            ['10.0.0.5', '10.0.0.0/8', true],
            ['11.0.0.5', '10.0.0.0/8', false],
            ['192.168.1.50', '192.168.1.0/24', true],
            ['192.168.2.50', '192.168.1.0/24', false],
            ['127.0.0.1', '127.0.0.0/8', true],
            ['127.0.0.1', '127.0.0.1', true],
            ['127.0.0.2', '127.0.0.1', false],
            ['::1', '::1/128', true],
            ['2001:db8::1', '2001:db8::/32', true],
            ['2001:db9::1', '2001:db8::/32', false],
            // Mismatched families never match.
            ['10.0.0.1', '::1/128', false],
            ['::1', '10.0.0.0/8', false],
            // Malformed range -> no match.
            ['10.0.0.1', '10.0.0.0/notaninteger', false],
            // S-shared-038 (shared-054): v4-mapped ::ffff:a.b.c.d compares as v4.
            ['::ffff:10.0.0.5', '10.0.0.0/8', true],
            ['::ffff:11.0.0.5', '10.0.0.0/8', false],
            ['127.0.0.1', '::ffff:127.0.0.1', true],
            // S-shared-038 (shared-054): spelling variants canonicalize first.
            ['2001:0DB8:0:0:0:0:0:1', '2001:db8::/32', true],
            ['2001:0DB8::1', '2001:db8::1', true],
            // S-shared-038 fix round 1 (r1 major): a v4-mapped RANGE keeps its
            // IPv6-scale semantics — the canonical RFC 4291 §2.5.5.2 block must
            // trust the mapped space, not collapse to a 4-byte subnet whose /96
            // trips the v4 bounds guard and silently matches nothing.
            ['::ffff:10.0.0.5', '::ffff:0:0/96', true],
            ['::ffff:10.0.0.5', '::ffff:10.0.0.0/120', true],
            ['::ffff:11.0.0.5', '::ffff:10.0.0.0/120', false],
            ['::ffff:1.2.3.4', '::/0', true],
            // Cross-family: a v4 address against a mapped subnet re-bases the
            // prefix to v4 scale (mapped compares as v4 in both directions).
            ['10.0.0.5', '::ffff:0:0/96', true],
            ['10.0.0.5', '::ffff:10.0.0.0/120', true],
            ['10.0.0.5', '::ffff:0:0/64', false],
            // A genuine v6 address is NOT in the mapped block.
            ['2001:db8::1', '::ffff:0:0/96', false],
        ];
    }

    #[DataProvider('cidrCases')]
    public function testIpMatches(string $ip, string $range, bool $expected): void
    {
        self::assertSame($expected, TrustedProxyResolver::ipMatches($ip, $range));
    }

    public function testConfiguredProxiesDefaultsToLoopback(): void
    {
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES');

        try {
            self::assertSame(
                TrustedProxyResolver::DEFAULT_TRUSTED_PROXIES,
                TrustedProxyResolver::configuredProxies(),
            );
        } finally {
            if ($saved !== false) {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
        }
    }

    public function testConfiguredProxiesParsesEnv(): void
    {
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES= 10.0.0.0/8 , 192.168.0.0/16 ,');

        try {
            self::assertSame(
                ['10.0.0.0/8', '192.168.0.0/16'],
                TrustedProxyResolver::configuredProxies(),
            );
        } finally {
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
        }
    }

    /**
     * S-shared-038 (shared-074): the knob is read through EnvConfig, whose
     * empty-vs-unset law treats a SET-BUT-EMPTY `TRUSTED_PROXIES=""` exactly
     * like an unset one — the loopback default, never an empty trust list
     * (which would trust nothing at all and silently change proxy posture).
     */
    public function testConfiguredProxiesTreatsEmptyEnvAsUnset(): void
    {
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=');

        try {
            self::assertSame(
                TrustedProxyResolver::DEFAULT_TRUSTED_PROXIES,
                TrustedProxyResolver::configuredProxies(),
            );
        } finally {
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
        }
    }

    /**
     * S-shared-038 (shared-074): whitespace-only is empty too (the trim law).
     */
    public function testConfiguredProxiesTreatsWhitespaceEnvAsUnset(): void
    {
        $saved = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=   ');

        try {
            self::assertSame(
                TrustedProxyResolver::DEFAULT_TRUSTED_PROXIES,
                TrustedProxyResolver::configuredProxies(),
            );
        } finally {
            if ($saved === false) {
                putenv('TRUSTED_PROXIES');
            } else {
                putenv('TRUSTED_PROXIES=' . $saved);
            }
        }
    }
}
