<?php

/**
 * HostGrammarBehaviorTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Hub;

use InvalidArgumentException;
use Phlix\Shared\Hub\HostGrammar;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Behavior suite for the public-stable host/URL grammar (shared-033).
 *
 * `HostGrammarPromotionTest` is the metadata stamp of the promotion; this
 * file is the behavior table the promotion was missing: bracket / IPv6 /
 * zone / edge cases executing every public method of the class, so a
 * consumer that leans on `hostnameCandidates` for authority assembly has
 * an executable pin of what the grammar accepts.
 *
 * The bracket rule (shared-055) is pinned here rather than documented
 * only: a colon-bearing candidate is legal solely in the bracketed
 * `[v6]` / `[v6]:port` form. A bare unbracketed IPv6 such as `::1` is
 * refused outright, because the value a port-appending consumer builds
 * from it (`::1:8097`) is an ambiguous authority — it reads as either
 * "address `::1`, port 8097" or "address `::1:8097`, no port", and the
 * two spellings dial different hosts.
 *
 * Shape only: nothing here asserts reachability, publicness or trust.
 */
#[CoversClass(HostGrammar::class)]
final class HostGrammarBehaviorTest extends TestCase
{
    // --- isValidCandidate: the accept set ------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function provideAcceptedCandidates(): array
    {
        return [
            'ipv4 bare' => ['10.0.0.5'],
            'ipv4 with port' => ['192.168.1.10:8096'],
            'single-label host' => ['nas'],
            'mdns host' => ['phlix.local'],
            'fqdn with port' => ['nas.lan:8096'],
            'digit-leading label' => ['1password.example.com'],
            'numeric-suffix tld' => ['nas.lan9'],
            'punycode label' => ['xn--bcher-kva.example'],
            'max-length label' => [str_repeat('a', 63) . '.example'],
            'bracketed v6 loopback' => ['[::1]'],
            'bracketed v6 with port' => ['[2001:db8::1]:8096'],
            'bracketed v6 unspecified' => ['[::]'],
            'bracketed v6 port ceiling' => ['[::1]:65535'],
            'bracketed v4-mapped' => ['[::ffff:10.0.0.1]:80'],
            'http url bare host' => ['http://nas.lan'],
            'https url' => ['https://media.example.com'],
            'https url with path' => ['https://media.example.com/phlix/'],
            'https url ipv6 bracketed' => ['https://[2001:db8::1]:8920'],
            'uppercase scheme and host' => ['HTTP://Media.Example.COM'],
        ];
    }

    #[DataProvider('provideAcceptedCandidates')]
    public function test_accepted_candidate_passes_isValidCandidate(string $candidate): void
    {
        self::assertTrue(HostGrammar::isValidCandidate($candidate), $candidate . ' must stay accepted');
    }

    // --- isValidCandidate: the refuse set ------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function provideRefusedCandidates(): array
    {
        return [
            'empty' => [''],
            'space' => [' '],
            'embedded space' => ['nas lan'],
            'trailing newline' => ["nas.lan\n"],
            'trailing space' => ['nas.lan:8096 '],
            'non-ascii host' => ['bücher.example'],
            'underscore' => ['my_host.lan'],
            'leading hyphen label' => ['-nas.lan'],
            'trailing hyphen label' => ['nas-.lan'],
            'empty label' => ['nas..lan'],
            'trailing dot' => ['nas.lan.'],
            'over-long label' => [str_repeat('a', 64) . '.example'],
            'over-long host' => [str_repeat('a.', 127) . 'ab'],
            'numeric tld (bad ipv4)' => ['1.2.3.999'],
            'leading-zero ipv4' => ['010.0.0.1'],
            'port zero' => ['nas.lan:0'],
            'port out of range' => ['nas.lan:99999'],
            'non-numeric port' => ['nas.lan:http'],
            'host with path, no scheme' => ['nas.lan/phlix'],
            'scheme-relative' => ['//nas.lan'],
            'pseudo scheme' => ['javascript:alert(1)'],
            'ftp scheme' => ['ftp://nas.lan'],
            'file scheme' => ['file:///etc/passwd'],
            'scheme only' => ['http://'],
            'userinfo' => ['http://user:pw@nas.lan'],
            'query' => ['http://nas.lan?x=1'],
            'fragment' => ['http://nas.lan#x'],
            'unterminated bracket' => ['[::1'],
            'bad bracket literal' => ['[not-ipv6]'],
            'bracketed ipv4' => ['[1.2.3.4]'],
            'bracketed v6 port zero' => ['[::1]:0'],
            'bracketed v6 port ceiling plus' => ['[::1]:65536'],
        ];
    }

