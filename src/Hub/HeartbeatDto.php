<?php

/**
 * Heartbeat Dto.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Hub;

use InvalidArgumentException;
use Phlix\Shared\Support\PayloadAssert;

/**
 * Server → Hub every ~60s once enrolled.
 *
 * @package Phlix\Shared\Hub
 * @since 0.2.0
 */
final readonly class HeartbeatDto
{
    use PayloadAssert;

    /**
     * Wire-law ceiling on a UNIX timestamp: `9999-12-31T23:59:59Z` — the
     * far edge of what any date layer on either side of the relay can
     * still represent. Anything above it is not a clock reading.
     */
    private const int MAX_TIMESTAMP = 253402300799;

    /** Wire-law ceiling on a process uptime: 100 years of seconds. */
    private const int MAX_UPTIME_SECONDS = 3153600000;

    /**
     * Wire-law ceiling on the concurrency counters. A single Phlix server
     * holds no millionth of this; a bigger number is a lie or a hostile
     * payload, and both deserve a refusal rather than arithmetic.
     */
    private const int MAX_COUNTER = 1000000;

    /**
     * @param string         $serverId         Server UUID minted by the hub.
     * @param string         $version          Current server semver.
     * @param int            $timestamp        UNIX seconds at heartbeat send time.
     * @param int            $uptimeSeconds    How long the server process has been running.
     * @param int            $activeSessions   Concurrent playback session count.
     * @param int            $activeTranscodes Concurrent transcode count.
     * @param list<string>   $hostnameCandidates Reachable hosts discovered since last heartbeat
     *                                           (UPnP/manual config): bare host[:port] or
     *                                           absolute http(s) URL — grammar in {@see HostGrammar}.
     * @param list<LibraryRef> $libraries      Libraries on this server.
     */
    public function __construct(
        public string $serverId,
        public string $version,
        public int $timestamp,
        public int $uptimeSeconds,
        public int $activeSessions,
        public int $activeTranscodes,
        public array $hostnameCandidates,
        public array $libraries = [],
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     * @param bool                  $strictLibraries When true, throws on malformed library entries;
     *                                               when false (default), silently skips them (BC).
     *
     * Reject arms: `serverId`/`version` missing, non-string or empty;
     * integer counters missing, non-int or outside the wire-law range
     * (shared-032: `timestamp` 0…{@see self::MAX_TIMESTAMP}, the three
     * counters 0…{@see self::MAX_COUNTER} — a negative session count or a
     * `PHP_INT_MAX` uptime is not a measurement); `hostnameCandidates` not
     * a list of strings, longer than the {@see HostGrammar} cap, or with
     * any entry outside the {@see HostGrammar} host/URL grammar (one bad
     * entry rejects the whole heartbeat — the DTO never silently drops
     * advertise material); `libraries` per `$strictLibraries`.
     *
     * @throws InvalidArgumentException When a required field is missing, wrong-typed, empty,
     *                                  out of range, or a hostname candidate is malformed.
     */
    public static function fromPayload(array $payload, bool $strictLibraries = false): self
    {
        $serverId = self::requireNonEmptyString($payload, 'serverId', 'HeartbeatDto');
        $version = self::requireNonEmptyString($payload, 'version', 'HeartbeatDto');
        $timestamp = self::requireInt($payload, 'timestamp', 'HeartbeatDto', 0, self::MAX_TIMESTAMP);
        $uptimeSeconds = self::requireInt($payload, 'uptimeSeconds', 'HeartbeatDto', 0, self::MAX_UPTIME_SECONDS);
        $activeSessions = self::requireInt($payload, 'activeSessions', 'HeartbeatDto', 0, self::MAX_COUNTER);
        $activeTranscodes = self::requireInt($payload, 'activeTranscodes', 'HeartbeatDto', 0, self::MAX_COUNTER);

        $hostnameCandidates = HostGrammar::parseCandidates($payload, 'HeartbeatDto');

        $libraries = [];
        if (array_key_exists('libraries', $payload)) {
            if (!is_array($payload['libraries'])) {
                throw new InvalidArgumentException('HeartbeatDto "libraries" must be a list of objects.');
            }
            foreach ($payload['libraries'] as $lib) {
                if (!is_array($lib)) {
                    if ($strictLibraries) {
                        throw new InvalidArgumentException('HeartbeatDto "libraries" must contain objects.');
                    }
                    continue;
                }
                if ($strictLibraries) {
                    /** @var array<string, mixed> $lib */
                    $libraries[] = LibraryRef::fromPayload($lib);
                } else {
                    /** @var string $libId */
                    $libId = is_string($lib['library_id'] ?? null) ? $lib['library_id'] : '';
                    /** @var string $libName */
                    $libName = is_string($lib['library_name'] ?? null) ? $lib['library_name'] : '';
                    if ($libId !== '' && $libName !== '') {
                        $libraries[] = new LibraryRef($libId, $libName);
                    }
                }
            }
        }

        return new self(
            serverId: $serverId,
            version: $version,
            timestamp: $timestamp,
            uptimeSeconds: $uptimeSeconds,
            activeSessions: $activeSessions,
            activeTranscodes: $activeTranscodes,
            hostnameCandidates: $hostnameCandidates,
            libraries: $libraries,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'serverId' => $this->serverId,
            'version' => $this->version,
            'timestamp' => $this->timestamp,
            'uptimeSeconds' => $this->uptimeSeconds,
            'activeSessions' => $this->activeSessions,
            'activeTranscodes' => $this->activeTranscodes,
            'hostnameCandidates' => $this->hostnameCandidates,
            'libraries' => array_map(
                fn(LibraryRef $ref) => $ref->toPayload(),
                $this->libraries,
            ),
        ];
    }
}
