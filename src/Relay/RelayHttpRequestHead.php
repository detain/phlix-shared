<?php

/**
 * Relay HTTP Request Head.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Relay;

use InvalidArgumentException;

use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Immutable head of an HTTP request proxied over the relay tunnel.
 *
 * Carried as the JSON of the HEAD chunk inside an
 * {@see RelayFrameType::HTTP_REQUEST} frame (hub → server). The body itself
 * follows in one or more BODY chunks and a terminating END chunk, so a request
 * larger than a single 65535-byte frame streams across several frames without
 * ever buffering the whole body in one payload.
 *
 * JSON shape:
 *   {"method":"POST","path":"/api/v1/libraries","query":"a=1",
 *    "headers":{"Content-Type":"application/json"}}
 *
 * Unlike {@see RelayHttpRequest}, this DTO carries NO body — the body is
 * streamed separately via BODY chunks. This allows large PUT/PATCH/POST
 * bodies to be sent efficiently without base64 encoding overhead.
 *
 * SECURITY CONTRACT — `fromJson()` validates wire SHAPE only. The method is
 * checked non-empty, the path only starts with `/`, and every header pair
 * only has to be strings; there is NO method allowlist, NO traversal/encoding
 * denylist, NO control-character screen (a header value or the query may
 * carry CR/LF/NUL/DEL right through this parser), and NO trust-header
 * stripping here — `authorization`, `cookie`, `x-forwarded-for` and
 * `x-phlix-relay-user` all parse through as perfectly valid strings. This
 * deferral is deliberate: the gate for this frame belongs to
 * {@see RelayHttpRequest} (`ALLOWED_METHODS`, `assertSafe()`,
 * `STRIPPED_HEADERS`) — `assertSafe()` covers the WHOLE head (method, path,
 * query, and every header name and value) and is applied when the consumer
 * RECONSTITUTES the accumulated HEAD+BODY stream into that envelope — the
 * server-side pattern (call `assertSafe()` and forward only
 * `withoutForbiddenHeaders()` at END). Consumers MUST NOT dispatch on, auth
 * off, or trust any parsed field of a head in isolation; producers SHOULD
 * construct heads only from an already gated `RelayHttpRequest`. A consumer
 * that trusts this parser directly inherits path traversal, method
 * smuggling, header/query control-byte injection, and credential-header
 * injection from an untrusted hub → server wire.
 *
 * {@see self::fromJsonGated()} exists so the parse surface cannot be used
 * wrong by a consumer that holds only the HEAD chunk and has no envelope-
 * reconstitution step of its own: it runs this parser and applies the
 * envelope's {@see RelayHttpRequest::assertSafe()} gate before handing the
 * head back, so an unsafe head is refused instead of returned. Trust-
 * bearing header REMOVAL still belongs to the caller in both paths — the
 * gate decides, it never rewrites (see {@see self::fromJsonGated()}).
 *
 * @package Phlix\Shared\Relay
 * @since 0.17.0
 */
