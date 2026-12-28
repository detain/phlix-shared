<?php

/**
 * Curl Arr Transport.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Arr\Transport;

use InvalidArgumentException;
use RuntimeException;

/**
 * Default, **blocking** cURL transport for the *arr API clients.
 *
 * This is the implementation {@see \Phlix\Shared\Arr\AbstractArrClient} falls back
 * to when no transport is injected, preserving the original synchronous behavior
 * for direct instantiation in CLI scripts and tests.
 *
 * WARNING — this transport calls `curl_exec()` synchronously and therefore BLOCKS.
 * It is **for CLI/test use only**. Inside an event loop (Workerman/Webman) a slow
 * *arr instance stalls the worker for the duration of the request; such consumers
 * MUST inject an async, non-blocking {@see ArrTransportInterface} implementation
 * instead (e.g. a `workerman/http-client`-backed transport in the consumer).
 * Keeping this blocking call behind the injected seam is what lets the shared
 * library honor its "zero I/O" charter.
 *
 * SHARED-HANDLE LAW — every instance's transfer runs on ONE process-wide
 * `private static ?\CurlHandle` (`self::$handle`), created lazily and
 * serialized between calls by `curl_reset()` at the start of each `request()`.
 * The handle is never `curl_close()`d: keeping it for the process lifetime is
 * the point (connection reuse is the only benefit this class offers), and it is
 * reclaimed at process exit. Consequences stated plainly: two instances are
 * two sets of options, not two sockets.
 *
 * RUNTIME TRUTH (phlix-shared-001) — an earlier revision of this law framed
 * the sharing hazard as coroutine interleaving across transfers on the one
 * handle under a curl-hooked runtime, with phlix-hub keeping this transport
 * "safe" behind its S425 position. That premise was false at the shipped
 * config: phlix-hub's start.php re-applies the curated `SwooleRuntime` hook
 * mask on every worker start, and that mask DROPS the curl hooks — there
 * `curl_exec` is an ordinary blocking syscall that stalls the worker (the
 * hazard named above), never a coroutine yield. Interleaving is not live
 * today; it is latent for an operator who points `coroutine.hook_flags`
 * toward `SWOOLE_HOOK_ALL`. To make that latent path fail loud instead of
 * corrupting, `request()` carries an IN-FLIGHT GUARD: while a transfer owns
 * the shared handle, starting a second one throws a RuntimeException naming
 * this law (a hooked `curl_exec` yields at I/O points, so overlap would mix
 * bodies, headers and write sinks mid-transfer). The guard is released in a
 * `finally`, so a failed or thrown transfer can never wedge the transport.
 * Making the handle per-instance would trade away the connection reuse
 * consumer-visibly, so the shared shape is kept, the in-flight law is
 * enforced at runtime, and both are pinned in `CurlArrTransportTest`.
 *
 * RESPONSE CAP (phlix-shared-032) — every transfer installs a
 * `CURLOPT_WRITEFUNCTION` sink that accepts chunks only up to
 * `$maxResponseBytes` and aborts (return 0 → CURLE_WRITE_ERROR) on the first
 * byte beyond it, so a runaway *arr response cannot grow the worker's memory
 * without bound. The default matches the house cap of
 * {@see \Phlix\Shared\Arr\TrashGuidesProvider} (32 MiB).
 *
 * FORK-SAFE HANDLE (phlix-shared-017) — the shared handle carries the pid of
 * the process that created it (`self::$handlePid`). A child forked after the
 * handle exists must NOT run transfers on it: it is the parent's connection,
 * and using it from two processes corrupts both sides' socket state. On a
 * `getmypid()` mismatch the handle is rebuilt fresh in the child; the
 * inherited object is deliberately not `curl_close()`d by name — dropping the
 * reference frees only the child's copy of the descriptors, so the parent's
 * live connections are untouched.
 *
 * METHOD/BODY LAW (finding phlix-shared-015 / step S-shared-011) — the
 * request body reaches the wire for every verb this transport models as
 * body-carrying: POST sends it via CURLOPT_POST + CURLOPT_POSTFIELDS; PUT
 * and DELETE send it via CURLOPT_CUSTOMREQUEST + CURLOPT_POSTFIELDS
 * (libcurl's `--data-binary -X PUT/DELETE` shape); any other verb except
 * GET sends a non-empty body that same custom-request way. GET is the one
 * verb that never carries a body — no POSTFIELDS entry is ever built for
 * it, so a $body passed on GET is dropped, deliberately (the *arr API
 * surface speaks no GET-with-body). Before this law the DELETE arm
 * silently DISCARDED its body argument while the async twins —
 * phlix-server's `WorkermanArrTransport` and phlix-hub's
 * `CoroutineArrTransport` — forwarded it: the same client call diverged
 * observably between the blocking and async transports. The blocking side
 * now matches; a DELETE with null/'' body attaches nothing and stays
 * byte-identical to the pre-law header-only request.
 *
 * SIGNAL-FREE TIMEOUTS (phlix-shared-056) — every option set pins
 * `CURLOPT_NOSIGNAL => 1`: without it, libcurl implements
 * `CURLOPT_TIMEOUT`/`CURLOPT_CONNECTTIMEOUT` with a `SIGALRM` handler on
 * blocking-resolver builds, which wrestles signals away from (or crashes)
 * signal-driven workers sharing the process. The cost of the pin: where
 * c-ares is unavailable, DNS resolution itself runs outside the timeout —
 * the connect-phase bound then covers the TCP+TLS handshake only.
 *
 * RESPONSE HEADERS (finding shared-050 / step S-shared-035) — a
 * `CURLOPT_HEADERFUNCTION` sink collects the final status block's headers
 * into the documented `headers` return key, so a `Retry-After` on a 429
 * reaches {@see \Phlix\Shared\Arr\AbstractArrClient} instead of dying on
 * the wire. Names keep their received spelling (the client looks them up
 * case-insensitively, per RFC 9110 §5.1); a name repeated with the same
 * spelling keeps the last value and case-differing spellings all survive
 * as distinct keys; the status line is not stored, and when an
 * informational (1xx) status line arrives mid-block the collection resets
 * so only the FINAL response block survives — the status the client
 * dispatches on is the last status line libcurl saw, and its headers are
 * the ones collected here. Header bytes are never capped by the body cap:
 * the cap counts what WRITEFUNCTION accepts, and libcurl feeds headers
 * through this separate sink.
 *
 * @package Phlix\Shared\Arr\Transport
 * @since 0.11.0
 */
