<?php

/**
 * Relay HTTP Chunk Framing Kernel.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Relay;

use InvalidArgumentException;

use function chr;
use function ord;
use function sprintf;
use function strlen;
use function substr;

/**
 * The chunk framing law the twin relay HTTP codecs share.
 *
 * {@see RelayHttpRequestCodec} and {@see RelayHttpResponseCodec} both carry
 * the same sub-frame contract — a payload is `[1-byte tag][data]` with tag
 * {@see self::TAG_HEAD} (0x01), {@see self::TAG_BODY} (0x02) or
 * {@see self::TAG_END} (0x03), a body slice ceiling of
 * {@see self::MAX_BODY_CHUNK} bytes, and fail-loud refusals for an empty
 * payload, an unknown tag and an END chunk with trailing bytes. Held twice,
 * that law drifted twice (finding shared-023, the twins law): a fix landing
 * on one codec and not the other is a wire-behaviour split, not a style
 * preference. This kernel holds it once.
 *
 * Each codec keeps its full public surface and supplies only its adapter
 * seams — the head type it serializes and JSON-decodes, and the chunk type it
 * builds. Nothing here knows either of them: the kernel is byte-level, and the
 * extraction moved bytes without changing them. The frame pins in
 * `tests/Relay/` are the proof of that zero wire delta.
 *
 * @package Phlix\Shared\Relay
 * @since 0.61.0
 */
final class RelayHttpChunkFraming
{
    /** HEAD chunk tag byte. */
    public const int TAG_HEAD = 0x01;

    /** BODY chunk tag byte. */
    public const int TAG_BODY = 0x02;

    /** END chunk tag byte. */
    public const int TAG_END = 0x03;

    /**
     * Largest body slice that fits one frame: 65535 payload bytes minus the
     * 1-byte chunk tag. Producers MUST split larger bodies on this boundary.
     */
    public const int MAX_BODY_CHUNK = 65534;

    /**
     * Static law, never an instance: there is nothing to hold.
     */
    private function __construct()
    {
    }

    /**
     * Encode a HEAD chunk payload from serialized head JSON.
     *
     * @param string $headJson The head's JSON form (the caller serialized it;
     *                         the kernel does not know which head type it is).
     *
     * @return string Payload bytes (tag + JSON).
     *
     * @since 0.61.0
     */
    public static function encodeHead(string $headJson): string
    {
        return chr(self::TAG_HEAD) . $headJson;
    }

    /**
     * Encode a BODY chunk payload.
     *
     * @param string $bodyChunk Raw body slice (<= {@see self::MAX_BODY_CHUNK} bytes).
     * @param string $label     Name of the codec raising the refusal, so the
     *                          message reads as it did before the extraction.
     *
     * @return string Payload bytes (tag + body).
     *
     * @throws InvalidArgumentException When the slice exceeds {@see self::MAX_BODY_CHUNK}.
     *
     * @since 0.61.0
     */
    public static function encodeBody(string $bodyChunk, string $label): string
    {
        if (strlen($bodyChunk) > self::MAX_BODY_CHUNK) {
            throw new InvalidArgumentException(
                sprintf(
                    '%s: body chunk %d exceeds max %d bytes.',
                    $label,
                    strlen($bodyChunk),
                    self::MAX_BODY_CHUNK,
                ),
            );
        }

        return chr(self::TAG_BODY) . $bodyChunk;
    }

    /**
     * Encode the END chunk payload.
     *
     * @return string Payload bytes (single tag byte).
     *
     * @since 0.61.0
     */
    public static function encodeEnd(): string
    {
        return chr(self::TAG_END);
    }

    /**
     * Split a full body into BODY chunk payloads of at most {@see self::MAX_BODY_CHUNK}.
     *
     * Returns an empty list for an empty body (the HEAD + END alone convey a
     * zero-length body).
     *
     * Materializes every encoded chunk at once. Streaming call sites should
     * prefer {@see self::chunkBodyIterator()}, which yields one chunk at a
     * time — this array form stays correct for small bodies and for callers
     * that need the whole list (or its count) before sending.
     *
     * @param string $body  Full body bytes.
     * @param string $label Name of the codec raising any oversize refusal.
     *
     * @return list<string> Encoded BODY chunk payloads, in order.
     *
     * @since 0.61.0
     */
    public static function chunkBody(string $body, string $label): array
    {
        $chunks = [];
        $length = strlen($body);
        for ($offset = 0; $offset < $length; $offset += self::MAX_BODY_CHUNK) {
            $chunks[] = self::encodeBody(substr($body, $offset, self::MAX_BODY_CHUNK), $label);
        }

        return $chunks;
    }

    /**
     * Split a full body into BODY chunk payloads and yield them lazily.
     *
     * Memory-efficient alternative to {@see self::chunkBody()} for streaming
     * very large bodies. Yields encoded BODY chunk payloads one at a time,
     * and yields exactly what the array form returns, in the same order.
     *
     * @param string $body  Full body bytes.
     * @param string $label Name of the codec raising any oversize refusal.
     *
     * @return \Generator<int, string> Yields encoded BODY chunk payloads, in order.
     *
     * @since 0.61.0
     */
    public static function chunkBodyIterator(string $body, string $label): \Generator
    {
        $length = strlen($body);
        for ($offset = 0; $offset < $length; $offset += self::MAX_BODY_CHUNK) {
            yield self::encodeBody(substr($body, $offset, self::MAX_BODY_CHUNK), $label);
        }
    }

    /**
     * Decode one frame payload, dispatching each tag through a caller adapter.
     *
     * The kernel owns the framing refusals; the adapters own the types. A
     * caller hands over one builder per tag and gets back whatever it builds,
     * which is how the twin codecs return their own chunk classes from one
     * shared decode path.
     *
     * @template TChunk
     *
     * @param string                   $payload      The frame payload (tag + data).
     * @param string                   $label        Name of the codec raising any refusal.
     * @param callable(string): TChunk $headAdapter  Builds the HEAD chunk from head JSON.
     * @param callable(string): TChunk $bodyAdapter  Builds a BODY chunk from raw bytes.
     * @param callable(): TChunk       $endAdapter   Builds the END chunk.
     *
     * @return TChunk
     *
     * @throws InvalidArgumentException When the payload is empty, the tag is
     *                                  unknown, or an END chunk carries
     *                                  trailing bytes after the tag.
     *
     * @since 0.61.0
     */
    public static function decode(
        string $payload,
        string $label,
        callable $headAdapter,
        callable $bodyAdapter,
        callable $endAdapter,
    ): mixed {
        if ($payload === '') {
            throw new InvalidArgumentException($label . ': empty chunk payload.');
        }

        $tag = ord($payload[0]);
        $data = substr($payload, 1);

        return match ($tag) {
            self::TAG_HEAD => $headAdapter($data),
            self::TAG_BODY => $bodyAdapter($data),
            // END is the bare tag byte by contract — trailing bytes
            // are producer framing bugs and must fail loud, never be dropped
            // into silence where they would hide data loss.
            self::TAG_END => strlen($payload) > 1
                ? throw new InvalidArgumentException(sprintf(
                    '%s: END chunk must be the bare tag byte; got %d trailing byte(s).',
                    $label,
                    strlen($payload) - 1,
                ))
                : $endAdapter(),
            default => throw new InvalidArgumentException(
                sprintf('%s: unknown chunk tag 0x%02X.', $label, $tag),
            ),
        };
    }
}
