<?php

/**
 * Relay Http Decode Arms.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Relay;

use InvalidArgumentException;
use Phlix\Shared\Relay\RelayHttpRequest;
use Phlix\Shared\Relay\RelayHttpRequestHead;
use Phlix\Shared\Relay\RelayHttpResponseHead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * shared-036 / S-shared-026 — the hostile-peer DECODE ladder, arm by arm.
 *
 * `HTTP_REQUEST` is a hub → server frame: an untrusted producer owns every
 * byte that reaches these three parsers. The gate law (method allowlist,
 * traversal denylist, control-byte screen, framing refusals) lives in
 * {@see RelayHttpRequest::assertSafe()} and its suites cover it densely —
 * but the ladder in FRONT of the gate, the per-field shape refusals that
 * decide whether a payload is even well-typed enough to be screened, was
 * only sampled: malformed JSON, a missing method, one non-string header
 * value, one bad base64 body. The rest of those arms — the top-level
 * "JSON must be an object" guard, the wrong-typed method/path/query/body
 * arms, the header-NAME arm, the null-coalescing defaults — had never been
 * executed by any test in the package, so a refactor of the ladder could
 * have dropped an arm to a TypeError (fatal, in a resident worker, on the
 * untrusted wire) without reddening anything.
 *
 * This suite fires every arm on all three decoders and pins three laws
 * the arms encode:
 *
 *  1. the top-level guard is a PHP `is_array()` check, so a JSON LIST
 *     passes it and lands on the field ladder — a list envelope is
 *     refused by the method/status arm, never by the object arm;
 *  2. optional fields coalesce on `??`, so an explicit JSON null for
 *     query/headers/body/bodyLength is the EMPTY value, not a refusal
 *     (and not a type error);
 *  3. the ladder runs to completion BEFORE the gate: a payload that is
 *     both wrong-typed and hostile answers with the shape message, so
 *     consumers can tell "cannot be parsed" from "refused by policy" —
 *     the contrast rows here prove the order from both sides.
 *
 * Tests-only; zero src/ change, zero cascade.
 *
 * @package Phlix\Shared\Tests\Relay
 */
#[CoversClass(RelayHttpRequest::class)]
#[CoversClass(RelayHttpRequestHead::class)]
#[CoversClass(RelayHttpResponseHead::class)]
final class RelayHttpDecodeArmsTest extends TestCase
{
    /**
     * Top-level wire values that are valid JSON but not a map.
     *
     * @return array<string, array{string, string}>
     */
    public static function topLevelScalarArms(): array
    {
        return [
            'null' => ['null', 'JSON must be an object.'],
            'string' => ['"GET /x"', 'JSON must be an object.'],
            'int' => ['42', 'JSON must be an object.'],
            'float' => ['4.2', 'JSON must be an object.'],
            'true' => ['true', 'JSON must be an object.'],
            'false' => ['false', 'JSON must be an object.'],
        ];
    }

    #[DataProvider('topLevelScalarArms')]
    public function test_the_envelope_decoder_refuses_a_top_level_value_that_is_not_an_array(
        string $json,
        string $expected
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpRequest: ' . $expected);
        RelayHttpRequest::fromJson($json);
    }

    #[DataProvider('topLevelScalarArms')]
    public function test_the_request_head_decoder_refuses_a_top_level_non_array(
        string $json,
        string $expected
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpRequestHead: ' . $expected);
        RelayHttpRequestHead::fromJson($json);
    }

    #[DataProvider('topLevelScalarArms')]
    public function test_the_response_head_decoder_refuses_a_top_level_non_array(
        string $json,
        string $expected
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpResponseHead: ' . $expected);
        RelayHttpResponseHead::fromJson($json);
    }

    /**
     * Law 1: `is_array()` is true for a decoded JSON list, so the object
     * guard lets a list through and the field ladder below it does the
     * refusing. Pinned separately for each door because the message is
     * the ONLY thing that tells a consumer which guard fired.
     */
    public function test_a_list_envelope_at_the_request_door_lands_on_the_method_arm(): void
    {
        foreach (['[]', '[{"method":"GET","path":"/x"}]'] as $json) {
            try {
                RelayHttpRequest::fromJson($json);
                $this->fail('a list envelope must never decode: ' . $json);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('"method" must be a non-empty string.', $e->getMessage());
                $this->assertStringNotContainsString(
                    'JSON must be an object',
                    $e->getMessage(),
                    'the list passed the object guard — the refusal is the field ladder, not the top arm',
                );
            }
        }
    }