final class CurlArrTransport implements ArrTransportInterface
{
    /**
     * Default response cap: 32 MiB — the same house value used by
     * {@see \Phlix\Shared\Arr\TrashGuidesProvider::MAX_RESPONSE_BYTES}.
     */
    public const DEFAULT_MAX_RESPONSE_BYTES = 33_554_432;

    /** @var \CurlHandle|null Reusable cURL handle (PHP 8.0+) — process-wide by
     *    design: see the SHARED-HANDLE LAW in the class docblock. */
    private static ?\CurlHandle $handle = null;

    /** @var int Pid that created {@see self::$handle}; a mismatch means the
     *    handle was inherited across a fork — rebuilt, never reused
     *    (FORK-SAFE HANDLE, phlix-shared-017). */
    private static int $handlePid = 0;

    /** @var bool True while a transfer owns the shared handle — the in-flight
     *    law of the SHARED-HANDLE LAW (phlix-shared-001). */
    private static bool $inFlight = false;

    /** @var int Bytes accepted by the current transfer's capped sink. */
    private int $receivedBytes = 0;

    /** @var string Body collected by the current transfer's capped sink. */
    private string $responseBody = '';

    /** @var bool Set when the sink refused a chunk — the response cap was hit. */
    private bool $responseOverflow = false;

    /** @var array<string,string> Response headers collected by the current
     *    transfer's header sink (final status block only). */
    private array $responseHeaders = [];

