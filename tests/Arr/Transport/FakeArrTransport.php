<?php

/**
 * Fake Arr Transport.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Arr\Transport;

use Phlix\Shared\Arr\Transport\ArrTransportInterface;

/**
 * Deterministic, in-memory {@see ArrTransportInterface} for tests.
 *
 * Records every request it receives and returns a canned `{status, body}`
 * response (plus `{headers}` when a test asks for one), never touching the
 * network or cURL. This makes the *arr client tests fully deterministic
 * (closes CQ5) and lets a test assert that, once injected, the client
 * performs all I/O through the seam (no `curl_exec`).
 *
 * HEADERS ARE OPT-IN, AND THAT IS THE PIN (S-shared-035): with no
 * `$headers` argument the double returns the pre-step two-key shape — the
 * exact posture of every consumer transport written before the `headers`
 * key existed. Every existing caller of this class therefore exercises the
 * additive-absence leg for free; a test that wants the populated leg passes
 * headers explicitly.
 *
 * @package Phlix\Shared\Tests\Arr\Transport
 */
final class FakeArrTransport implements ArrTransportInterface
{
    /** @var list<array{method:string, url:string, headers:array<int, string>, body:string|null}> */
    public array $calls = [];

    /**
     * @param int $status Canned HTTP status to return.
     * @param string $body Canned response body to return.
     * @param array<string,string>|null $headers Canned response headers; null
     *     (the default) OMITS the `headers` key entirely, which is the legal
     *     additive-absence shape pre-S-shared-035 transports still return.
     */
    public function __construct(
        private readonly int $status = 200,
        private readonly string $body = '[]',
        private readonly ?array $headers = null
    ) {
    }

    /**
     * {@inheritDoc}
     *
     * @param array<int, string> $headers
     * @return array{status:int, body:string, headers?:array<string,string>}
     */
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'headers' => array_values($headers),
            'body' => $body,
        ];

        $response = ['status' => $this->status, 'body' => $this->body];
        if ($this->headers !== null) {
            $response['headers'] = $this->headers;
        }

        return $response;
    }
}
