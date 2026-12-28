<?php

/**
 * TrustedProxyResolver.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Http;

use Phlix\Shared\Support\EnvConfig;

/**
 * Trusted-proxy-aware client-IP resolver (SV-4.15 HIGH fix) — v0.57 leg 0.10 M-19.
 *
 * Lifted verbatim from the estate twins — phlix-server
 * `src/Common/Http/TrustedProxyResolver.php` and phlix-hub
 * `src/Common/Http/TrustedProxyResolver.php`, exact copies modulo
 * namespace/prose and one psalm suppression line (the hub's, kept here), so
 * both hosts' observable behavior is pinned by construction; their suites are
 * byte-ident apart from the namespace and port as one shared characterization.
 *
 * Since S-shared-038 this copy is AHEAD of the twins on two points
 * (findings shared-054, shared-074): every resolved address and every
 * `ipMatches()` comparison is canonicalized through an `inet_pton()`
 * round-trip (v4-mapped `::ffff:a.b.c.d` compares as its embedded IPv4),
 * and the `TRUSTED_PROXIES` knob is read through {@see EnvConfig}. Canonical
 * spellings behave exactly as before — the change is on exotic spellings only
 * — so the twins' characterization stays green; the server/hub proxy posture
 * note lands with the consumer adoption wave that adopts THIS file.
 *
 * Every IP-keyed rate limiter (register / refresh / jwks / WebAuthn IP-fallback /
 * WS-connect) needs the REAL client address, not one an attacker can forge. The
 * naive "leftmost `X-Forwarded-For` entry" is fully client-controlled: the shipped
 * nginx front sets `X-Forwarded-For $proxy_add_x_forwarded_for` (which APPENDS the
 * connecting address to whatever the client sent), so a forged leftmost value
 * survives and every request lands in a fresh rate-limit bucket — defeating the
 * limiter entirely.
 *
 * This resolver derives the client IP from a TRUSTED chain instead:
 *
 * 1. If the direct TCP peer (`$remoteIp`) is NOT a trusted proxy, the forwarding
 *    headers are attacker-controlled and are IGNORED — the peer address is used.
 *    This is the safe default when Phlix is exposed directly (dev / misconfig).
 * 2. If the peer IS a trusted proxy, `X-Forwarded-For` is walked RIGHT-TO-LEFT,
 *    skipping entries that are themselves trusted proxies. The first untrusted,
 *    well-formed IP is the real client (the address the edge proxy observed and
 *    appended). Any client-forged values sit to the LEFT of the appended hop and
 *    are never reached.
 * 3. If no untrusted XFF hop is present, the proxy-set `X-Real-IP` (nginx
 *    overwrites it with `$remote_addr`, so it is not client-spoofable) is used.
 * 4. Failing all of that, the sanitised peer address is returned.
 *
 * ## Deployment contract (why the default is loopback-only)
 *
 * The shipped reverse proxies front Phlix over loopback — nginx →
 * `127.0.0.1:8080`, HAProxy → `127.0.0.1:8097` — so the peer Phlix observes is
 * always `127.0.0.1`, and the edge proxy appends the real client as the RIGHTMOST
 * XFF entry. The default trusted set is therefore LOOPBACK ONLY. Adding RFC1918
 * ranges by default would be actively wrong for this topology: a client on the
 * same LAN (e.g. `192.168.1.50`) would be treated as a proxy, skipped, and the
 * NEXT-left (client-forged) XFF entry would be trusted instead — reopening the
 * spoof. When a NON-loopback proxy fronts the server, add its address/CIDR via the
 * bare `TRUSTED_PROXIES` env (comma-separated IPs and/or CIDRs).
 *
 * The resolver ALWAYS returns a value validated as a well-formed IP (≤45 chars for
 * IPv6), or a hard-truncated fallback, so a forged/oversized header can never
 * produce a key longer than the `rate_limit_buckets.rate_key` VARCHAR(191) PK.
 *
 * ADOPTION STATUS — INERT (PENDING consumer adoption): `Phlix\Shared\Http`
 * has zero imports in the committed phlix-server and phlix-hub `src/` trees
 * (greps verified at this pass, 2026-11-27). Both hosts still resolve through
 * their OWN copies — server `src/Common/Http/TrustedProxyResolver.php`
 * (`use` at `src/Server/Http/Request.php:15`, instantiated :583, and
 * `src/Server/WebSocket/WebSocketServer.php:20`) and hub
 * `src/Common/Http/TrustedProxyResolver.php:60` (`use` at
 * `src/Http/Request.php:15`, default-instantiated :410). The lift made the
 * law single-sourceable here; it has not yet made it single-SOURCED in the
 * estate. Migration to this class is the pending consumer wave — the SV-4.15
 * defense ships today via the per-repo twins, not via this file.
 *
 * @package Phlix\Shared\Http
 * @since 0.57.0
 */