    /**
     * @param int $timeout Overall request timeout in seconds.
     * @param int $connectTimeout Connect-phase timeout in seconds: bounds how
     *     long the TCP+TLS handshake alone may stall, independent of $timeout.
     * @param int $maxResponseBytes Hard cap on collected response bytes; the
     *     transfer is aborted mid-body once this many bytes are exceeded
     *     (phlix-shared-032).
     * @throws InvalidArgumentException When $maxResponseBytes is not positive,
     *     or when either timeout knob is below one second (phlix-shared-014):
     *     0 reaches CURLOPT_TIMEOUT/CONNECTTIMEOUT as UNLIMITED, so a config
     *     typo silently deletes the deadline this class exists to impose.
     */
    public function __construct(
        private readonly int $timeout = 30,
        private readonly int $connectTimeout = 5,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES
    ) {
        if ($timeout < 1) {
            throw new InvalidArgumentException(
                'CurlArrTransport: timeout must be at least 1 second, got ' . $timeout
            );
        }
        if ($connectTimeout < 1) {
            throw new InvalidArgumentException(
                'CurlArrTransport: connectTimeout must be at least 1 second, got ' . $connectTimeout
            );
        }
        if ($maxResponseBytes < 1) {
            throw new InvalidArgumentException(
                'CurlArrTransport: maxResponseBytes must be positive, got ' . $maxResponseBytes
            );
        }
    }

    /**
     * {@inheritDoc}
     *
     * @param array<string> $headers
     * @return array{status:int, body:string, headers:array<string,string>}
     * @throws InvalidArgumentException On a programmer-error arm: an empty
     *     request URL or method is caller misuse, the same class of fault
     *     the constructor's non-positive-cap refusal names, and the two
     *     arms now speak that one dialect (phlix-shared-031 / PHP-007 —
     *     S-shared-022 unifies what used to throw RuntimeException here).
     * @throws RuntimeException On a transport-level cURL failure, when the
     *     response exceeds the configured byte cap, or when another transfer
     *     is already in flight on the shared handle.
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        if ($url === '') {
            throw new InvalidArgumentException('CurlArrTransport: empty request URL');
        }
        if ($method === '') {
            throw new InvalidArgumentException('CurlArrTransport: empty request method');
        }

        // In-flight guard (phlix-shared-001): checked BEFORE any handle touch,
        // so a refused overlap neither initializes nor mutates the shared
        // state of the transfer already running on it.
        if (self::$inFlight) {
            throw new RuntimeException(
                'CurlArrTransport: refusing to start a transfer — one is already in flight on the '
                . 'process-wide shared handle (see the SHARED-HANDLE LAW). Overlap would corrupt '
                . 'the live transfer on a curl-hooked runtime; inject an async transport instead.'
            );
        }
        self::$inFlight = true;

        try {
            $this->receivedBytes = 0;
            $this->responseBody = '';
            $this->responseOverflow = false;
            $this->responseHeaders = [];

            $options = $this->buildOptions($method, $url, $headers, $body);

            // FORK-SAFE HANDLE (phlix-shared-017): a handle stamped with a
            // foreign pid was inherited across a fork — it is the parent's
            // connection, and running a child transfer on it corrupts both
            // sides' socket state. Drop the reference (NO curl_close(): the
            // parent keeps its own descriptor) and rebuild fresh below.
            // (int) cast: getmypid() is int|false on unsupported platforms;
            // false can never equal the stored int stamp, so the mismatch
            // arm stays honest there too.
            $pid = (int) getmypid();
            if (self::$handle !== null && self::$handlePid !== $pid) {
                self::$handle = null;
            }

            if (self::$handle === null) {
                $handle = curl_init();
                if ($handle === false) {
                    throw new RuntimeException('curl_init() failed');
                }
                self::$handle = $handle;
                self::$handlePid = $pid;
            } else {
                curl_reset(self::$handle);
            }

            $ch = self::$handle;
            curl_setopt_array($ch, $options);

            // With CURLOPT_WRITEFUNCTION installed the body flows through the
            // capped sink; curl_exec's return value only signals success
            // (false = transport failure), so it is never read as the body.
            $execResult = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErrno = curl_errno($ch);
            $curlError = curl_error($ch);

            if ($this->responseOverflowed()) {
                throw new RuntimeException(
                    'cURL response exceeded the ' . $this->maxResponseBytes . '-byte cap'
                );
            }

            if ($execResult === false || $curlErrno !== 0) {
                throw new RuntimeException('cURL error: ' . $curlError, $curlErrno);
            }

            return [
                'status' => $httpCode,
                'body' => $this->responseBody,
                'headers' => $this->responseHeaders,
            ];
        } finally {
            self::$inFlight = false;
        }
    }

    /**
     * Did the capped sink abort the transfer?
     *
     * The flag is set by {@see writeChunk()} — a callback libcurl invokes
     * from inside curl_exec(), which no analyzer models as reachable from
     * this control flow. A direct property read here gets narrowed to the
     * literal `false` of the reset above (phpstan if.alwaysFalse / psalm
     * TypeDoesNotContainType), so the read crosses a method boundary whose
     * declared return type keeps it honestly bool.
     */
    private function responseOverflowed(): bool
    {
        return $this->responseOverflow;
    }

