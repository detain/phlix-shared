<?php

/**
 * Relay Http Chunk Framing Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Relay;

use InvalidArgumentException;
use Phlix\Shared\Relay\RelayHttpChunkFraming;
use Phlix\Shared\Relay\RelayHttpRequestCodec;
use Phlix\Shared\Relay\RelayHttpResponseCodec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function dirname;
use function is_array;
use function iterator_to_array;
use function str_repeat;
use function str_replace;
use function strlen;
use function substr;
use function token_get_all;
use function trim;

/**
 * Tests for the shared relay HTTP chunk framing kernel extracted from the
 * twin codecs (S-shared-016, finding shared-023 — the twins law).
 *
 * Beyond covering the kernel itself, this file machine-checks the step's
 * acceptance: after Request/Response token normalization the two codec
 * bodies are identical, and every framing refusal the twins raise carries
 * the same message, so the extraction is a zero wire delta.
 */
#[CoversClass(\Phlix\Shared\Relay\RelayHttpChunkFraming::class)]
final class RelayHttpChunkFramingTest extends TestCase
{
    public function test_constants_match_both_twin_codecs(): void
    {
        foreach ([RelayHttpRequestCodec::class, RelayHttpResponseCodec::class] as $codec) {
            $this->assertSame(
                RelayHttpChunkFraming::TAG_HEAD,
                (int) $codec::TAG_HEAD,
                $codec . ' TAG_HEAD drifted from the kernel.',
            );
            $this->assertSame(
                RelayHttpChunkFraming::TAG_BODY,
                (int) $codec::TAG_BODY,
                $codec . ' TAG_BODY drifted from the kernel.',
            );
            $this->assertSame(
                RelayHttpChunkFraming::TAG_END,
                (int) $codec::TAG_END,
                $codec . ' TAG_END drifted from the kernel.',
            );
            $this->assertSame(
                RelayHttpChunkFraming::MAX_BODY_CHUNK,
                (int) $codec::MAX_BODY_CHUNK,
                $codec . ' MAX_BODY_CHUNK drifted from the kernel.',
            );
        }
    }

    public function test_encode_head_is_tag_followed_by_json(): void
    {
        $encoded = RelayHttpChunkFraming::encodeHead('{"a":1}');
        $this->assertSame("\x01", $encoded[0]);
        $this->assertSame('{"a":1}', substr($encoded, 1));
    }

    public function test_encode_end_is_bare_tag_byte(): void
    {
        $this->assertSame("\x03", RelayHttpChunkFraming::encodeEnd());
    }

    public function test_encode_body_is_tag_followed_by_bytes(): void
    {
        $this->assertSame("\x02abc", RelayHttpChunkFraming::encodeBody('abc', 'Kit'));
    }