    public function test_a_list_envelope_at_the_head_door_lands_on_the_method_arm(): void
    {
        foreach (['[]', '[{"method":"GET","path":"/x"}]'] as $json) {
            try {
                RelayHttpRequestHead::fromJson($json);
                $this->fail('a list envelope must never decode: ' . $json);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('"method" must be a non-empty string.', $e->getMessage());
                $this->assertStringNotContainsString('JSON must be an object', $e->getMessage());
            }
        }
    }

    public function test_a_list_envelope_at_the_response_door_lands_on_the_status_arm(): void
    {
        foreach (['[]', '[{"status":200,"headers":{}}]'] as $json) {
            try {
                RelayHttpResponseHead::fromJson($json);
                $this->fail('a list envelope must never decode: ' . $json);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('"status" must be an integer.', $e->getMessage());
                $this->assertStringNotContainsString('JSON must be an object', $e->getMessage());
            }
        }
    }

    /**
     * Every per-field refusal arm of {@see RelayHttpRequest::fromJson()},
     * one row each, with the message that identifies the arm.
     *
     * @return array<string, array{string, string}>
     */
    public static function requestFieldArms(): array
    {
        return [
            'method int' => ['{"method":200,"path":"/x"}', '"method" must be a non-empty string.'],
            'method bool' => ['{"method":true,"path":"/x"}', '"method" must be a non-empty string.'],
            'method float' => ['{"method":1.0,"path":"/x"}', '"method" must be a non-empty string.'],
            'method list' => ['{"method":["GET"],"path":"/x"}', '"method" must be a non-empty string.'],
            'method null' => ['{"method":null,"path":"/x"}', '"method" must be a non-empty string.'],
            'method absent' => ['{"path":"/x"}', '"method" must be a non-empty string.'],
            'method empty' => ['{"method":"","path":"/x"}', '"method" must be a non-empty string.'],
            'path absent' => ['{"method":"GET"}', '"path" must be a non-empty string.'],
            'path int' => ['{"method":"GET","path":7}', '"path" must be a non-empty string.'],
            'path list' => ['{"method":"GET","path":["/x"]}', '"path" must be a non-empty string.'],
            'path empty' => ['{"method":"GET","path":""}', '"path" must be a non-empty string.'],
            'path null' => ['{"method":"GET","path":null}', '"path" must be a non-empty string.'],
            'query int' => ['{"method":"GET","path":"/x","query":7}', '"query" must be a string.'],
            'query list' => ['{"method":"GET","path":"/x","query":["a"]}', '"query" must be a string.'],
            'query map' => ['{"method":"GET","path":"/x","query":{"a":1}}', '"query" must be a string.'],
            'query bool' => ['{"method":"GET","path":"/x","query":false}', '"query" must be a string.'],
            'headers string' => [
                '{"method":"GET","path":"/x","headers":"h"}',
                '"headers" must be an object.',
            ],
            'headers int' => ['{"method":"GET","path":"/x","headers":3}', '"headers" must be an object.'],
            'header name int (list of pairs)' => [
                '{"method":"GET","path":"/x","headers":[["A",1]]}',
                'header names and values must be strings.',
            ],
            'header name int (list of names)' => [
                '{"method":"GET","path":"/x","headers":["A"]}',
                'header names and values must be strings.',
            ],
            'header value list' => [
                '{"method":"GET","path":"/x","headers":{"A":["x"]}}',
                'header names and values must be strings.',
            ],
            'body int' => ['{"method":"GET","path":"/x","body":7}', '"body" must be a base64 string.'],
            'body map' => ['{"method":"GET","path":"/x","body":{"a":1}}', '"body" must be a base64 string.'],
            'body bool' => ['{"method":"GET","path":"/x","body":true}', '"body" must be a base64 string.'],
            'body url-safe alphabet' => [
                '{"method":"GET","path":"/x","body":"a-_b"}',
                '"body" is not valid base64.',
            ],
            'body padding char inside' => [
                '{"method":"GET","path":"/x","body":"YWJj!"}',
                '"body" is not valid base64.',
            ],
        ];
    }

    #[DataProvider('requestFieldArms')]
    public function test_every_shape_arm_of_the_envelope_decoder_refuses_by_name(
        string $json,
        string $expected
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpRequest: ' . $expected);
        RelayHttpRequest::fromJson($json);
    }