    /**
     * Capped sink for CURLOPT_WRITEFUNCTION (phlix-shared-032).
     *
     * Accepts chunks while the collected total stays within
     * $maxResponseBytes; on the chunk that would cross the cap it flags the
     * overflow and returns 0, making libcurl abort the transfer with
     * CURLE_WRITE_ERROR. Counting bytes actually received — a lying
     * Content-Length cannot defeat it (a header-based CURLOPT_MAXFILESIZE
     * trusts the server).
     *
     * @param mixed $handle The cURL handle passed by the extension (unused).
     * @param string $chunk Data received in this callback.
     * @return int Bytes accepted; 0 aborts the transfer.
     */
    private function writeChunk(mixed $handle, string $chunk): int
    {
        $size = strlen($chunk);
        if ($this->receivedBytes + $size > $this->maxResponseBytes) {
            $this->responseOverflow = true;

            return 0;
        }

        $this->receivedBytes += $size;
        $this->responseBody .= $chunk;

        return $size;
    }

    /**
     * Header sink for CURLOPT_HEADERFUNCTION (finding shared-050 / S-shared-035).
     *
     * Collects the response headers of the FINAL status block into
     * {@see self::$responseHeaders} as name => value. libcurl calls this
     * callback once per header line of every block it sees — including a
     * 1xx informational block ahead of the real response — so a status
     * line arriving here resets the collection: whatever headers belonged
     * to an earlier (informational) block are dropped, and the set that
     * survives is the one the returned status was sent with. Names keep
     * their received spelling (the client matches them case-insensitively,
     * per RFC 9110 §5.1); a name repeated with the SAME spelling keeps the
     * last value, while spellings differing only by case all survive as
     * distinct keys — collapsing them is the reader's case-insensitive job,
     * not this sink's, because a reader must never have to guess whether
     * the transport already rewrote what the server sent. A line
     * with no colon (the block's blank terminator, or an obs-fold
     * continuation we do not model) contributes nothing. The return value
     * must be the byte count consumed — returning anything else aborts
     * the transfer.
     *
     * @param mixed $handle The cURL handle passed by the extension (unused).
     * @param string $headerLine One raw header line, CRLF included.
     * @return int Bytes consumed from the header block.
     */
    private function collectHeader(mixed $handle, string $headerLine): int
    {
        $line = rtrim($headerLine, "\r\n");
        if (str_starts_with(strtolower($line), 'http/')) {
            // Status line: start the new block's collection clean.
            $this->responseHeaders = [];
        } else {
            $colon = strpos($line, ':');
            if ($colon !== false) {
                $name = trim(substr($line, 0, $colon));
                if ($name !== '') {
                    $this->responseHeaders[$name] = trim(substr($line, $colon + 1));
                }
            }
        }

        return strlen($headerLine);
    }

