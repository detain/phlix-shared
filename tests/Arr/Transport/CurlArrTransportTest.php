<?php

/**
 * Curl Arr Transport Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Arr\Transport;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Phlix\Shared\Arr\AbstractArrClient;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use Phlix\Shared\Arr\Transport\CurlArrTransport;
use RuntimeException;

/**
 * Test-local exposure seam: the client-leg pins in this file must drive the
 * protected GET of an {@see AbstractArrClient} double, and the anon client
 * that provides it is unnameable — so its one public probe method is typed
 * through this interface. Same idiom as ExposedArrFetchClient in
 * tests/Arr/AbstractArrClientTest.php, kept local so this step stays inside
 * its locked files.
 */
interface ArrClientProbe
{
    /**
     * @param string $path Arbitrary API path the test wants request() to see.
     *
     * @return array<array-key, mixed>
     */
    public function probe(string $path): array;
}

/**
 * Unit tests for CurlArrTransport.
 *
 * Tests protocol pinning (CURLOPT_PROTOCOLS, CURLOPT_REDIR_PROTOCOLS), explicit
 * TLS verification (CURLOPT_SSL_VERIFYPEER/VERIFYHOST) and connect timeout
 * (CURLOPT_CONNECTTIMEOUT) are properly configured, alongside the SHARED-HANDLE
 * LAW family: the in-flight guard (phlix-shared-001), the explicit redirect ban
 * and the capped response sink (phlix-shared-027 / phlix-shared-032), plus an
 * anti-rot pin that the disproven "runtime hooks curl" docblock premise cannot
 * creep back into the three Arr classes.
 *
 * The cap family carries an end-to-end loopback pin besides the reflection
 * pins: a real over-cap response must surface the DEDICATED cap-naming error
 * from request() itself, not the generic cURL-error branch (S-shared-01 r1
 * Minor cure — the out-of-band "loopback php -S harness" mutation proof in the
 * commit body becomes a committed, re-runnable conviction here).
 *
 * The same loopback harness now runs the SUCCESS leg too (phlix-shared-034):
 * a real under-cap 200 is collected, returned and — critically — the transfer
 * is run TWICE on one transport so the handle-reuse/reset path executes under
 * a passing response instead of only under a rejected one. Alongside it sit
 * the transport's own correctness batch: the timeout-knob floor
 * (phlix-shared-014), the CURLOPT_NOSIGNAL pin (phlix-shared-056), the
 * fork-safe pid stamp on the shared handle (phlix-shared-017), and the two
 * client-leg arms that share this seam — non-2xx statuses outside the named
 * arms classified as transport errors (phlix-shared-013) and the CR/LF
 * refusal extended from the API key to the baseUrl (phlix-shared-061).
 *
 * The METHOD/BODY LAW family (phlix-shared-015 / S-shared-011) pins the
 * verb arms of buildOptions(): DELETE now forwards its body argument —
 * the blocking transport used to silently discard it while the async
 * twins sent it — and GET still never carries a body. Proven by a
 * reflection matrix over the option set and end-to-end by a loopback
 * witness server that records the exact bytes each request put on the
 * wire, so "the body argument is dropped" cannot creep back.
 *
 * @package Phlix\Shared\Tests\Arr\Transport
 * @since 0.11.0
 */
class CurlArrTransportTest extends TestCase
{
    /**
     * Source of the throwaway loopback HTTP child used by the end-to-end cap
     * pin below. Written to a private scratch file at runtime (never
     * committed) and started with proc_open([PHP_BINARY, script, port,
     * witness]); the test's finally block terminates it on every exit path.
     * Lifecycle mirrors tests/Support/Arr/trash_guides_redirect_server.php:
     * bind the reserved 127.0.0.1 port, report READY on stdout, answer exactly
     * one request with a fixed 2048-byte body — strictly more than the 64-byte
     * cap the test installs — log the SERVED witness to disk BEFORE the
     * response bytes, then exit; idle accept of 5 s and a 20 s hard wall keep
     * an orphan impossible if the parent dies mid-transfer.
     */
    private const OVER_CAP_SERVER_SCRIPT = <<<'PHP'
<?php
declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$witnessPath = (string) ($argv[2] ?? '');
if ($port <= 0 || $witnessPath === '') {
    fwrite(STDERR, "usage: <port> <witnessPath>\n");
    exit(1);
}

$listener = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($listener === false) {
    fwrite(STDERR, "bind fail $errno $errstr\n");
    exit(1);
}
fwrite(STDOUT, "READY\n");

$deadline = time() + 20;
while (time() < $deadline) {
    $connection = @stream_socket_accept($listener, 5);
    if ($connection === false) {
        break;
    }

    // Drain the request headers so the client sees a well-formed exchange.
    while (($headerLine = fgets($connection, 1024)) !== false && $headerLine !== "\r\n") {
        // no-op: the response is fixed; request headers are irrelevant
    }

    $body = str_repeat('A', 2048);
    $response = "HTTP/1.1 200 OK\r\n"
        . "Content-Type: application/json\r\n"
        . "Content-Length: " . strlen($body) . "\r\n"
        . "Connection: close\r\n"
        . "\r\n" . $body;

    // Log BEFORE answering: the SERVED line exists on disk before the
    // response bytes can reach the client (precedent witness law).
    file_put_contents($witnessPath, "SERVED\n", FILE_APPEND);
    fwrite($connection, $response);
    fclose($connection);
    break;
}

fclose($listener);
exit(0);
PHP;

    /**
     * Source of the loopback HTTP child used by the success-leg pin below
     * (phlix-shared-034). Same lifecycle discipline as OVER_CAP_SERVER_SCRIPT
     * — bind the reserved 127.0.0.1 port, report READY on stdout, log the
     * SERVED witness to disk BEFORE each response (precedent witness law),
     * idle accept of 5 s and a 20 s hard wall — with one difference that the
     * pin requires: it answers exactly TWO requests. Each gets a well-formed
     * under-cap 200 body, so the transport's first transfer creates the
     * shared handle and the second runs the curl_reset() reuse leg under a
     * PASSING response, not only under a rejected one.
     */
    private const SUCCESS_SERVER_SCRIPT = <<<'PHP'
<?php
declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$witnessPath = (string) ($argv[2] ?? '');
if ($port <= 0 || $witnessPath === '') {
    fwrite(STDERR, "usage: <port> <witnessPath>\n");
    exit(1);
}

$listener = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($listener === false) {
    fwrite(STDERR, "bind fail $errno $errstr\n");
    exit(1);
}
fwrite(STDOUT, "READY\n");

$body = '{"ok":true}';
$served = 0;
$deadline = time() + 20;
while ($served < 2 && time() < $deadline) {
    $connection = @stream_socket_accept($listener, 5);
    if ($connection === false) {
        break;
    }

    // Drain the request headers so the client sees a well-formed exchange.
    while (($headerLine = fgets($connection, 1024)) !== false && $headerLine !== "\r\n") {
        // no-op: the response is fixed; request headers are irrelevant
    }

    $response = "HTTP/1.1 200 OK\r\n"
        . "Content-Type: application/json\r\n"
        . "Content-Length: " . strlen($body) . "\r\n"
        . "Connection: close\r\n"
        . "\r\n" . $body;

    file_put_contents($witnessPath, "SERVED\n", FILE_APPEND);
    $served++;
    fwrite($connection, $response);
    fclose($connection);
}

fclose($listener);
exit(0);
PHP;