    /**
     * Law 2: the optional fields default through `??`, so a producer that
     * sends an explicit JSON null for query, headers or body gets the
     * EMPTY value rather than a refusal or a fatal. This is the arm a
     * consumer would otherwise assume throws.
     */
    public function test_explicit_null_optional_fields_take_the_empty_defaults(): void
    {
        $req = RelayHttpRequest::fromJson(
            '{"method":"GET","path":"/x","query":null,"headers":null,"body":null}'
        );

        $this->assertSame('', $req->query, 'a null query is the empty query');
        $this->assertSame([], $req->headers, 'null headers is the empty header set');
        $this->assertSame('', $req->body, 'a null body is the empty body');
        $req->assertSafe();
        $this->addToAssertionCount(1);
    }

    /**
     * The strict base64 flag rejects an out-of-alphabet byte but PHP's
     * decoder ignores surrounding whitespace, so a padded body decodes to
     * the same bytes rather than refusing. Characterization pin: the
     * strictness is about the ALPHABET, not about tidiness.
     */
    public function test_a_whitespace_padded_base64_body_still_decodes(): void
    {
        $req = RelayHttpRequest::fromJson('{"method":"GET","path":"/x","body":" YWJj "}');

        $this->assertSame('abc', $req->body);
    }

    /**
     * Law 3, first side: a payload that is BOTH wrong-typed and hostile
     * answers with the SHAPE message — the gate never sees a value the
     * ladder already rejected, so `assertSafe()` messages can only ever
     * describe a well-typed head.
     */
    public function test_the_shape_ladder_refuses_before_the_gate_ever_runs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"method" must be a non-empty string.');
        RelayHttpRequest::fromJson('{"method":7,"path":"/a/../b"}');
    }

    public function test_the_body_arm_beats_a_method_the_gate_would_refuse(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"body" is not valid base64.');
        RelayHttpRequest::fromJson('{"method":"TRACE","path":"/x","body":"!!!"}');
    }

    /**
     * Law 3, second side: with every field well-typed, the refusal is the
     * GATE's — the ladder is not a substitute for the policy screen.
     */
    public function test_a_well_shaped_envelope_reaches_the_gate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpRequest: "path" must not contain "..".');
        RelayHttpRequest::fromJson('{"method":"GET","path":"/a/../b","query":"","headers":{},"body":""}');
    }

    /**
     * The shape-only head decoder, arm by arm. Its field refusals carry
     * the HEAD prefix; the envelope gate's refusals carry the envelope
     * prefix (see the gated rows below).
     *
     * @return array<string, array{string, string}>
     */
    public static function headFieldArms(): array
    {
        return [
            'method null' => [
                '{"method":null,"path":"/","query":"","headers":{}}',
                '"method" must be a non-empty string.',
            ],
            'method map' => [
                '{"method":{"m":"GET"},"path":"/","query":"","headers":{}}',
                '"method" must be a non-empty string.',
            ],
            'path null' => [
                '{"method":"GET","path":null,"query":"","headers":{}}',
                '"path" must be a non-empty string.',
            ],
            'path bool' => [
                '{"method":"GET","path":false,"query":"","headers":{}}',
                '"path" must be a non-empty string.',
            ],
            'path without slash' => [
                '{"method":"GET","path":"x","query":"","headers":{}}',
                '"path" must start with "/".',
            ],
            'query map' => [
                '{"method":"GET","path":"/","query":{"a":1},"headers":{}}',
                '"query" must be a string.',
            ],
            'headers string' => [
                '{"method":"GET","path":"/","query":"","headers":"h"}',
                '"headers" must be an object.',
            ],
            'header name int (list of pairs)' => [
                '{"method":"GET","path":"/","query":"","headers":[["A",1]]}',
                'header names and values must be strings.',
            ],
            'header value map' => [
                '{"method":"GET","path":"/","query":"","headers":{"A":{"b":1}}}',
                'header names and values must be strings.',
            ],
        ];
    }

    #[DataProvider('headFieldArms')]
    public function test_every_shape_arm_of_the_head_decoder_refuses_by_name(string $json, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpRequestHead: ' . $expected);
        RelayHttpRequestHead::fromJson($json);
    }

    /**
     * The same ladder behind the fail-safe door: a shape refusal is still
     * the HEAD's message (the parser runs first), while a well-shaped but
     * unsafe head is the GATE's message. Both prefixes in one provider is
     * the order proof for `fromJsonGated()`.
     *
     * @return array<string, array{string, string}>
     */
    public static function gatedHeadArms(): array
    {
        return [
            'top-level non-array' => ['null', 'RelayHttpRequestHead: JSON must be an object.'],
            'header name int' => [
                '{"method":"GET","path":"/","query":"","headers":[["A",1]]}',
                'RelayHttpRequestHead: header names and values must be strings.',
            ],
            'path null' => [
                '{"method":"GET","path":null,"query":"","headers":{}}',
                'RelayHttpRequestHead: "path" must be a non-empty string.',
            ],
            'well-shaped traversal' => [
                '{"method":"GET","path":"/a/../b","query":"","headers":{}}',
                'RelayHttpRequest: "path" must not contain "..".',
            ],
            'well-shaped control byte in a name' => [
                "{\"method\":\"GET\",\"path\":\"/\",\"query\":\"\",\"headers\":{\"X\\rY\":\"1\"}}",
                'RelayHttpRequest: "header name" must not contain control characters.',
            ],
        ];
    }

    #[DataProvider('gatedHeadArms')]
    public function test_the_gated_door_refuses_in_the_right_prefix(string $json, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);
        RelayHttpRequestHead::fromJsonGated($json);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function responseHeadFieldArms(): array
    {
        return [
            'status float' => [
                '{"status":200.0,"headers":{}}',
                '"status" must be an integer.',
            ],
            'status bool' => ['{"status":true,"headers":{}}', '"status" must be an integer.'],
            'status null' => ['{"status":null,"headers":{}}', '"status" must be an integer.'],
            'status list' => ['{"status":[200],"headers":{}}', '"status" must be an integer.'],
            'status zero' => ['{"status":0,"headers":{}}', '"status" must be an HTTP status code (100..999).'],
            'status 99999' => [
                '{"status":99999,"headers":{}}',
                '"status" must be an HTTP status code (100..999).',
            ],
            'headers int' => ['{"status":200,"headers":7}', '"headers" must be an object.'],
            'header name int (list of pairs)' => [
                '{"status":200,"headers":[["A",1]]}',
                'header names and values must be strings.',
            ],
            'header value bool' => [
                '{"status":200,"headers":{"A":true}}',
                'header names and values must be strings.',
            ],
            'bodyLength float' => [
                '{"status":200,"headers":{},"bodyLength":12.0}',
                '"bodyLength" must be an integer or null.',
            ],
            'bodyLength bool' => [
                '{"status":200,"headers":{},"bodyLength":false}',
                '"bodyLength" must be an integer or null.',
            ],
            'bodyLength list' => [
                '{"status":200,"headers":{},"bodyLength":[1]}',
                '"bodyLength" must be an integer or null.',
            ],
            'bodyLength negative' => [
                '{"status":200,"headers":{},"bodyLength":-1}',
                '"bodyLength" must be non-negative or null.',
            ],
        ];
    }

    #[DataProvider('responseHeadFieldArms')]
    public function test_every_shape_arm_of_the_response_head_decoder_refuses_by_name(
        string $json,
        string $expected
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('RelayHttpResponseHead: ' . $expected);
        RelayHttpResponseHead::fromJson($json);
    }

    /**
     * Law 2 for the response direction: `bodyLength` null (absent OR
     * explicit) is the STREAMING verdict, and null headers is the empty
     * set — the two defaults a hub-side reader branches on.
     */
    public function test_the_streaming_defaults_are_values_not_refusals(): void
    {
        $absent = RelayHttpResponseHead::fromJson('{"status":204,"headers":null}');
        $explicit = RelayHttpResponseHead::fromJson('{"status":204,"headers":{},"bodyLength":null}');

        $this->assertSame([], $absent->headers);
        $this->assertNull($absent->bodyLength, 'no bodyLength in the envelope means unknown length');
        $this->assertNull($explicit->bodyLength);
        $this->assertSame(204, $explicit->status);
    }

    public function test_a_zero_body_length_is_known_empty_not_streaming(): void
    {
        $head = RelayHttpResponseHead::fromJson('{"status":200,"headers":{},"bodyLength":0}');

        $this->assertSame(0, $head->bodyLength, '0 and null are different verdicts and stay distinct');
    }

    /**
     * Law 3 for the response direction: the type arm is answered before
     * the range arm and both before the header loop, so the first message
     * a consumer sees names the outermost defect.
     */
    public function test_the_response_ladder_answers_the_outermost_defect(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"status" must be an integer.');
        RelayHttpResponseHead::fromJson('{"status":"200","headers":{"A":1},"bodyLength":-5}');
    }

    public function test_the_range_arm_answers_before_the_header_loop(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"status" must be an HTTP status code (100..999).');
        RelayHttpResponseHead::fromJson('{"status":99,"headers":{"A":1}}');
    }
}