    #[DataProvider('provideRefusedCandidates')]
    public function test_refused_candidate_fails_isValidCandidate(string $candidate): void
    {
        self::assertFalse(
            HostGrammar::isValidCandidate($candidate),
            var_export($candidate, true) . ' must stay refused',
        );
    }

    // --- the bracket rule (shared-055) ---------------------------------------

    /**
     * Every one of these is a valid IPv6 address to `filter_var()`; the
     * grammar refuses them unbracketed because a colon-bearing bare value
     * is the ambiguous-authority seed the finding names.
     *
     * @return array<string, array{string}>
     */
    public static function provideBareIpv6Spellings(): array
    {
        return [
            'loopback' => ['::1'],
            'link-local' => ['fe80::1'],
            'global' => ['2001:db8::1'],
            'the ambiguous port-shaped case' => ['::1:8097'],
            'v4-mapped' => ['::ffff:10.0.0.1'],
            'fully expanded' => ['2001:0db8:0000:0000:0000:0000:0000:0001'],
            'unspecified' => ['::'],
            'loopback with port' => ['[::1]:8096'],
        ];
    }

    #[DataProvider('provideBareIpv6Spellings')]
    public function test_bare_ipv6_candidate_is_refused_by_the_bracket_rule(string $candidate): void
    {
        // '[::1]:8096' rides the same table as the bracket form so the
        // provider doubles as the v6 spelling corpus; the rule is that a
        // value with a colon outside brackets never passes.
        $bracketed = str_starts_with($candidate, '[');

        self::assertSame($bracketed, HostGrammar::isValidCandidate($candidate));
    }