    /**
     * Source of the loopback HTTP child used by the METHOD/BODY LAW pins
     * below (phlix-shared-015 / S-shared-011). Same lifecycle discipline as
     * SUCCESS_SERVER_SCRIPT — bind the reserved 127.0.0.1 port, report READY
     * on stdout, log the witness to disk BEFORE each response (precedent
     * witness law), idle accept of 5 s and a 20 s hard wall — with one
     * difference that this pin requires: it PARSES each request and records
     * `REQ|<method>|<body>|` verbatim, answering exactly THREE requests with
     * a well-formed under-cap 200. The witness bytes are the conviction: a
     * transport that discards its body argument (the pre-law DELETE arm)
     * leaves `REQ|DELETE||` where the pin demands the sent JSON.
     */
    private const BODY_ECHO_SERVER_SCRIPT = <<<'PHP'
<?php
declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$witnessPath = (string) ($argv[2] ?? '');
if ($port <= 0 || $witnessPath === '') {
    fwrite(STDERR, "usage: <port> <witnessPath>\n");
    exit(1);
}

$listener = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($listener === false) {
    fwrite(STDERR, "bind fail $errno $errstr\n");
    exit(1);
}
fwrite(STDOUT, "READY\n");

$served = 0;
$deadline = time() + 20;
while ($served < 3 && time() < $deadline) {
    $connection = @stream_socket_accept($listener, 5);
    if ($connection === false) {
        break;
    }
    stream_set_timeout($connection, 3);

    $requestLine = fgets($connection, 1024);
    if ($requestLine === false) {
        fclose($connection);
        break;
    }
    $method = trim(explode(' ', (string) $requestLine)[0]);

    $contentLength = 0;
    while (($headerLine = fgets($connection, 1024)) !== false && $headerLine !== "\r\n") {
        if (preg_match('/^Content-Length:\s*(\d+)/i', trim((string) $headerLine), $m) === 1) {
            $contentLength = (int) $m[1];
        }
    }

    $body = '';
    $remaining = $contentLength;
    while ($remaining > 0) {
        $chunk = fread($connection, $remaining);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $body .= $chunk;
        $remaining -= strlen($chunk);
    }

    $response = "HTTP/1.1 200 OK\r\n"
        . "Content-Type: application/json\r\n"
        . "Content-Length: 11\r\n"
        . "Connection: close\r\n"
        . "\r\n{\"ok\":true}";

    file_put_contents($witnessPath, "REQ|$method|$body|\nSERVED\n", FILE_APPEND);
    $served++;
    fwrite($connection, $response);
    fclose($connection);
}

fclose($listener);
exit(0);
PHP;

    /**
     * Source of the loopback HTTP child used by the RESPONSE HEADERS pin
     * below (finding shared-050 / S-shared-035). Same lifecycle discipline as
     * SUCCESS_SERVER_SCRIPT — bind the reserved 127.0.0.1 port, report READY
     * on stdout, log the SERVED witness to disk BEFORE each response
     * (precedent witness law), idle accept of 5 s and a 20 s hard wall — with
     * the two differences this pin requires: it answers exactly TWO requests,
     * routed by path, and each response carries response headers of its own.
     * `/ok` is a 200 with an `X-Ok` header (the success leg: the sink must
     * populate on a normal response too, not only on the error the finding
     * names); `/limited` is a 429 carrying `Retry-After: 7` — the header the
     * finding says was invisible to the client, served here over a real
     * socket so the conviction is that libcurl's header channel reaches the
     * documented return key, not that a fake was written to agree with it.
     */
    private const RETRY_AFTER_SERVER_SCRIPT = <<<'PHP'
<?php
declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$witnessPath = (string) ($argv[2] ?? '');
if ($port <= 0 || $witnessPath === '') {
    fwrite(STDERR, "usage: <port> <witnessPath>\n");
    exit(1);
}

$listener = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($listener === false) {
    fwrite(STDERR, "bind fail $errno $errstr\n");
    exit(1);
}
fwrite(STDOUT, "READY\n");

$served = 0;
$deadline = time() + 20;
while ($served < 2 && time() < $deadline) {
    $connection = @stream_socket_accept($listener, 5);
    if ($connection === false) {
        break;
    }
    stream_set_timeout($connection, 3);

    $requestLine = fgets($connection, 1024);
    if ($requestLine === false) {
        fclose($connection);
        break;
    }
    $path = trim(explode(' ', (string) $requestLine)[1] ?? '/');

    // Drain the request headers so the client sees a well-formed exchange.
    while (($headerLine = fgets($connection, 1024)) !== false && $headerLine !== "\r\n") {
        // no-op: the response is chosen by path alone
    }

    if ($path === '/limited') {
        $body = '{"error":"too many requests"}';
        $response = "HTTP/1.1 429 Too Many Requests\r\n"
            . "Content-Type: application/json\r\n"
            . "Retry-After: 7\r\n"
            . "X-RateLimit-Remaining: 0\r\n"
            . "Content-Length: " . strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . "\r\n" . $body;
    } else {
        $body = '{"ok":true}';
        $response = "HTTP/1.1 200 OK\r\n"
            . "Content-Type: application/json\r\n"
            . "X-Ok: yes\r\n"
            . "Content-Length: " . strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . "\r\n" . $body;
    }

    file_put_contents($witnessPath, "SERVED|$path|\n", FILE_APPEND);
    $served++;
    fwrite($connection, $response);
    fclose($connection);
}

fclose($listener);
exit(0);
PHP;

    /**
     * Tests that the transport rejects file:// URLs via protocol pinning.
     * cURL should fail because CURLOPT_PROTOCOLS is set to HTTP|HTTPS only.
     */
    public function testRejectsFileProtocol(): void
    {
        $transport = new CurlArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/cURL error|Protocol .* not supported/i');

        $transport->request('GET', 'file:///etc/passwd', [], null);
    }

    /**
     * Tests that the transport rejects gopher:// URLs via protocol pinning.
     */
    public function testRejectsGopherProtocol(): void
    {
        $transport = new CurlArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/cURL error|Protocol .* not supported/i');

        $transport->request('GET', 'gopher://example.com/', [], null);
    }

    /**
     * Tests that the transport rejects ftp:// URLs via protocol pinning.
     */
    public function testRejectsFtpProtocol(): void
    {
        $transport = new CurlArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/cURL error|Protocol .* not supported/i');

        $transport->request('GET', 'ftp://example.com/file.txt', [], null);
    }

    /**
     * Verifies CURLOPT_CONNECTTIMEOUT is set to the expected default (5s).
     * Uses reflection to inspect the private property.
     */
    public function testDefaultConnectTimeoutIsSet(): void
    {
        $transport = new CurlArrTransport(30, 5);

        $reflection = new \ReflectionClass($transport);
        $prop = $reflection->getProperty('connectTimeout');

        $this->assertSame(5, $prop->getValue($transport));
    }

    /**
     * Verifies custom connect timeout is respected.
     */
    public function testCustomConnectTimeoutIsRespected(): void
    {
        $transport = new CurlArrTransport(30, 10);

        $reflection = new \ReflectionClass($transport);
        $prop = $reflection->getProperty('connectTimeout');

        $this->assertSame(10, $prop->getValue($transport));
    }