final class TrustedProxyResolver
{
    /**
     * Default trusted proxies: loopback only. Matches the shipped nginx/HAProxy
     * deployment, where both proxies connect to Phlix over `127.0.0.1` / `::1`.
     *
     * @var list<string>
     */
    public const array DEFAULT_TRUSTED_PROXIES = ['127.0.0.0/8', '::1/128'];

    /** Maximum length of any resolved key fragment (IPv6 max is 45 chars). */
    private const int MAX_IP_LENGTH = 45;

    /** @var list<string> Trusted-proxy IPs and/or CIDR ranges. */
    private array $trustedProxies;

    /**
     * @param list<string>|null $trustedProxies Explicit trusted-proxy list, or
     *        null to source it from the `TRUSTED_PROXIES` env (default: loopback).
     */
    public function __construct(?array $trustedProxies = null)
    {
        $this->trustedProxies = $trustedProxies ?? self::configuredProxies();
    }

    /**
     * The effective trusted-proxy list: the bare `TRUSTED_PROXIES` env parsed as a
     * comma-separated list of IPs/CIDRs, or {@see DEFAULT_TRUSTED_PROXIES} when the
     * env is unset/empty. Also consumed by `config/server.php` for introspection.
     *
     * The read goes through {@see EnvConfig::nullableText()} — the package's env
     * law (shared-074) — whose empty-vs-unset posture matches the old hand-rolled
     * `getenv()` gate byte for byte: unset, `false` or empty (after trim) means
     * "not configured" and falls to the default.
     *
     * @return list<string>
     */
    public static function configuredProxies(): array
    {
        $raw = EnvConfig::nullableText('TRUSTED_PROXIES');
        if ($raw === null || trim($raw) === '') {
            return self::DEFAULT_TRUSTED_PROXIES;
        }
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            static fn (string $p): bool => $p !== '',
        ));
        return $parts === [] ? self::DEFAULT_TRUSTED_PROXIES : $parts;
    }

    /**
     * Resolve the real client IP from a possibly-proxied request.
     *
     * @param string      $remoteIp     The direct TCP peer address.
     * @param string|null $forwardedFor The `X-Forwarded-For` header value (comma
     *                                  list of hops), or null when absent.
     * @param string|null $realIp       The `X-Real-IP` header value, or null.
     *
     * @return string A validated, normalized client IP — never longer than
     *                {@see MAX_IP_LENGTH} chars.
     */
    public function resolve(string $remoteIp, ?string $forwardedFor, ?string $realIp = null): string
    {
        $peer = self::sanitizeIp($remoteIp);

        // The direct peer is not a trusted proxy: forwarding headers cannot be
        // trusted (direct exposure / spoof), so use the peer verbatim.
        if (!$this->isTrusted($peer)) {
            return $peer;
        }

        // Peer is a trusted proxy: walk X-Forwarded-For right-to-left, skipping
        // trusted hops; the first untrusted well-formed IP is the real client.
        if ($forwardedFor !== null && $forwardedFor !== '') {
            $hops = explode(',', $forwardedFor);
            for ($i = count($hops) - 1; $i >= 0; $i--) {
                $candidate = trim($hops[$i]);
                if ($candidate === '') {
                    continue;
                }
                $validated = self::validateIp($candidate);
                if ($validated === null) {
                    // A non-IP token in the chain: stop trusting the remainder.
                    break;
                }
                if ($this->isTrusted($validated)) {
                    continue;
                }
                return $validated;
            }
        }

        // No untrusted XFF hop: fall back to the proxy-set X-Real-IP (nginx
        // overwrites it with $remote_addr, so it is not client-spoofable).
        if ($realIp !== null) {
            $validated = self::validateIp(trim($realIp));
            if ($validated !== null) {
                return $validated;
            }
        }

        return $peer;
    }

    /**
     * Whether `$ip` falls within any configured trusted-proxy IP or CIDR range.
     */
    private function isTrusted(string $ip): bool
    {
        foreach ($this->trustedProxies as $range) {
            if (self::ipMatches($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return `$ip` as its canonical form when it is a well-formed IPv4/IPv6
     * address, else null (shared-054). The canonical form is the `inet_pton()`
     * round-trip (`inet_ntop(inet_pton($ip))`), so every spelling of one address
     * yields one string — `2001:0DB8::0042` and `2001:db8:0:0:0:0:0:42` both
     * become `2001:db8::42` and land in the same rate-limit bucket — and a
     * v4-mapped `::ffff:a.b.c.d` becomes its embedded dotted quad, which is what
     * makes it compare as v4 everywhere downstream.
     */
    private static function validateIp(string $ip): ?string
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        return self::canonicalize($ip) ?? $ip;
    }

    /**
     * Canonical spelling of a well-formed IP: the `inet_pton()`/`inet_ntop()`
     * round-trip, with v4-mapped IPv6 (`::ffff/a.b.c.d`, RFC 4291 §2.5.5)
     * collapsed to its embedded IPv4 address (shared-054). Returns null for any
     * value `inet_pton()` refuses — callers that have already passed the
     * `filter_var()` gate never hit that arm; it exists for `ipMatches()`'
     * unvalidated inputs.
     */
    private static function canonicalize(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return null;
        }
        // v4-mapped: ten NUL bytes + 0xFF 0xFF, then the embedded v4 quad.
        $isV4Mapped = strlen($bin) === 16
            && substr($bin, 0, 10) === str_repeat("\x00", 10)
            && substr($bin, 10, 2) === "\xff\xff";
        if ($isV4Mapped) {
            $mapped = inet_ntop(substr($bin, 12, 4));
            return $mapped === false ? null : $mapped;
        }
        $canonical = inet_ntop($bin);
        return $canonical === false ? null : $canonical;
    }

    /**
     * Return the peer address as a validated IP, or a hard-truncated fallback so
     * an unexpected/malformed peer value can never overflow the VARCHAR(191) key.
     */
    private static function sanitizeIp(string $ip): string
    {
        $validated = self::validateIp($ip);
        if ($validated !== null) {
            return $validated;
        }
        return substr(trim($ip), 0, self::MAX_IP_LENGTH);
    }

    /**
     * Match an IP against an exact address or a CIDR range (IPv4 and IPv6).
     *
     * Both sides are canonicalized through {@see canonicalize()} before the
     * comparison (shared-054), so spelling variants match: `::ffff:10.0.0.5`
     * falls in `10.0.0.0/8` (v4-mapped compares as v4), and `2001:0DB8::0001`
     * falls in `2001:db8::/32`. Values neither side can canonicalize fall back
     * to the historical raw string-equality arm for exact-match ranges, so a
     * malformed range only ever matches its identical literal.
     *
     * @param string $ip    A candidate IP address.
     * @param string $range An exact IP or a `subnet/bits` CIDR range.
     */
    public static function ipMatches(string $ip, string $range): bool
    {
        $ip = trim($ip);
        $range = trim($range);
        if ($range === '') {
            return false;
        }

        // Exact-match form (no CIDR suffix).
        if (!str_contains($range, '/')) {
            $ipCanon = self::canonicalize($ip);
            $rangeCanon = self::canonicalize($range);
            if ($ipCanon !== null && $rangeCanon !== null) {
                return $ipCanon === $rangeCanon;
            }
            return $ip === $range;
        }

        /** @psalm-suppress PossiblyUndefinedArrayOffset */
        [$subnet, $bitsRaw] = explode('/', $range, 2);
        if (!ctype_digit($bitsRaw)) {
            return false;
        }
        $bits = (int) $bitsRaw;

        $ipCanon = self::canonicalize($ip);
        $subnetCanon = self::canonicalize(trim($subnet));
        if ($ipCanon === null || $subnetCanon === null) {
            return false;
        }

        $ipBin = inet_pton($ipCanon);
        $subnetBin = inet_pton($subnetCanon);
        if ($ipBin === false || $subnetBin === false) {
            return false;
        }
        // Different address families (4 vs 16 bytes) never match.
        if (strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        if ($bits === 0) {
            return true;
        }

        $wholeBytes = intdiv($bits, 8);
        if ($wholeBytes > 0 && strncmp($ipBin, $subnetBin, $wholeBytes) !== 0) {
            return false;
        }

        $remainderBits = $bits % 8;
        if ($remainderBits === 0) {
            return true;
        }

        $mask = 0xFF << (8 - $remainderBits) & 0xFF;
        return (ord($ipBin[$wholeBytes]) & $mask) === (ord($subnetBin[$wholeBytes]) & $mask);
    }
}