    public function test_encode_body_rejects_oversize_with_the_caller_label(): void
    {
        $chunk = str_repeat('x', RelayHttpChunkFraming::MAX_BODY_CHUNK + 1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kit: body chunk 65535 exceeds max 65534 bytes.');
        RelayHttpChunkFraming::encodeBody($chunk, 'Kit');
    }

    public function test_chunk_body_splits_on_boundary(): void
    {
        $body = str_repeat('a', RelayHttpChunkFraming::MAX_BODY_CHUNK) . str_repeat('b', 10);
        $chunks = RelayHttpChunkFraming::chunkBody($body, 'Kit');

        $this->assertCount(2, $chunks);
        $this->assertSame("\x02", $chunks[0][0]);
        $this->assertSame(RelayHttpChunkFraming::MAX_BODY_CHUNK + 1, strlen($chunks[0]));
    }

    public function test_chunk_body_iterator_matches_array_form(): void
    {
        $body = str_repeat('x', RelayHttpChunkFraming::MAX_BODY_CHUNK * 2 + 100);
        $this->assertSame(
            RelayHttpChunkFraming::chunkBody($body, 'Kit'),
            iterator_to_array(RelayHttpChunkFraming::chunkBodyIterator($body, 'Kit')),
        );
        $this->assertSame([], RelayHttpChunkFraming::chunkBody('', 'Kit'));
        $this->assertSame([], iterator_to_array(RelayHttpChunkFraming::chunkBodyIterator('', 'Kit')));
    }

    public function test_decode_dispatches_each_tag_to_its_adapter(): void
    {
        $decoded = RelayHttpChunkFraming::decode(
            "\x01{\"a\":1}",
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
        $this->assertSame('head:{"a":1}', $decoded);

        $decoded = RelayHttpChunkFraming::decode(
            "\x02raw",
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
        $this->assertSame('body:raw', $decoded);

        $decoded = RelayHttpChunkFraming::decode(
            "\x03",
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
        $this->assertSame('end', $decoded);
    }

    public function test_decode_rejects_empty_payload_with_the_caller_label(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kit: empty chunk payload.');
        RelayHttpChunkFraming::decode(
            '',
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
    }

    public function test_decode_rejects_unknown_tag(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kit: unknown chunk tag 0x99.');
        RelayHttpChunkFraming::decode(
            "\x99rest",
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
    }

    public function test_decode_rejects_end_payload_with_trailing_bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kit: END chunk must be the bare tag byte; got 4 trailing byte(s).');
        RelayHttpChunkFraming::decode(
            "\x03junk",
            'Kit',
            static fn (string $d): string => 'head:' . $d,
            static fn (string $d): string => 'body:' . $d,
            static fn (): string => 'end',
        );
    }

    /**
     * Zero wire delta, part 1: the twins refuse the same payloads with the
     * same messages once the Request/Response token is normalized.
     */
    public function test_twins_reject_with_identical_messages_after_token_normalization(): void
    {
        $vectors = ['', "\x99rest", "\x03junk"];
        foreach ($vectors as $payload) {
            $req = self::capture(static function () use ($payload): void {
                RelayHttpRequestCodec::decode($payload);
            });
            $res = self::capture(static function () use ($payload): void {
                RelayHttpResponseCodec::decode($payload);
            });
            $this->assertSame(
                str_replace('Request', 'Response', $req),
                $res,
                'twin refusal messages drifted for payload 0x' . bin2hex($payload) . '.',
            );
        }

        $oversize = str_repeat('x', RelayHttpRequestCodec::MAX_BODY_CHUNK + 1);
        $req = self::capture(static function () use ($oversize): void {
            RelayHttpRequestCodec::encodeBody($oversize);
        });
        $res = self::capture(static function () use ($oversize): void {
            RelayHttpResponseCodec::encodeBody($oversize);
        });
        $this->assertSame(str_replace('Request', 'Response', $req), $res);
    }

    /**
     * Zero wire delta, part 2: the twins emit identical bytes for the same
     * input through encodeEnd/encodeBody/chunkBody.
     */
    public function test_twins_encode_identical_bytes(): void
    {
        $this->assertSame(
            RelayHttpRequestCodec::encodeEnd(),
            RelayHttpResponseCodec::encodeEnd(),
        );
        $this->assertSame(
            RelayHttpRequestCodec::encodeBody('same'),
            RelayHttpResponseCodec::encodeBody('same'),
        );

        $body = str_repeat('k', RelayHttpChunkFraming::MAX_BODY_CHUNK) . 'tail';
        $this->assertSame(
            RelayHttpRequestCodec::chunkBody($body),
            RelayHttpResponseCodec::chunkBody($body),
        );
    }

    /**
     * The acceptance criterion, machine-checked: after Request/Response
     * token normalization the diff between the two codec bodies is empty —
     * the adapter seams are exactly the type-name tokens the normalization
     * erases. Comments (and the historical @since stamps inside them) are
     * stripped first: they are documentation, not body.
     */
    public function test_codec_bodies_are_identical_after_token_normalization(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Relay/';
        $request = self::codecCode($root . 'RelayHttpRequestCodec.php');
        $response = self::codecCode($root . 'RelayHttpResponseCodec.php');

        $this->assertNotSame('', $request, 'token scan produced nothing for the request codec.');
        $this->assertSame(
            $response,
            str_replace('Request', 'Response', $request),
            'the twin codec bodies drifted beyond the adapter seams — the twins law '
            . '(finding shared-023) says a framing fix MUST land on both.',
        );
    }

    /**
     * Run a callable expected to throw and return its exception message.
     */
    private static function capture(callable $fn): string
    {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        self::fail('expected an InvalidArgumentException refusal.');
    }

    /**
     * The file's code with every comment removed and whitespace collapsed,
     * so two files that differ only in docblocks compare equal.
     */
    private static function codecCode(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        $code = '';
        foreach (token_get_all($contents) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
            } else {
                $code .= $token;
            }
        }

        $flat = preg_replace('/\s+/', ' ', $code);

        return trim($flat === null ? $code : $flat);
    }
}