    public function test_bracket_rule_leaves_ipv4_bare_form_legal(): void
    {
        // The rule is about colons, not about IP literals: a dotted quad
        // carries none and keeps its pre-existing bare acceptance.
        self::assertTrue(HostGrammar::isValidCandidate('10.0.0.5'));
        self::assertTrue(filter_var('10.0.0.5', FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false);
    }

    /**
     * Zone identifiers are not part of the grammar's accept-set on either
     * leg — `filter_var()` has no idea about `%eth0` / `%25eth0`, so a
     * scoped link-local literal is refused bracketed and bare alike.
     *
     * @return array<string, array{string}>
     */
    public static function provideZoneBearingCandidates(): array
    {
        return [
            'bare link-local with zone' => ['fe80::1%eth0'],
            'bracketed with raw zone' => ['[fe80::1%eth0]'],
            'bracketed with percent-encoded zone' => ['[fe80::1%25eth0]'],
            'bracketed zone with port' => ['[fe80::1%25eth0]:8096'],
        ];
    }

    #[DataProvider('provideZoneBearingCandidates')]
    public function test_zone_bearing_ipv6_is_refused(string $candidate): void
    {
        self::assertFalse(HostGrammar::isValidCandidate($candidate));
    }

    // --- isValidHost ---------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function provideAcceptedHosts(): array
    {
        return [
            'ipv4 quad' => ['10.0.0.5'],
            'single label' => ['nas'],
            'mdns' => ['phlix.local'],
            'punycode' => ['xn--bcher-kva.example'],
            'digit-leading label' => ['1password.example.com'],
            'max-length label' => [str_repeat('a', 63) . '.example'],
        ];
    }

    #[DataProvider('provideAcceptedHosts')]
    public function test_accepted_host_passes_isValidHost(string $host): void
    {
        self::assertTrue(HostGrammar::isValidHost($host));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRefusedHosts(): array
    {
        return [
            'empty' => [''],
            'bad quad octet' => ['1.2.3.999'],
            'leading-zero quad' => ['010.0.0.1'],
            'all-numeric tld' => ['1.2.3.4.5'],
            'underscore' => ['my_host.lan'],
            'leading hyphen' => ['-nas.lan'],
            'trailing hyphen' => ['nas-.lan'],
            'empty label' => ['nas..lan'],
            'trailing dot' => ['nas.lan.'],
            'over-long label' => [str_repeat('a', 64) . '.example'],
            'over-long host' => [str_repeat('a.', 127) . 'ab'],
            'port is not part of a host' => ['nas.lan:8096'],
            'brackets are not part of a host' => ['[::1]'],
        ];
    }

    #[DataProvider('provideRefusedHosts')]
    public function test_refused_host_fails_isValidHost(string $host): void
    {
        self::assertFalse(HostGrammar::isValidHost($host));
    }

    /**
     * An IPv6 literal is never a "host" for this predicate: the bracketed
     * form is peeled by the callers, and the bare form is the shape the
     * bracket rule refuses. Either way `isValidHost()` says no.
     *
     * @return array<string, array{string}>
     */
    public static function provideIpv6LiteralsForHostPredicate(): array
    {
        return [
            'loopback' => ['::1'],
            'link-local' => ['fe80::1'],
            'global' => ['2001:db8::1'],
            'v4-mapped' => ['::ffff:10.0.0.1'],
        ];
    }

    #[DataProvider('provideIpv6LiteralsForHostPredicate')]
    public function test_isValidHost_refuses_ipv6_literals(string $host): void
    {
        self::assertFalse(HostGrammar::isValidHost($host));
    }

    // --- isValidHttpUrl ------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function provideAcceptedUrls(): array
    {
        return [
            'http bare host' => ['http://nas.lan'],
            'https host' => ['https://media.example.com'],
            'host with port' => ['https://media.example.com:8920'],
            'reverse-proxy base path' => ['https://media.example.com/phlix/'],
            'path without trailing slash' => ['https://media.example.com/phlix'],
            'ipv4 with port' => ['http://192.168.1.10:8096'],
            'bracketed v6 with port' => ['https://[2001:db8::1]:8920'],
            'bracketed v6 no port' => ['https://[::1]'],
            'uppercase scheme' => ['HTTPS://media.example.com'],
            'uppercase host' => ['http://Media.Example.COM'],
            'port ceiling' => ['http://nas.lan:65535'],
            'port floor' => ['http://nas.lan:1'],
        ];
    }

    #[DataProvider('provideAcceptedUrls')]
    public function test_accepted_url_passes_isValidHttpUrl(string $url): void
    {
        self::assertTrue(HostGrammar::isValidHttpUrl($url), $url . ' must stay accepted');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideRefusedUrls(): array
    {
        return [
            'empty' => [''],
            'bare host' => ['nas.lan'],
            'scheme only' => ['http://'],
            'no scheme' => ['//nas.lan'],
            'ftp scheme' => ['ftp://nas.lan'],
            'file scheme' => ['file:///etc/passwd'],
            'pseudo scheme' => ['javascript:alert(1)'],
            'userinfo with password' => ['http://user:pw@nas.lan'],
            'userinfo without password' => ['http://user@nas.lan'],
            'query with value' => ['http://nas.lan?x=1'],
            'query empty' => ['http://nas.lan?'],
            'fragment with value' => ['http://nas.lan#x'],
            'fragment empty' => ['http://nas.lan#'],
            'at-sign in path' => ['http://nas.lan/a@b'],
            'port zero' => ['http://nas.lan:0'],
            'port out of range' => ['http://nas.lan:99999'],
            'trailing space' => ['http://nas.lan:8096 '],
            'embedded space' => ['http://nas .lan'],
            'backslash' => ['http://nas.lan\\path'],
            'bad host label' => ['https://bad_host.example'],
            'numeric tld host' => ['http://1.2.3.999'],
            'bracketed non-v6' => ['http://[not-ipv6]'],
            'unterminated bracket' => ['http://[::1'],
            'bracketed ipv4' => ['http://[1.2.3.4]:80'],
            'unbracketed v6 in url' => ['http://:::1:8096'],
            'unbracketed v6 with port' => ['http://::1:8097'],
        ];
    }

    #[DataProvider('provideRefusedUrls')]
    public function test_refused_url_fails_isValidHttpUrl(string $url): void
    {
        self::assertFalse(HostGrammar::isValidHttpUrl($url), var_export($url, true) . ' must stay refused');
    }

    public function test_url_candidate_agrees_with_isValidHttpUrl(): void
    {
        // The `://` branch is the only route a URL takes through
        // isValidCandidate(); pin the two predicates together so a future
        // edit cannot let the candidate path drift from the URL path.
        // Values without a scheme ('nas.lan', '//nas.lan', '') are not
        // URLs at all and are pinned by their own tables instead.
        foreach (self::provideAcceptedUrls() as [$url]) {
            self::assertTrue(HostGrammar::isValidCandidate($url), $url);
        }

        foreach (self::provideRefusedUrls() as [$url]) {
            if (!str_contains($url, '://')) {
                continue;
            }

            self::assertFalse(HostGrammar::isValidCandidate($url), $url);
        }
    }

    // --- parseCandidates -----------------------------------------------------

    public function test_absent_key_yields_empty_list(): void
    {
        self::assertSame([], HostGrammar::parseCandidates(['serverId' => 'srv'], 'Ctx'));
    }

    public function test_valid_list_is_returned_verbatim_as_a_list(): void
    {
        $payload = ['hostnameCandidates' => ['10.0.0.5', 'phlix.local', 'https://media.example.com/phlix/']];

        $candidates = HostGrammar::parseCandidates($payload, 'Ctx');

        self::assertSame($payload['hostnameCandidates'], $candidates);
    }

    public function test_non_sequential_input_keys_are_reindexed_into_a_list(): void
    {
        // The grammar hands back a wire list, not the payload's key map:
        // a fed `{'5': …, '9': …}` must not reach consumers with holes.
        $candidates = HostGrammar::parseCandidates(
            ['hostnameCandidates' => [5 => 'nas.lan', 9 => 'phlix.local']],
            'Ctx',
        );

        self::assertSame(['nas.lan', 'phlix.local'], $candidates);
    }

    public function test_non_array_value_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ctx "hostnameCandidates" must be a list of strings.');

        HostGrammar::parseCandidates(['hostnameCandidates' => 'nas.lan'], 'Ctx');
    }

    public function test_non_string_entry_throws(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Ctx "hostnameCandidates" must contain only strings.');

        HostGrammar::parseCandidates(['hostnameCandidates' => ['nas.lan', 42]], 'Ctx');
    }

    public function test_grammar_failure_throws_naming_the_zero_based_index(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Ctx "hostnameCandidates" entry 1 must be a hostname, IP literal, or http(s) URL.',
        );

        HostGrammar::parseCandidates(['hostnameCandidates' => ['nas.lan', '::1']], 'Ctx');
    }

    public function test_grammar_failure_never_echoes_the_rejected_value(): void
    {
        // The hub relays these messages; advertise material must not ride
        // along inside a refusal.
        $secret = 'http://user:pw@na' . 'stle.example';

        try {
            HostGrammar::parseCandidates(['hostnameCandidates' => [$secret]], 'Ctx');
            self::fail('expected the grammar to refuse the entry');
        } catch (InvalidArgumentException $e) {
            self::assertStringNotContainsString('nstle', $e->getMessage());
            self::assertStringContainsString('entry 0', $e->getMessage());
        }
    }

    public function test_max_candidates_boundary_is_accepted(): void
    {
        $candidates = array_fill(0, HostGrammar::MAX_CANDIDATES, 'nas.lan');
        $parsed = HostGrammar::parseCandidates(['hostnameCandidates' => $candidates], 'Ctx');

        self::assertCount(HostGrammar::MAX_CANDIDATES, $parsed);
    }

    public function test_oversized_list_is_refused_with_its_length(): void
    {
        $candidates = array_fill(0, HostGrammar::MAX_CANDIDATES + 1, 'nas.lan');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf(
            'Ctx "hostnameCandidates" must carry at most %d entries, got %d.',
            HostGrammar::MAX_CANDIDATES,
            HostGrammar::MAX_CANDIDATES + 1,
        ));

        HostGrammar::parseCandidates(['hostnameCandidates' => $candidates], 'Ctx');
    }

    public function test_cap_is_enforced_before_any_per_entry_grammar_work(): void
    {
        // Entry 0 is a bare IPv6 the grammar would refuse; the cap message
        // must win, proving the length guard runs first on hostile input.
        $candidates = array_merge(['::1'], array_fill(0, HostGrammar::MAX_CANDIDATES, 'nas.lan'));

        try {
            HostGrammar::parseCandidates(['hostnameCandidates' => $candidates], 'Ctx');
            self::fail('expected the oversized list to be refused');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('must carry at most', $e->getMessage());
            self::assertStringNotContainsString('entry', $e->getMessage());
        }
    }

    public function test_context_is_prepended_to_every_message(): void
    {
        try {
            HostGrammar::parseCandidates(['hostnameCandidates' => 'nope'], 'HeartbeatDto');
            self::fail('expected a refusal');
        } catch (InvalidArgumentException $e) {
            self::assertStringStartsWith('HeartbeatDto ', $e->getMessage());
        }
    }
}
