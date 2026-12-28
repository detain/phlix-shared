<?php

/**
 * Curl Arr Transport Validation Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Arr\Transport;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Phlix\Shared\Arr\Transport\CurlArrTransport;
use RuntimeException;

/**
 * Unit tests for CurlArrTransport input validation.
 *
 * Tests the validation branches in request() for empty URL and empty method,
 * and the constructor's fail-fast on a non-positive response cap
 * (phlix-shared-032). The empty-URL/empty-method arms are programmer errors
 * and speak the constructor's dialect (phlix-shared-031 / PHP-007,
 * S-shared-022): InvalidArgumentException, not RuntimeException — a
 * transport-level cURL failure stays a RuntimeException, and the message
 * texts are unchanged so estate string-grammers (phlix-hub
 * `RequestManager::ADD_PRE_ISSUE_REFUSALS`) keep matching.
 *
 * @package Phlix\Shared\Tests\Arr\Transport
 */
final class CurlArrTransportValidationTest extends TestCase
{
    public function testRequestThrowsExceptionForEmptyUrl(): void
    {
        $transport = new CurlArrTransport();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('empty request URL');

        $transport->request('GET', '', [], null);
    }

    public function testRequestThrowsExceptionForEmptyMethod(): void
    {
        $transport = new CurlArrTransport();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('empty request method');

        $transport->request('', 'http://example.com/api', [], null);
    }

    public function testRequestWithValidUrlAndMethodDoesNotThrowOnValidation(): void
    {
        $transport = new CurlArrTransport(1, 1);

        // Using a quickly failing URL (0.0.0.0:1 is unroutable)
        // The validation should pass but the request itself will fail
        // This test just verifies we get past validation and hit the network
        try {
            $transport->request('GET', 'http://0.0.0.0:1/test', [], null);
            $this->fail('Expected RuntimeException from cURL');
        } catch (RuntimeException $e) {
            // We expect a cURL error because 0.0.0.0 is unroutable
            // But NOT the "empty request URL" or "empty request method" error
            $this->assertStringNotContainsString('empty request', $e->getMessage());
            $this->assertStringContainsString('cURL error', $e->getMessage());
        }
    }

    public function testRequestPostMethodWithEmptyBody(): void
    {
        $transport = new CurlArrTransport(1, 1);

        try {
            $transport->request('POST', 'http://0.0.0.0:1/api', ['Content-Type: application/json'], null);
            $this->fail('Expected RuntimeException from cURL');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('empty request', $e->getMessage());
        }
    }

    public function testRequestPutMethodWithBody(): void
    {
        $transport = new CurlArrTransport(1, 1);

        try {
            $transport->request('PUT', 'http://0.0.0.0:1/api', ['Content-Type: application/json'], '{"key":"value"}');
            $this->fail('Expected RuntimeException from cURL');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('empty request', $e->getMessage());
        }
    }

    public function testRequestDeleteMethod(): void
    {
        $transport = new CurlArrTransport(1, 1);

        try {
            $transport->request('DELETE', 'http://0.0.0.0:1/api/123', [], null);
            $this->fail('Expected RuntimeException from cURL');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('empty request', $e->getMessage());
        }
    }

    public function testRequestWithCustomMethod(): void
    {
        $transport = new CurlArrTransport(1, 1);

        $payload = '{"op":"replace","path":"/name","value":"new"}';

        try {
            $transport->request('PATCH', 'http://0.0.0.0:1/api', ['Content-Type: application/json'], $payload);
            $this->fail('Expected RuntimeException from cURL');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('empty request', $e->getMessage());
        }
    }

    /**
     * phlix-shared-032: a zero/negative response cap would make the capped
     * sink reject the first byte of every transfer (or worse, silently
     * disable it under a "<=" comparison) — the knob fails fast at
     * construction instead, naming itself.
     *
     * @return array<string, array{int}>
     */
    public static function nonPositiveCapProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'far negative' => [-1024],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonPositiveCapProvider')]
    public function testConstructorRejectsNonPositiveMaxResponseBytes(int $cap): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/maxResponseBytes must be positive/');

        new CurlArrTransport(1, 1, $cap);
    }
}