    /**
     * Builds the full cURL option set for one transfer.
     *
     * Applied to the shared handle right after `curl_reset()`, so every
     * security-relevant option (protocol pin, TLS verification, redirect
     * ban, capped sink) is restated on each request rather than inherited
     * from a previous transfer or from libcurl/php.ini defaults.
     *
     * @param array<string> $headers
     * @return array<int, mixed>
     */
    private function buildOptions(string $method, string $url, array $headers, ?string $body): array
    {
        $options = [
            CURLOPT_URL => $url,
            // Belt only: the body is collected by WRITEFUNCTION below. The
            // flag stays set so curl_exec's success value can never be a
            // silently-dropped unbounded buffer.
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            // Signal-free timeouts (phlix-shared-056): without this pin,
            // libcurl enforces CURLOPT_TIMEOUT/CONNECTTIMEOUT via a SIGALRM
            // handler on blocking-resolver builds — hostile to signal-driven
            // workers sharing the process. Resolver note: with NOSIGNAL set,
            // the timeout cannot interrupt a blocking DNS lookup unless
            // libcurl was built with a threaded resolver (or c-ares); on a
            // classic blocking-resolver build the connect-phase bound then
            // covers the TCP+TLS handshake only, and a hung resolver can
            // overshoot the timeout.
            CURLOPT_NOSIGNAL => 1,
            CURLOPT_HTTPHEADER => $headers,
            // Pin to HTTP/HTTPS only — reject file://, gopher://, ftp:// etc.
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // Redirect law (phlix-shared-027): never follow redirects, pinned
            // explicitly per this class's restated-every-option doctrine
            // rather than inherited from libcurl's default 0 — following a
            // 3xx would resend X-Api-Key to a host the *arr server (or an
            // attacker with a stored redirect) chose. MAXREDIRS 0 is the
            // second lock; REDIR_PROTOCOLS stays pinned in case a future
            // change ever re-enables following.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            // TLS verification stated explicitly rather than inherited from
            // libcurl defaults: the request carries the *arr API key, so a
            // build or php.ini that relaxed verification must not silently
            // downgrade this transport. VERIFYHOST 2 = the name must match.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Capped response sink (phlix-shared-032): body arrives through
            // writeChunk(), bounded by $maxResponseBytes there.
            CURLOPT_WRITEFUNCTION => \Closure::fromCallable([$this, 'writeChunk']),
            // Response-header sink (finding shared-050 / S-shared-035):
            // headers arrive through collectHeader() on a SEPARATE channel,
            // so the body cap never counts them and a Retry-After reaches
            // the caller. Set alongside the body sink in the restated
            // option set, never inherited.
            CURLOPT_HEADERFUNCTION => \Closure::fromCallable([$this, 'collectHeader']),
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = (string) $body;
        } elseif ($method === 'PUT') {
            $options[CURLOPT_CUSTOMREQUEST] = 'PUT';
            $options[CURLOPT_POSTFIELDS] = (string) $body;
        } elseif ($method === 'DELETE') {
            // METHOD/BODY LAW (finding phlix-shared-015 / step S-shared-011):
            // the body argument is no longer discarded. POSTFIELDS under the
            // override verb is libcurl's `--data-binary -X DELETE` shape —
            // what the async transports already send, so the same client
            // call no longer diverges between blocking and async. A DELETE
            // with null/'' body attaches nothing: byte-identical to the
            // pre-law header-only request.
            $options[CURLOPT_CUSTOMREQUEST] = 'DELETE';
            if ($body !== null && $body !== '') {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
        } elseif ($method !== 'GET') {
            $options[CURLOPT_CUSTOMREQUEST] = $method;
            if ($body !== null && $body !== '') {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
        }

        return $options;
    }
}