final readonly class RelayHttpRequestHead
{
    /**
     * Maximum nesting depth accepted by json_decode when parsing the wire envelope.
     * Set to 512 to match Manifest::fromJson. The 64KB frame cap bounds overall size,
     * so depth is not a security concern here.
     */
    public const MAX_JSON_DEPTH = 512;

    /**
     * @param string                $method  Upper-case HTTP method (GET/POST/PUT/PATCH/DELETE/…).
     * @param string                $path    Request path (no query string), e.g. /api/v1/libraries.
     * @param string                $query   Raw query string without the leading '?' (may be '').
     * @param array<string, string> $headers Request headers (name => value).
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query,
        public array $headers,
    ) {
    }

    /**
     * Serialize the head to its JSON representation.
     *
     * @return string JSON text.
     *
     * @throws \JsonException When encoding fails.
     *
     * @since 0.17.0
     */
    public function toJson(): string
    {
        return json_encode([
            'method' => $this->method,
            'path' => $this->path,
            'query' => $this->query,
            'headers' => (object) $this->headers,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Parse a head JSON string.
     *
     * Shape-only validation — see the class SECURITY CONTRACT: the result is
     * not gated until reconstituted through
     * {@see RelayHttpRequest::assertSafe()}. For a one-call parse that will
     * not hand back an ungated head, use {@see self::fromJsonGated()}.
     *
     * @param string $json JSON text from a HEAD chunk.
     *
     * @return self
     *
     * @throws InvalidArgumentException When the JSON is malformed or a field is wrong-typed.
     *
     * @since 0.17.0
     */
    public static function fromJson(string $json): self
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('RelayHttpRequestHead: malformed JSON: ' . $e->getMessage());
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('RelayHttpRequestHead: JSON must be an object.');
        }

        $method = $decoded['method'] ?? null;
        $path = $decoded['path'] ?? null;
        $query = $decoded['query'] ?? '';
        $rawHeaders = $decoded['headers'] ?? [];

        if (!is_string($method) || $method === '') {
            throw new InvalidArgumentException('RelayHttpRequestHead: "method" must be a non-empty string.');
        }
        if (!is_string($path) || $path === '') {
            throw new InvalidArgumentException('RelayHttpRequestHead: "path" must be a non-empty string.');
        }
        if ($path[0] !== '/') {
            throw new InvalidArgumentException('RelayHttpRequestHead: "path" must start with "/".');
        }
        if (!is_string($query)) {
            throw new InvalidArgumentException('RelayHttpRequestHead: "query" must be a string.');
        }
        if (!is_array($rawHeaders)) {
            throw new InvalidArgumentException('RelayHttpRequestHead: "headers" must be an object.');
        }

        $headers = [];
        foreach ($rawHeaders as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException('RelayHttpRequestHead: header names and values must be strings.');
            }
            $headers[$name] = $value;
        }

        return new self($method, $path, $query, $headers);
    }

    /**
     * Parse a head JSON string and gate the result through
     * {@see RelayHttpRequest::assertSafe()} before returning it — the
     * fail-safe sibling of {@see self::fromJson()} for consumers that hold
     * only the HEAD chunk and have no envelope-reconstitution step in which
     * they would call `assertSafe()` themselves.
     *
     * The gate is NOT re-implemented here: the parsed method, path, query
     * and every header name/value are loaded into a zero-body
     * {@see RelayHttpRequest} probe and screened by the single canonical
     * gate. `assertSafe()` inspects head fields only (never the body), so
     * the probe envelope adds nothing the head does not already carry. A
     * gated parse therefore refuses: any method outside
     * {@see RelayHttpRequest::ALLOWED_METHODS}; a path that is protocol-
     * relative, contains '..', a NUL byte, a backslash, '://', a query
     * string, a fragment, or any control/DEL byte — in the raw path and in
     * every percent-decoding layer of it — or a path encoded deeper than
     * the gate inspects; and any control/DEL byte in the query or in a
     * header name or value.
     *
     * The gate decides, it never rewrites: fields pass through verbatim
     * (verbatim-raw-path law), and trust-bearing headers
     * ({@see RelayHttpRequest::STRIPPED_HEADERS}) are NOT stripped —
     * `authorization`, `cookie`, `x-forwarded-for` and `x-phlix-relay-user`
     * survive a gated parse as clean strings because the consumer owns
     * identity injection. Callers forwarding the head must still filter
     * those names with {@see RelayHttpRequest::isForbiddenHeader()} (or
     * {@see RelayHttpRequest::withoutForbiddenHeaders()} once the body is
     * accumulated) before dispatch — exactly as in the server-side
     * reconstitution pattern.
     *
     * @param string $json JSON text from a HEAD chunk.
     *
     * @return self A head that is shape-valid AND head-gated.
     *
     * @throws InvalidArgumentException On malformed or wrong-shaped JSON
     *                                  (messages prefixed
     *                                  "RelayHttpRequestHead:") or on a
     *                                  refused field (the gate's own
     *                                  messages, prefixed "RelayHttpRequest:").
     */
    public static function fromJsonGated(string $json): self
    {
        $head = self::fromJson($json);

        (new RelayHttpRequest($head->method, $head->path, $head->query, $head->headers, ''))->assertSafe();

        return $head;
    }

    /**
     * Return a copy of this head with the Content-Length header set/updated.
     *
     * This is the ONLY sanctioned way a Content-Length enters a relay head:
     * {@see RelayHttpRequest::assertSafe()} refuses every other
     * caller-supplied spelling of the framing headers (see
     * RelayHttpRequest::FRAMING_HEADERS law), and this method writes the
     * one exact-case name the gate lets through.
     *
     * @param int $contentLength The body size in bytes; must be non-negative.
     *
     * @return self A new instance with the Content-Length header added/updated.
     *
     * @throws InvalidArgumentException When $contentLength is negative — a
     *                                  negative framing value is itself a
     *                                  request-splitting payload, and the
     *                                  sibling {@see RelayHttpResponseHead}
     *                                  has always refused it (shared-016).
     *
     * @since 0.17.0
     */
    public function withBodySize(int $contentLength): self
    {
        if ($contentLength < 0) {
            throw new InvalidArgumentException('RelayHttpRequestHead: body size must be non-negative.');
        }

        $headers = $this->headers;
        $headers['Content-Length'] = (string) $contentLength;

        return new self($this->method, $this->path, $this->query, $headers);
    }
}
