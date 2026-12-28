<?php

/**
 * Relay HTTP Response Codec.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Relay;

/**
 * Encodes and decodes the chunk sub-frames carried inside the payload of an
 * {@see RelayFrameType::HTTP_RESPONSE} frame.
 *
 * Each HTTP_RESPONSE frame payload is `[1-byte tag][data]`:
 *   - tag {@see self::TAG_HEAD} (0x01): `data` is {@see RelayHttpResponseHead} JSON.
 *   - tag {@see self::TAG_BODY} (0x02): `data` is raw body bytes (<= {@see self::MAX_BODY_CHUNK}).
 *   - tag {@see self::TAG_END}  (0x03): `data` is empty; the response is complete.
 *     A payload with bytes after the tag is malformed and rejected.
 *
 * A producer emits exactly one HEAD, then zero or more BODY chunks, then one
 * END. The 1-byte tag keeps the wire fully compatible with the existing relay
 * frame codec (the chunk is just opaque payload to the binary framer), while
 * allowing a body of any size to stream across many <=65535-byte frames.
 *
 * The framing law itself lives once in {@see RelayHttpChunkFraming} (the
 * shared kernel behind the twin request/response codecs); this class is the
 * response-side surface: it keeps the public constants and static API and
 * supplies the adapter seams — the head type it serializes and the chunk type
 * it builds. The kernel carries the refusal labels through verbatim, so every
 * exception message this class raises names this codec exactly as it did
 * before the extraction.
 *
 * @package Phlix\Shared\Relay
 * @since 0.10.0
 */
final class RelayHttpResponseCodec
{
    /** HEAD chunk tag byte. */
    public const TAG_HEAD = RelayHttpChunkFraming::TAG_HEAD;

    /** BODY chunk tag byte. */
    public const TAG_BODY = RelayHttpChunkFraming::TAG_BODY;

    /** END chunk tag byte. */
    public const TAG_END = RelayHttpChunkFraming::TAG_END;

    /**
     * Largest body slice that fits one frame: 65535 payload bytes minus the
     * 1-byte chunk tag. Producers MUST split larger bodies on this boundary.
     */
    public const MAX_BODY_CHUNK = RelayHttpChunkFraming::MAX_BODY_CHUNK;

    /** Label the kernel puts on every framing refusal raised through this codec. */
    private const string LABEL = 'RelayHttpResponseCodec';

    /**
     * Encode the HEAD chunk for an HTTP_RESPONSE frame payload.
     *
     * @param RelayHttpResponseHead $head Response head (status + headers + length).
     *
     * @return string Payload bytes (tag + JSON).
     *
     * @throws \JsonException When the head cannot be JSON-encoded.
     *
     * @since 0.10.0
     */
    public static function encodeHead(RelayHttpResponseHead $head): string
    {
        return RelayHttpChunkFraming::encodeHead($head->toJson());
    }

    /**
     * Encode a BODY chunk for an HTTP_RESPONSE frame payload.
     *
     * @param string $bodyChunk Raw body slice (<= {@see self::MAX_BODY_CHUNK} bytes).
     *
     * @return string Payload bytes (tag + body).
     *
     * @throws \InvalidArgumentException When the slice exceeds {@see self::MAX_BODY_CHUNK}.
     *
     * @since 0.10.0
     */
    public static function encodeBody(string $bodyChunk): string
    {
        return RelayHttpChunkFraming::encodeBody($bodyChunk, self::LABEL);
    }

    /**
     * Encode the END chunk for an HTTP_RESPONSE frame payload.
     *
     * @return string Payload bytes (single tag byte).
     *
     * @since 0.10.0
     */
    public static function encodeEnd(): string
    {
        return RelayHttpChunkFraming::encodeEnd();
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
     * @param string $body Full response body bytes.
     *
     * @return list<string> Encoded BODY chunk payloads, in order.
     *
     * @since 0.10.0
     */
    public static function chunkBody(string $body): array
    {
        return RelayHttpChunkFraming::chunkBody($body, self::LABEL);
    }

    /**
     * Split a full body into BODY chunk payloads and yield them lazily.
     *
     * Memory-efficient alternative to {@see self::chunkBody()} for streaming
     * very large bodies. Yields encoded BODY chunk payloads one at a time.
     *
     * @param string $body Full response body bytes.
     *
     * @return \Generator<int, string> Yields encoded BODY chunk payloads, in order.
     *
     * @since 0.10.0
     */
    public static function chunkBodyIterator(string $body): \Generator
    {
        yield from RelayHttpChunkFraming::chunkBodyIterator($body, self::LABEL);
    }

    /**
     * Decode one HTTP_RESPONSE frame payload into a typed chunk.
     *
     * @param string $payload The frame payload (tag + data).
     *
     * @return RelayHttpResponseChunk
     *
     * @throws \InvalidArgumentException When the payload is empty, the tag is
     *                                  unknown, or an END chunk carries
     *                                  trailing bytes after the tag.
     *
     * @since 0.10.0
     */
    public static function decode(string $payload): RelayHttpResponseChunk
    {
        return RelayHttpChunkFraming::decode(
            $payload,
            self::LABEL,
            static fn (string $data): RelayHttpResponseChunk => new RelayHttpResponseChunk(
                RelayHttpResponseChunk::KIND_HEAD,
                RelayHttpResponseHead::fromJson($data),
                '',
            ),
            static fn (string $data): RelayHttpResponseChunk => new RelayHttpResponseChunk(
                RelayHttpResponseChunk::KIND_BODY,
                null,
                $data,
            ),
            static fn (): RelayHttpResponseChunk => new RelayHttpResponseChunk(
                RelayHttpResponseChunk::KIND_END,
                null,
                '',
            ),
        );
    }
}