    /**
     * Tests that a request to an unreachable address fails within the connect
     * timeout window rather than the full request timeout — proving
     * CURLOPT_CONNECTTIMEOUT is actually being used.
     *
     * Uses 0.0.0.0:1 which is never routable. The connect should fail quickly
     * (within connect timeout) rather than waiting for the full timeout.
     */
    public function testConnectTimeoutIsEnforced(): void
    {
        $transport = new CurlArrTransport(30, 2); // 2s connect timeout

        $start = microtime(true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cURL error');

        try {
            $transport->request('GET', 'http://0.0.0.0:1/', [], null);
        } finally {
            $elapsed = microtime(true) - $start;
            // Should fail within ~2 seconds (connect timeout), not 30 (full timeout)
            $this->assertLessThan(
                10, // Generous upper bound to avoid flakiness
                $elapsed,
                'Request should fail within connect timeout, not full request timeout'
            );
        }
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function everyMethodShape(): array
    {
        return [
            'GET' => ['GET', null],
            'POST' => ['POST', '{}'],
            'PUT' => ['PUT', '{}'],
            'DELETE' => ['DELETE', null],
            'custom verb' => ['PATCH', '{}'],
        ];
    }

    /**
     * TLS verification is stated explicitly on every transfer (the shared
     * handle is curl_reset() between calls, and libcurl/php.ini defaults are
     * not a contract): VERIFYPEER true and VERIFYHOST 2 (name must match),
     * alongside the protocol pin, for every method branch.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('everyMethodShape')]
    public function test_tls_verification_is_explicit_for_every_method(string $method, ?string $body): void
    {
        $build = new \ReflectionMethod(CurlArrTransport::class, 'buildOptions');
        /** @var array<int, mixed> $options */
        $options = $build->invoke(new CurlArrTransport(), $method, 'https://arr.example/api', [], $body);

        $this->assertArrayHasKey(CURLOPT_SSL_VERIFYPEER, $options);
        $this->assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
        $this->assertArrayHasKey(CURLOPT_SSL_VERIFYHOST, $options);
        $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
    }

    /**
     * The SHARED-HANDLE LAW (class docblock) is a declaration-level property:
     * the handle is `private static`, and NO per-instance handle exists. This
     * pins the shape — converting to a per-instance handle (dropping the
     * process-wide connection reuse) must be a deliberate, law-updating move,
     * not an accident this suite would silently tolerate.
     */
    public function test_the_shared_handle_is_process_wide_by_declaration(): void
    {
        $class = new \ReflectionClass(CurlArrTransport::class);
        $property = $class->getProperty('handle');

        $this->assertTrue($property->isStatic(), 'handle must be static (one per process).');
        $this->assertTrue($property->isPrivate(), 'handle must stay private.');
        $this->assertStringContainsString(
            'CurlHandle',
            (string) $property->getType(),
            'handle type must remain ?CurlHandle.'
        );

        $nonStatic = [];
        foreach ($class->getProperties() as $candidate) {
            if (!$candidate->isStatic()) {
                $nonStatic[] = $candidate->getName();
            }
        }
        $this->assertNotContains(
            'handle',
            $nonStatic,
            'No instance-level handle may coexist with the static sharing law.'
        );
    }

    /**
     * Functional proof of the same law: after a fresh (null) start, two
     * separate transport instances land their transfers on the SAME handle
     * object — instance B reuses (via curl_reset) what instance A created.
     * Uses a file:// URL, which the protocol pin rejects after the handle is
     * acquired, so no network or listening socket is involved.
     */
    public function test_two_instances_share_one_curl_handle(): void
    {
        $property = new \ReflectionProperty(CurlArrTransport::class, 'handle');
        $property->setValue(null, null); // deterministic start: force creation on call A

        $a = new CurlArrTransport(1, 1);
        $b = new CurlArrTransport(1, 1);

        try {
            try {
                $a->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                // The only legitimate outcome: transport-level cURL rejection.
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            /** @var mixed $handleA */
            $handleA = $property->getValue(null);
            $this->assertInstanceOf(\CurlHandle::class, $handleA);

            try {
                $b->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            /** @var mixed $handleB */
            $handleB = $property->getValue(null);

            $this->assertInstanceOf(\CurlHandle::class, $handleB);
            $this->assertSame(
                spl_object_id($handleA),
                spl_object_id($handleB),
                'Both instances must run on the one shared static handle.'
            );
        } finally {
            // Leave no cross-test residue: the class keeps the handle for the
            // process by design, but this test created it deliberately early.
            $property->setValue(null, null);
        }
    }

    /**
     * In-flight guard (phlix-shared-001): with a transfer already owning the
     * shared handle, request() must refuse — BEFORE touching the handle. The
     * handle is forced null first, so a guard that failed to short-circuit
     * would curl_init() and the null-assertion below would convict it. The
     * refusal message must name the law ("in flight").
     */
    public function test_in_flight_guard_refuses_overlap_before_touching_the_handle(): void
    {
        $class = new \ReflectionClass(CurlArrTransport::class);
        $inFlight = $class->getProperty('inFlight');
        $handle = $class->getProperty('handle');

        $inFlight->setValue(null, true);
        $handle->setValue(null, null);

        try {
            $transport = new CurlArrTransport();
            try {
                $transport->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('the in-flight guard must refuse an overlapping transfer.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('in flight', $e->getMessage());
            }
            $this->assertNull(
                $handle->getValue(null),
                'The guard must fire before curl_init(): a refused overlap leaves no handle behind.'
            );
        } finally {
            $inFlight->setValue(null, false);
            $handle->setValue(null, null);
        }
    }

    /**
     * In-flight guard release law (phlix-shared-001): the flag is held for the
     * duration of a transfer and freed in a `finally` — a thrown transport
     * error must never wedge the class into permanent refusal. file:// fails
     * after the guard engaged, so this exercises the failure-path release.
     */
    public function test_in_flight_guard_releases_after_a_failed_transfer(): void
    {
        $class = new \ReflectionClass(CurlArrTransport::class);
        $inFlight = $class->getProperty('inFlight');
        $handle = $class->getProperty('handle');

        $inFlight->setValue(null, false);

        try {
            $transport = new CurlArrTransport(1, 1);
            try {
                $transport->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            $this->assertFalse(
                $inFlight->getValue(null),
                'A failed transfer must release the in-flight guard (finally law).'
            );
        } finally {
            $inFlight->setValue(null, false);
            $handle->setValue(null, null);
        }
    }

    /**
     * Structural pin of the sharing law's enforcement: the guard flag is
     * `private static` (process-wide like the handle itself) — an
     * instance-level flag would not serialize anything.
     */
    public function test_in_flight_guard_is_process_wide_by_declaration(): void
    {
        $property = (new \ReflectionClass(CurlArrTransport::class))->getProperty('inFlight');

        $this->assertTrue($property->isStatic(), 'inFlight must be static (one per process, like the handle).');
        $this->assertTrue($property->isPrivate(), 'inFlight must stay private.');
        $this->assertStringContainsString('bool', (string) $property->getType());
    }

    /**
     * Redirect ban + capped sink are restated explicitly on every option set
     * (phlix-shared-027 / phlix-shared-032): FOLLOWLOCATION is pinned false
     * (not merely absent, so a future default change or merged option set
     * cannot flip it silently), MAXREDIRS 0 is the second lock, and the
     * WRITEFUNCTION entry is a real closure.
     */
    public function test_redirect_ban_and_capped_sink_are_pinned_in_options(): void
    {
        $build = new \ReflectionMethod(CurlArrTransport::class, 'buildOptions');
        /** @var array<int, mixed> $options */
        $options = $build->invoke(new CurlArrTransport(), 'GET', 'https://arr.example/api', [], null);

        $this->assertArrayHasKey(CURLOPT_FOLLOWLOCATION, $options);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertArrayHasKey(CURLOPT_MAXREDIRS, $options);
        $this->assertSame(0, $options[CURLOPT_MAXREDIRS]);
        $this->assertArrayHasKey(CURLOPT_WRITEFUNCTION, $options);
        $this->assertInstanceOf(\Closure::class, $options[CURLOPT_WRITEFUNCTION]);
    }

    /**
     * Cap arithmetic (phlix-shared-032): the sink accepts chunks while the
     * collected total stays within the cap and refuses, exactly, the first
     * byte beyond it — 5+5 on a 10-byte cap pass, the 11th byte returns 0
     * (CURLE_WRITE_ERROR abort) and flags the overflow; a refused chunk is
     * never partially kept.
     */
    public function test_write_function_caps_the_collected_response_at_the_limit(): void
    {
        $transport = new CurlArrTransport(1, 1, 10);
        $class = new \ReflectionClass($transport);
        $received = $class->getProperty('receivedBytes');
        $body = $class->getProperty('responseBody');
        $overflow = $class->getProperty('responseOverflow');
        $write = $class->getMethod('writeChunk');

        $this->assertSame(5, $write->invoke($transport, null, '12345'));
        $this->assertSame(5, $write->invoke($transport, null, '67890'));
        $this->assertSame(10, $received->getValue($transport));
        $this->assertSame('1234567890', $body->getValue($transport));
        $this->assertFalse($overflow->getValue($transport));

        $this->assertSame(0, $write->invoke($transport, null, 'x'));
        $this->assertTrue($overflow->getValue($transport));
        $this->assertSame(10, $received->getValue($transport), 'the refused chunk must not be partially kept');
        $this->assertSame('1234567890', $body->getValue($transport));
    }

    /**
     * The default cap is the documented house value: 32 MiB, the same number
     * TrashGuidesProvider holds (phlix-shared-032) — pinned literal so a
     * "tidy-up" change to the default trips a named law test.
     */
    public function test_default_response_cap_is_the_house_32_mib_value(): void
    {
        $this->assertSame(33_554_432, CurlArrTransport::DEFAULT_MAX_RESPONSE_BYTES);

        $prop = (new \ReflectionClass(new CurlArrTransport()))->getProperty('maxResponseBytes');
        $this->assertSame(
            CurlArrTransport::DEFAULT_MAX_RESPONSE_BYTES,
            $prop->getValue(new CurlArrTransport()),
            'A default-constructed transport must run with the house cap.'
        );
    }

    /**
     * End-to-end cap pin (phlix-shared-032, S-shared-01 r1 Minor cure):
     * request() against a REAL over-cap loopback response must throw the
     * dedicated, cap-naming error — the mapping that runs BEFORE the generic
     * 'cURL error' branch. The reflection pins (writeChunk arithmetic at the
     * sink, WRITEFUNCTION entry in the option set) never reach
     * responseOverflow === true inside request(), so the reviewer's
     * overflow-map-off mutant (`if ($this->responseOverflowed())` → `if
     * (false)`) survived the entire committed suite: the error degraded to a
     * generic cURL failure and nothing went red. This pin convicts it — the
     * dedicated message is asserted literally (cap value included), and a
     * degraded generic 'cURL error: ...' fails both assertions.
     *
     * Hermetic: php child (proc_open, killed in finally) on a reserved
     * ephemeral 127.0.0.1 port answers one 2048-byte body; the transport runs
     * (timeout 2 s, connect 1 s, cap 64 bytes), so the first body chunk
     * exceeds the cap and the sink aborts mid-transfer. No DNS, no fixed
     * port, no external network is ever touched.
     */
    public function test_response_over_the_cap_maps_to_the_dedicated_cap_error_end_to_end(): void
    {
        $dir = sys_get_temp_dir() . '/curl-cap-e2e-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            $this->fail("could not create the scratch dir $dir");
        }

        $scriptPath = $dir . '/over_cap_server.php';
        $witnessPath = $dir . '/served.log';

        /** @var resource|false $process */
        $process = false;
        /** @var array<int, mixed> $pipes */
        $pipes = [];

        try {
            $port = $this->reserveLoopbackPort();

            if (
                file_put_contents($scriptPath, self::OVER_CAP_SERVER_SCRIPT) === false
                || file_put_contents($witnessPath, '') === false
            ) {
                $this->fail("could not seed the scratch dir $dir");
            }

            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $port, $witnessPath],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                $this->fail('could not start the loopback over-cap server child');
            }

            $ready = is_resource($pipes[1] ?? null) ? fgets($pipes[1]) : false;
            if ($ready !== "READY\n") {
                $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
                $this->fail('over-cap server child never reported READY; stderr: ' . $stderr);
            }

            $transport = new CurlArrTransport(2, 1, 64);

            try {
                $outcome = $transport->request('GET', 'http://127.0.0.1:' . $port . '/over-cap.json', [], null);
                $this->fail(
                    'an over-cap response must abort the transfer; returned status=' . $outcome['status']
                );
            } catch (RuntimeException $exception) {
                $this->assertMatchesRegularExpression(
                    '/exceeded the \d+-byte cap/',
                    $exception->getMessage(),
                    'the dedicated overflow mapping must fire before the generic cURL-error branch'
                );
                $this->assertStringStartsWith(
                    'cURL response exceeded the 64-byte cap',
                    $exception->getMessage(),
                    'the cap in force must be named in the error'
                );
            }

            $this->assertStringContainsString(
                "SERVED\n",
                (string) file_get_contents($witnessPath),
                'the loopback server must have answered before the capped sink aborted the transfer'
            );
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach (['over_cap_server.php', 'served.log'] as $artifact) {
                if (is_file($dir . '/' . $artifact)) {
                    unlink($dir . '/' . $artifact);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * Reserve a free ephemeral 127.0.0.1 port by binding port 0 and reading
     * the kernel-assigned number back — the exact discipline of
     * TrashGuidesTlsMaterial::reservePort(), inlined so this pin stays inside
     * the step's locked test file.
     */
    private function reserveLoopbackPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            $this->fail("cannot reserve a loopback port: $errstr");
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        if ($port <= 0) {
            $this->fail("could not read back a port from '$name'");
        }

        return $port;
    }

    /**
     * phlix-shared-014: a timeout knob below one second reaches
     * CURLOPT_TIMEOUT / CURLOPT_CONNECTTIMEOUT as 0, which libcurl reads as
     * UNLIMITED — a config typo would silently delete the deadline this
     * transport exists to impose. Both knobs now fail fast at construction,
     * naming themselves; only already-misconfigured consumers are affected
     * (seat NOTE contract: disclose at tag).
     *
     * @return array<string, array{int, int}>
     */
    public static function subSecondTimeoutProvider(): array
    {
        return [
            'timeout zero' => [0, 5],
            'timeout negative' => [-1, 5],
            'connectTimeout zero' => [30, 0],
            'connectTimeout negative' => [30, -7],
            'both zero' => [0, 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('subSecondTimeoutProvider')]
    public function test_ctor_refuses_timeout_knobs_below_one_second(int $timeout, int $connectTimeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must be at least 1 second/');

        new CurlArrTransport($timeout, $connectTimeout);
    }

    /**
     * The floor itself must stay constructible: 1 second is legal on both
     * knobs (the refusal is <1, not <=1).
     */
    public function test_ctor_accepts_the_one_second_floor_on_both_knobs(): void
    {
        $transport = new CurlArrTransport(1, 1);

        $class = new \ReflectionClass($transport);
        $this->assertSame(1, $class->getProperty('timeout')->getValue($transport));
        $this->assertSame(1, $class->getProperty('connectTimeout')->getValue($transport));
    }

    /**
     * phlix-shared-056: without CURLOPT_NOSIGNAL libcurl enforces the
     * timeout knobs with a SIGALRM handler on blocking-resolver builds —
     * hostile to signal-driven workers sharing the process. The pin is
     * restated on every option set like every other security-relevant
     * option; the resolver cost (a blocking DNS lookup runs outside the
     * timeout unless libcurl has a threaded resolver or c-ares) is
     * documented at the option and in the class docblock, not hidden.
     */
    public function test_nosignal_is_pinned_in_the_option_set(): void
    {
        $build = new \ReflectionMethod(CurlArrTransport::class, 'buildOptions');
        /** @var array<int, mixed> $options */
        $options = $build->invoke(new CurlArrTransport(), 'GET', 'https://arr.example/api', [], null);

        $this->assertArrayHasKey(CURLOPT_NOSIGNAL, $options);
        $this->assertSame(1, $options[CURLOPT_NOSIGNAL]);
    }

    /**
     * FORK-SAFE HANDLE (phlix-shared-017), declaration shape: the pid stamp
     * is `private static` like the handle it guards — an instance-level
     * stamp could not detect a fork, since the inherited handle is class
     * state.
     */
    public function test_the_pid_stamp_is_process_wide_by_declaration(): void
    {
        $property = (new \ReflectionClass(CurlArrTransport::class))->getProperty('handlePid');

        $this->assertTrue($property->isStatic(), 'handlePid must be static (one per process, like the handle).');
        $this->assertTrue($property->isPrivate(), 'handlePid must stay private.');
        $this->assertStringContainsString('int', (string) $property->getType());
    }

    /**
     * Functional proof of the rebuild arm without forking: stamp the live
     * handle with a foreign pid — exactly the view a forked child inherits —
     * and the next transfer must run on a NEW handle object re-stamped with
     * this pid, never on the inherited one.
     */
    public function test_a_foreign_pid_stamp_forces_a_handle_rebuild(): void
    {
        $class = new \ReflectionClass(CurlArrTransport::class);
        $handleProp = $class->getProperty('handle');
        $pidProp = $class->getProperty('handlePid');

        $handleProp->setValue(null, null);
        $pidProp->setValue(null, 0);

        $transport = new CurlArrTransport(1, 1);

        try {
            try {
                $transport->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            /** @var mixed $original */
            $original = $handleProp->getValue(null);
            $this->assertInstanceOf(\CurlHandle::class, $original);
            $this->assertSame(getmypid(), $pidProp->getValue(null), 'a fresh handle carries this process pid.');

            // The post-fork view: same object, foreign stamp.
            $pidProp->setValue(null, getmypid() + 1);

            try {
                $transport->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            /** @var mixed $rebuilt */
            $rebuilt = $handleProp->getValue(null);
            $this->assertInstanceOf(\CurlHandle::class, $rebuilt);
            $this->assertNotSame(
                spl_object_id($original),
                spl_object_id($rebuilt),
                'A handle stamped with a foreign pid must be replaced, never reused.'
            );
            $this->assertSame(getmypid(), $pidProp->getValue(null), 'the rebuilt handle is re-stamped.');
        } finally {
            $handleProp->setValue(null, null);
            $pidProp->setValue(null, 0);
        }
    }

    /**
     * The fork law executed for real: the parent creates and stamps the
     * handle, a genuine pcntl fork inherits it, and the child's first
     * transfer must land on a DIFFERENT handle stamped with the CHILD's pid
     * — the parent's socket stays the parent's. The child reports through a
     * witness file and leaves via SIGKILL (no shutdown handlers, no buffer
     * flush into the runner's stdout); the parent reaps it, then proves its
     * own handle identity and stamp survived untouched.
     */
    public function test_a_forked_child_never_runs_on_the_inherited_handle(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('the fork-safety proof needs ext-pcntl and ext-posix.');
        }

        $class = new \ReflectionClass(CurlArrTransport::class);
        $handleProp = $class->getProperty('handle');
        $pidProp = $class->getProperty('handlePid');

        $handleProp->setValue(null, null);
        $pidProp->setValue(null, 0);

        $witnessPath = sys_get_temp_dir() . '/curl-fork-' . bin2hex(random_bytes(6)) . '.log';

        try {
            $parent = new CurlArrTransport(1, 1);
            try {
                $parent->request('GET', 'file:///etc/shadow', [], null);
                $this->fail('file:// must be rejected by the protocol pin.');
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('cURL error', $e->getMessage());
            }
            /** @var mixed $parentHandle */
            $parentHandle = $handleProp->getValue(null);
            $this->assertInstanceOf(\CurlHandle::class, $parentHandle);
            $parentPid = getmypid();
            $this->assertSame($parentPid, $pidProp->getValue(null));

            $childPid = pcntl_fork();
            if ($childPid === -1) {
                $this->fail('pcntl_fork() failed — cannot run the fork-safety proof.');
            }

            if ($childPid === 0) {
                // Child: no PHPUnit calls. Inherit, transfer, report, leave.
                $child = new CurlArrTransport(1, 1);
                $line = "child: unreachable exit\n";
                try {
                    $child->request('GET', 'file:///etc/shadow', [], null);
                    $line = "child: file:// unexpectedly succeeded\n";
                } catch (RuntimeException $e) {
                    /** @var mixed $childHandle */
                    $childHandle = $handleProp->getValue(null);
                    $stamp = $pidProp->getValue(null);
                    $rebuilt = is_object($childHandle)
                        && spl_object_id($childHandle) !== spl_object_id($parentHandle)
                        && $stamp === getmypid()
                        && getmypid() !== $parentPid;
                    $line = $rebuilt
                        ? 'child: rebuilt pid=' . getmypid() . "\n"
                        : 'child: NOT rebuilt stamp=' . var_export($stamp, true) . ' pid=' . getmypid() . "\n";
                }
                file_put_contents($witnessPath, $line, FILE_APPEND);
                posix_kill((int) getmypid(), SIGKILL);
                exit(0); // unreachable unless the signal fails to land
            }

            $childStatus = 0;
            $waited = pcntl_waitpid($childPid, $childStatus);
            $this->assertSame($childPid, $waited, 'the forked child must be reaped.');

            $witness = is_file($witnessPath) ? (string) file_get_contents($witnessPath) : '(no witness)';
            $this->assertStringContainsString(
                'child: rebuilt',
                $witness,
                'the child must run on a fresh handle; witness said: ' . trim($witness)
            );

            /** @var mixed $stillOurs */
            $stillOurs = $handleProp->getValue(null);
            $this->assertInstanceOf(\CurlHandle::class, $stillOurs);
            $this->assertSame(
                spl_object_id($parentHandle),
                spl_object_id($stillOurs),
                'the child rebuild must leave the parent handle identity untouched.'
            );
            $this->assertSame($parentPid, $pidProp->getValue(null), 'the child must not restamp the parent.');
        } finally {
            $handleProp->setValue(null, null);
            $pidProp->setValue(null, 0);
            if (is_file($witnessPath)) {
                unlink($witnessPath);
            }
        }
    }

    /**
     * Success leg (phlix-shared-034): the loopback harness used to run only
     * the over-cap abort, leaving the happy path — handle creation, option
     * apply, capped-sink collection, response assembly — and the
     * curl_reset() reuse on a second transfer never executed under a passing
     * response. This pin runs ONE transport instance against a real under-cap
     * 200 TWICE: the first call proves creation, the second proves reuse
     * answers correctly rather than merely surviving.
     */
    public function test_real_socket_success_leg_returns_the_collected_body_twice(): void
    {
        $dir = sys_get_temp_dir() . '/curl-success-e2e-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            $this->fail("could not create the scratch dir $dir");
        }

        $scriptPath = $dir . '/success_server.php';
        $witnessPath = $dir . '/served.log';

        /** @var resource|false $process */
        $process = false;
        /** @var array<int, mixed> $pipes */
        $pipes = [];

        try {
            $port = $this->reserveLoopbackPort();

            if (
                file_put_contents($scriptPath, self::SUCCESS_SERVER_SCRIPT) === false
                || file_put_contents($witnessPath, '') === false
            ) {
                $this->fail("could not seed the scratch dir $dir");
            }

            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $port, $witnessPath],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                $this->fail('could not start the loopback success server child');
            }

            $ready = is_resource($pipes[1] ?? null) ? fgets($pipes[1]) : false;
            if ($ready !== "READY\n") {
                $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
                $this->fail('success server child never reported READY; stderr: ' . $stderr);
            }

            $transport = new CurlArrTransport(5, 2);

            $first = $transport->request('GET', 'http://127.0.0.1:' . $port . '/ok.json', [], null);
            $second = $transport->request('GET', 'http://127.0.0.1:' . $port . '/ok.json', [], null);

            $this->assertSame(200, $first['status']);
            $this->assertSame('{"ok":true}', $first['body']);
            $this->assertSame(200, $second['status'], 'the curl_reset() reuse leg must answer correctly too');
            $this->assertSame('{"ok":true}', $second['body']);

            $this->assertSame(
                2,
                substr_count((string) file_get_contents($witnessPath), "SERVED\n"),
                'the loopback server must have answered both transfers'
            );
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach (['success_server.php', 'served.log'] as $artifact) {
                if (is_file($dir . '/' . $artifact)) {
                    unlink($dir . '/' . $artifact);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * phlix-shared-013: the client dispatch arms name 401, 404, >=400 and
     * >=300, so a transport returning 0, a negative status or a 1xx used to
     * fall through into the SUCCESS path — where a decodable body came back
     * as data and an undecodable one was mislabeled a parse failure. Both
     * are now honest transport errors. This is the injected-doubles posture
     * the seat NOTE flags as the intended behavior move.
     *
     * @return array<string, array{int}>
     */
    public static function non2xxFallThroughStatusProvider(): array
    {
        return [
            'status 0 (no response line)' => [0],
            'negative status' => [-1],
            '100 Continue' => [100],
            '101 Switching Protocols' => [101],
            '199 below the success floor' => [199],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('non2xxFallThroughStatusProvider')]
    public function test_non2xx_status_outside_the_named_arms_is_a_transport_error(int $status): void
    {
        $client = $this->probeClient(new FakeArrTransport($status, '{"ok":true}'));

        try {
            $outcome = $client->probe('/api/v3/ping');
            $this->fail('status ' . $status . ' must not reach the success path; returned ' . json_encode($outcome));
        } catch (RuntimeException $e) {
            $this->assertMatchesRegularExpression(
                '/non-2xx status outside the named arms \(HTTP ' . $status . '\)/',
                $e->getMessage()
            );
        }
    }

    /**
     * Contract pin (seat NOTE: honest-2xx transports see zero change): the
     * new refusal sits below every named arm, so a 200 still decodes and an
     * empty-bodied 204 still returns [] exactly as before the change.
     */
    public function test_honest_2xx_arms_are_unchanged_by_the_floor(): void
    {
        $decoded = $this->probeClient(new FakeArrTransport(200, '{"ok":true}'))->probe('/api/v3/ping');
        $this->assertSame(['ok' => true], $decoded);

        $empty = $this->probeClient(new FakeArrTransport(204, ''))->probe('/api/v3/ping');
        $this->assertSame([], $empty);
    }

    /**
     * phlix-shared-061: the CR/LF refusal guarding the API key must cover
     * baseUrl too. parse_url() accepts a newline-bearing URL (the scheme arm
     * sails past it, verified), so without this pin a CR/LF injected through
     * admin config reached the transport unfiltered and died inside curl —
     * outside the shared layer's fail-fast-at-the-boundary law.
     *
     * @return array<string, array{string}>
     */
    public static function crlfBaseUrlProvider(): array
    {
        return [
            'bare LF' => ["https://arr.example\n/api"],
            'bare CR' => ["https://arr.example\r/api"],
            'CRLF header-injection shape' => ["https://arr.example\r\nX-Injected: 1"],
            'trailing LF' => ["https://arr.example\n"],
            'trailing CR' => ["https://arr.example\r"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('crlfBaseUrlProvider')]
    public function test_ctor_refuses_cr_lf_in_base_url(string $baseUrl): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Invalid baseUrl: must not contain CR or LF/');

        $this->probeClientWithBaseUrl($baseUrl, new FakeArrTransport());
    }

    /**
     * The refusal is CR/LF-scoped: an ordinary http(s) baseUrl (with port
     * and trailing slash) still constructs.
     */
    public function test_a_clean_base_url_still_constructs(): void
    {
        $client = $this->probeClientWithBaseUrl('https://arr.example:7878/', new FakeArrTransport());

        $this->assertInstanceOf(AbstractArrClient::class, $client);
    }

    /**
     * Builds a minimal concrete client over an injected transport.
     */
    private function probeClient(ArrTransportInterface $transport): ArrClientProbe
    {
        return $this->probeClientWithBaseUrl('https://arr.example', $transport);
    }

    /**
     * Same seam with the baseUrl under test; the transport is always
     * injected so construction never touches the network.
     */
    private function probeClientWithBaseUrl(string $baseUrl, ArrTransportInterface $transport): ArrClientProbe
    {
        return new class (
            $baseUrl,
            'probe-key',
            null,
            30,
            $transport
        ) extends AbstractArrClient implements ArrClientProbe {
            protected function vendorName(): string
            {
                return 'Probe';
            }

            /**
             * @return array<array-key, mixed>
             */
            public function probe(string $path): array
            {
                return $this->get($path);
            }
        };
    }

    /**
     * Anti-rot (phlix-shared-001/027): the disproven docblock premises —
     * hub hooking curl, the blocking call yielding a coroutine, the shared
     * handle interleaving as a live concern — must not re-enter the three
     * Arr classes, and the corrected runtime-truth notes (finding markers +
     * the honest hazard/law words) must stay present.
     */
    public function test_runtime_truth_docblocks_never_resurrect_the_hooked_curl_premise(): void
    {
        $stale = [
            'the blocking call yields its coroutine',
            "as in phlix-hub's Swoole worker start",
            'the default transport is kept',
            'interleave on the single handle',
        ];

        $docs = [];
        foreach ([AbstractArrClient::class, CurlArrTransport::class, ArrTransportInterface::class] as $class) {
            $docs[$class] = (string) (new \ReflectionClass($class))->getDocComment();
        }

        foreach ($docs as $class => $doc) {
            foreach ($stale as $phrase) {
                $this->assertStringNotContainsString(
                    $phrase,
                    $doc,
                    $class . ' must not re-assert the disproven premise: ' . $phrase
                );
            }
        }

        $this->assertStringContainsString('phlix-shared-001', $docs[AbstractArrClient::class]);
        $this->assertStringContainsString('STALL', $docs[AbstractArrClient::class]);
        $this->assertStringContainsString('phlix-shared-001', $docs[CurlArrTransport::class]);
        $this->assertStringContainsString('IN-FLIGHT GUARD', $docs[CurlArrTransport::class]);
        $this->assertStringContainsString('phlix-shared-001', $docs[ArrTransportInterface::class]);
        $this->assertStringContainsString('phlix-shared-027', $docs[ArrTransportInterface::class]);
        $this->assertStringContainsString('MUST NOT follow', $docs[ArrTransportInterface::class]);
    }

    /**
     * METHOD/BODY LAW (phlix-shared-015 / S-shared-011) — option-set matrix:
     * every body-carrying verb arm attaches the body argument, GET is the
     * one verb that never does, and an empty/absent DELETE body attaches
     * nothing (byte-identical to the pre-law header-only request). The
     * DELETE-with-body row is the cure itself: before the fix that arm set
     * CURLOPT_CUSTOMREQUEST only and silently discarded $body, while the
     * async twins (server WorkermanArrTransport, hub CoroutineArrTransport)
     * forwarded it — an observable blocking-vs-async divergence.
     *
     * @return array<string, array{string, string|null, bool}>
     *         [method, body, whether POSTFIELDS must carry the exact bytes]
     */
    public static function methodBodyLawMatrix(): array
    {
        return [
            'POST with body' => ['POST', '{"a":1}', true],
            'PUT with body' => ['PUT', '{"a":2}', true],
            'DELETE with body (the cure)' => ['DELETE', '{"a":3}', true],
            'DELETE with null body' => ['DELETE', null, false],
            'DELETE with empty body' => ['DELETE', '', false],
            'GET with body (never travels)' => ['GET', '{"a":4}', false],
            'GET without body' => ['GET', null, false],
            'PATCH with body (custom verb)' => ['PATCH', '{"a":5}', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('methodBodyLawMatrix')]
    public function test_the_body_law_holds_in_the_option_set(string $method, ?string $body, bool $attaches): void
    {
        $build = new \ReflectionMethod(CurlArrTransport::class, 'buildOptions');
        /** @var array<int, mixed> $options */
        $options = $build->invoke(new CurlArrTransport(), $method, 'https://arr.example/api', [], $body);

        if ($attaches) {
            $this->assertArrayHasKey(CURLOPT_POSTFIELDS, $options, $method . ' must attach its body argument');
            $this->assertSame((string) $body, $options[CURLOPT_POSTFIELDS]);
        } else {
            $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options, $method . ' must not attach a body');
        }

        // The verb itself must still be the right one on the wire.
        if ($method === 'POST') {
            $this->assertTrue($options[CURLOPT_POST]);
            $this->assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
        } elseif ($method === 'GET') {
            $this->assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options);
            $this->assertArrayNotHasKey(CURLOPT_POST, $options);
        } else {
            $this->assertArrayHasKey(CURLOPT_CUSTOMREQUEST, $options);
            $this->assertSame($method, $options[CURLOPT_CUSTOMREQUEST]);
        }
    }

    /**
     * End-to-end conviction of the METHOD/BODY LAW (seat acceptance: "DELETE
     * with body sends it — test asserts bytes on loopback server"): ONE
     * transport runs three transfers against a real loopback witness server
     * that records the exact bytes of each request — GET with a body
     * (dropped: the witness sees an empty body), DELETE with a body (the
     * cure: the witness sees the sent JSON verbatim), DELETE without a body
     * (the no-regression arm: header-only request, unchanged). The
     * reflection matrix pins the option set; only this harness convicts a
     * mutation that builds the option yet never writes it — and each witness
     * line is logged before its response (precedent witness law), so a
     * recorded line proves the server actually read those bytes off a live
     * socket.
     *
     * Hermetic: php child (proc_open, killed in finally) on a reserved
     * ephemeral 127.0.0.1 port; no DNS, no external network is ever touched.
     */
    public function test_delete_body_reaches_the_wire_and_get_body_never_does(): void
    {
        $dir = sys_get_temp_dir() . '/curl-body-e2e-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            $this->fail("could not create the scratch dir $dir");
        }

        $scriptPath = $dir . '/body_echo_server.php';
        $witnessPath = $dir . '/served.log';

        /** @var resource|false $process */
        $process = false;
        /** @var array<int, mixed> $pipes */
        $pipes = [];

        $deletePayload = '{"uninstall":true}';

        try {
            $port = $this->reserveLoopbackPort();

            if (
                file_put_contents($scriptPath, self::BODY_ECHO_SERVER_SCRIPT) === false
                || file_put_contents($witnessPath, '') === false
            ) {
                $this->fail("could not seed the scratch dir $dir");
            }

            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $port, $witnessPath],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                $this->fail('could not start the loopback body-echo server child');
            }

            $ready = is_resource($pipes[1] ?? null) ? fgets($pipes[1]) : false;
            if ($ready !== "READY\n") {
                $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
                $this->fail('body-echo server child never reported READY; stderr: ' . $stderr);
            }

            $transport = new CurlArrTransport(5, 2);

            $get = $transport->request('GET', 'http://127.0.0.1:' . $port . '/get.json', [], '{"sent-by":"nobody"}');
            $delete = $transport->request('DELETE', 'http://127.0.0.1:' . $port . '/delete.json', [], $deletePayload);
            $bare = $transport->request('DELETE', 'http://127.0.0.1:' . $port . '/bare.json', [], null);

            $this->assertSame(200, $get['status']);
            $this->assertSame(200, $delete['status'], 'a DELETE with a body must complete the exchange');
            $this->assertSame(200, $bare['status']);

            $witness = (string) file_get_contents($witnessPath);
            $recorded = [];
            foreach (explode("\n", $witness) as $line) {
                if (str_starts_with($line, 'REQ|')) {
                    $recorded[] = $line;
                }
            }

            $this->assertCount(3, $recorded, 'the server must record all three requests; witness: ' . $witness);
            $this->assertSame(
                'REQ|GET||',
                $recorded[0],
                'a GET body must never reach the wire'
            );
            $this->assertSame(
                'REQ|DELETE|' . $deletePayload . '|',
                $recorded[1],
                'the DELETE body must reach the wire verbatim (the blocking/async divergence cure)'
            );
            $this->assertSame(
                'REQ|DELETE||',
                $recorded[2],
                'a body-less DELETE must stay the pre-law header-only request'
            );
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach (['body_echo_server.php', 'served.log'] as $artifact) {
                if (is_file($dir . '/' . $artifact)) {
                    unlink($dir . '/' . $artifact);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * RESPONSE HEADERS (finding shared-050 / S-shared-035) — option-set pin:
     * the header sink is stated in the restated-every-option doctrine like
     * every other security- and shape-relevant option, never inherited.
     */
    public function test_the_header_sink_is_pinned_in_the_option_set(): void
    {
        $build = new \ReflectionMethod(CurlArrTransport::class, 'buildOptions');
        /** @var array<int, mixed> $options */
        $options = $build->invoke(new CurlArrTransport(), 'GET', 'https://arr.example/api', [], null);

        $this->assertArrayHasKey(
            CURLOPT_HEADERFUNCTION,
            $options,
            'the transport must install a header sink or the documented headers key is always empty'
        );
        $this->assertInstanceOf(\Closure::class, $options[CURLOPT_HEADERFUNCTION]);
    }

    /**
     * RESPONSE HEADERS — sink parsing unit pin: names keep their received
     * spelling, values lose the line terminator, a same-spelling repeat
     * keeps the last value while case-differing spellings survive as
     * distinct keys (collapsing them is the reader's case-insensitive job,
     * pinned by the 429 provider below), a colon-less line contributes
     * nothing, the callback answers the byte count libcurl requires, and a
     * second status line (an informational 1xx block) resets the
     * collection so only the FINAL block survives.
     */
    public function test_the_header_sink_collects_the_final_block(): void
    {
        $transport = new CurlArrTransport();
        $collect = new \ReflectionMethod(CurlArrTransport::class, 'collectHeader');
        $read = new \ReflectionProperty(CurlArrTransport::class, 'responseHeaders');

        $lines = [
            "HTTP/1.1 100 Continue\r\n",
            "X-Early: dropped\r\n",
            "HTTP/1.1 429 Too Many Requests\r\n",
            "Retry-After: 120\r\n",
            "Retry-After: 7\r\n",
            "retry-after: 9\r\n",
            "X-RateLimit-Remaining: 0\r\n",
            "\r\n",
        ];

        foreach ($lines as $line) {
            $collect->invoke($transport, null, $line);
        }

        $this->assertSame(
            ['Retry-After' => '7', 'retry-after' => '9', 'X-RateLimit-Remaining' => '0'],
            $read->getValue($transport),
            'the final status block only, same-spelling repeat keeps the last value, '
                . 'spellings differing by case survive as distinct keys for the reader to collapse'
        );
    }

    /**
     * RESPONSE HEADERS — the byte-count law stated on its own: every call
     * returns exactly the bytes of the line it was handed, because a short
     * count aborts the transfer with CURLE_WRITE_ERROR and a header sink
     * that killed requests would have made the whole seam unusable.
     */
    public function test_the_header_sink_answers_the_full_line_length(): void
    {
        $transport = new CurlArrTransport();
        $collect = new \ReflectionMethod(CurlArrTransport::class, 'collectHeader');

        foreach (["HTTP/1.1 200 OK\r\n", "X-A: 1\r\n", "\r\n", "No-Colon-Line\r\n"] as $line) {
            $this->assertSame(
                strlen($line),
                $collect->invoke($transport, null, $line),
                'the sink must consume every byte of the line it receives'
            );
        }
    }

    /**
     * RESPONSE HEADERS — end-to-end conviction over a real socket (seat
     * acceptance: "blocking transport populates"): one transport runs TWO
     * transfers against the loopback witness server. The 200 leg proves the
     * key populates on an ordinary success (the finding is about the seam,
     * not only about 429s); the 429 leg proves the Retry-After the finding
     * says was invisible now arrives in the documented shape. The witness
     * lines are logged before each response (precedent witness law), so a
     * served line proves the bytes crossed a live socket.
     *
     * Hermetic: php child (proc_open, killed in finally) on a reserved
     * ephemeral 127.0.0.1 port; no DNS, no external network is ever touched.
     */
    public function test_response_headers_reach_the_return_shape_over_a_real_socket(): void
    {
        $dir = sys_get_temp_dir() . '/curl-headers-e2e-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            $this->fail("could not create the scratch dir $dir");
        }

        $scriptPath = $dir . '/retry_after_server.php';
        $witnessPath = $dir . '/served.log';

        /** @var resource|false $process */
        $process = false;
        /** @var array<int, mixed> $pipes */
        $pipes = [];

        try {
            $port = $this->reserveLoopbackPort();

            if (
                file_put_contents($scriptPath, self::RETRY_AFTER_SERVER_SCRIPT) === false
                || file_put_contents($witnessPath, '') === false
            ) {
                $this->fail("could not seed the scratch dir $dir");
            }

            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $port, $witnessPath],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                $this->fail('could not start the loopback retry-after server child');
            }

            $ready = is_resource($pipes[1] ?? null) ? fgets($pipes[1]) : false;
            if ($ready !== "READY\n") {
                $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
                $this->fail('retry-after server child never reported READY; stderr: ' . $stderr);
            }

            $transport = new CurlArrTransport(5, 2);

            $ok = $transport->request('GET', 'http://127.0.0.1:' . $port . '/ok', [], null);
            $limited = $transport->request('GET', 'http://127.0.0.1:' . $port . '/limited', [], null);

            $this->assertSame(200, $ok['status']);
            $expectedOkHeaders = [
                'Content-Type' => 'application/json',
                'X-Ok' => 'yes',
                'Content-Length' => '11',
                'Connection' => 'close',
            ];
            $this->assertSame(
                $expectedOkHeaders,
                $ok['headers'],
                'a success response must carry its headers too'
            );

            $this->assertSame(429, $limited['status']);
            $this->assertSame('{"error":"too many requests"}', $limited['body']);
            $this->assertArrayHasKey('Retry-After', $limited['headers']);
            $this->assertSame('7', $limited['headers']['Retry-After']);
            $this->assertSame('0', $limited['headers']['X-RateLimit-Remaining']);

            $this->assertSame(
                2,
                substr_count((string) file_get_contents($witnessPath), 'SERVED|'),
                'the loopback server must have answered both transfers'
            );
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach (['retry_after_server.php', 'served.log'] as $artifact) {
                if (is_file($dir . '/' . $artifact)) {
                    unlink($dir . '/' . $artifact);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * RESPONSE HEADERS — the full chain the finding is about: a real client
     * over the REAL blocking transport against the loopback 429 must name
     * the rate limit and carry the server's hint. Nothing in an injected
     * double can convict this leg; it needs libcurl's header channel and
     * the client's dispatch to agree.
     */
    public function test_a_429_over_a_real_socket_surfaces_the_retry_after_hint(): void
    {
        $dir = sys_get_temp_dir() . '/curl-429-client-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700) && !is_dir($dir)) {
            $this->fail("could not create the scratch dir $dir");
        }

        $scriptPath = $dir . '/retry_after_server.php';
        $witnessPath = $dir . '/served.log';

        /** @var resource|false $process */
        $process = false;
        /** @var array<int, mixed> $pipes */
        $pipes = [];

        try {
            $port = $this->reserveLoopbackPort();

            if (
                file_put_contents($scriptPath, self::RETRY_AFTER_SERVER_SCRIPT) === false
                || file_put_contents($witnessPath, '') === false
            ) {
                $this->fail("could not seed the scratch dir $dir");
            }

            $process = proc_open(
                [PHP_BINARY, $scriptPath, (string) $port, $witnessPath],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes
            );
            if (!is_resource($process)) {
                $this->fail('could not start the loopback retry-after server child');
            }

            $ready = is_resource($pipes[1] ?? null) ? fgets($pipes[1]) : false;
            if ($ready !== "READY\n") {
                $stderr = is_resource($pipes[2] ?? null) ? (string) stream_get_contents($pipes[2]) : '';
                $this->fail('retry-after server child never reported READY; stderr: ' . $stderr);
            }

            $client = $this->probeClientWithBaseUrl(
                'http://127.0.0.1:' . $port,
                new CurlArrTransport(5, 2)
            );

            try {
                $client->probe('/limited');
                $this->fail('Expected RuntimeException for HTTP 429.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Probe API rate limited (429)', $e->getMessage());
                $this->assertStringContainsString('retry after 7s', $e->getMessage());
            }
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            foreach (['retry_after_server.php', 'served.log'] as $artifact) {
                if (is_file($dir . '/' . $artifact)) {
                    unlink($dir . '/' . $artifact);
                }
            }
            @rmdir($dir);
        }
    }

    /**
     * Additive-contract pin (seat acceptance: "injected doubles keep
     * working"): a transport that returns the PRE-STEP two-key shape — no
     * headers key at all, exactly what every consumer transport written
     * before this step returns — must still be accepted by the seam. The
     * 429 dispatch still fires (the classification is header-independent);
     * only the hint is missing. This is the anti-over-tightening leg: the
     * fix validates the shape, it never narrows what it accepts.
     */
    public function test_a_pre_step_two_key_double_still_works_on_a_429(): void
    {
        $transport = new class implements ArrTransportInterface {
            /**
             * @param array<string> $headers
             *
             * @return array{status:int, body:string}
             */
            public function request(string $method, string $url, array $headers, ?string $body): array
            {
                return ['status' => 429, 'body' => '{"error":"slow down"}'];
            }
        };

        try {
            $this->probeClient($transport)->probe('/api/v3/ping');
            $this->fail('Expected RuntimeException for HTTP 429.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Probe API rate limited (429)', $e->getMessage());
            $this->assertStringNotContainsString('retry after', $e->getMessage());
            $this->assertStringContainsString('slow down', $e->getMessage());
        }
    }

    /**
     * A present-but-malformed headers key breaks the documented shape and
     * must fail loud at the same seam as the two original keys
     * (phlix-shared-033 posture extended to the additive key) — never be
     * read as a header set.
     */
    public function test_a_non_array_headers_key_fails_loud_at_the_seam(): void
    {
        $transport = new class implements ArrTransportInterface {
            /**
             * @param array<string> $headers
             *
             * @return array<array-key, mixed>
             */
            public function request(string $method, string $url, array $headers, ?string $body): array
            {
                return ['status' => 200, 'body' => '[]', 'headers' => 'Retry-After: 7'];
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Probe transport returned an invalid response shape: "headers" must be an array when present'
        );

        $this->probeClient($transport)->probe('/api/v3/ping');
    }

    /**
     * The client-side hint arms, driven through the in-repo double with
     * headers populated: delta-seconds, case-insensitive name match, the
     * HTTP-date form converted to seconds-from-now, a past date clamped to
     * 0, and an unreadable value that contributes no hint at all.
     *
     * @return array<string, array{array<string,string>, string}>
     *         [canned response headers, the message fragment demanded]
     */
    public static function retryAfterHintProvider(): array
    {
        return [
            'delta-seconds' => [['Retry-After' => '120'], 'retry after 120s'],
            'lower-case name (RFC 9110 5.1)' => [['retry-after' => '45'], 'retry after 45s'],
            'mixed-case name' => [['RETRY-AFTER' => '9'], 'retry after 9s'],
            'zero is a real hint' => [['Retry-After' => '0'], 'retry after 0s'],
            'http-date in the past clamps to 0' => [
                ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT'],
                'retry after 0s',
            ],
            'unparseable value yields no hint' => [['Retry-After' => 'soon-ish'], 'Probe API rate limited (429)'],
            'empty value yields no hint' => [['Retry-After' => '  '], 'Probe API rate limited (429)'],
            'other headers only, no hint' => [['X-RateLimit-Remaining' => '0'], 'Probe API rate limited (429)'],
        ];
    }

    /**
     * @param array<string,string> $headers The canned response headers.
     * @param string $expected The message fragment the 429 arm must carry.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('retryAfterHintProvider')]
    public function test_the_429_arm_reports_the_retry_after_hint(array $headers, string $expected): void
    {
        $client = $this->probeClient(new FakeArrTransport(429, '{}', $headers));

        try {
            $client->probe('/api/v3/ping');
            $this->fail('Expected RuntimeException for HTTP 429.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($expected, $e->getMessage());
        }
    }

    /**
     * The HTTP-date form of Retry-After (RFC 9110 §10.2.3), on its own
     * because it is the one leg whose expected value depends on the wall
     * clock: a date 30 s out must report a positive seconds-from-now in
     * the 25..30 band, which is the conversion working — a raw strtotime
     * epoch leaking into the message would be ten digits.
     */
    public function test_an_http_date_retry_after_becomes_seconds_from_now(): void
    {
        $headers = ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'];
        $message = '';

        try {
            $this->probeClient(new FakeArrTransport(429, '{}', $headers))->probe('/api/v3/ping');
            $this->fail('Expected RuntimeException for HTTP 429.');
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }

        $this->assertMatchesRegularExpression('/retry after (2[5-9]|30)s/', $message, $message);
    }

    /**
     * Anti-over-tightening on the success path: a 2xx whose transport
     * surfaced headers is consumed exactly as before the step — the extra
     * key is data the client ignores on success, never a reason to refuse.
     */
    public function test_headers_on_a_success_response_change_nothing(): void
    {
        $decoded = $this->probeClient(new FakeArrTransport(200, '{"ok":true}', ['X-Trace' => 'abc']))
            ->probe('/api/v3/ping');

        $this->assertSame(['ok' => true], $decoded);
    }

    /**
     * Anti-rot (S-shared-035): the disproven premise the interface used to
     * state as a reason for the TrashGuidesProvider seam to stay separate —
     * "request() here carries no response headers" — must not come back,
     * and the header law must be stated where consumers read it: on the
     * interface return shape and on the transport class.
     */
    public function test_the_header_law_is_stated_on_the_shipped_surfaces(): void
    {
        $iface = (string) (new \ReflectionClass(ArrTransportInterface::class))->getDocComment();
        $ifaceMethod = (string) (new \ReflectionMethod(ArrTransportInterface::class, 'request'))->getDocComment();
        $transport = (string) (new \ReflectionClass(CurlArrTransport::class))->getDocComment();
        $client = (string) (new \ReflectionClass(AbstractArrClient::class))->getDocComment();

        $this->assertStringNotContainsString(
            'carries no response headers',
            $iface,
            'the retired justification must not re-enter the interface'
        );
        $shapeClaim = 'array{status:int, body:string, headers?:array<string,string>}';
        $this->assertStringContainsString($shapeClaim, $ifaceMethod);
        $this->assertStringContainsString('additive', $ifaceMethod);
        $this->assertStringContainsString('RESPONSE HEADERS', $transport);
        $this->assertStringContainsString('CURLOPT_HEADERFUNCTION', $transport);
        $this->assertStringContainsString('shared-050', $transport);
        $this->assertStringContainsString('RESPONSE-SHAPE LAW', $client);
        $this->assertStringContainsString('shared-050', $client);
    }
}
