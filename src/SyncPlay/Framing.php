<?php

/**
 * SyncPlay Framing.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\SyncPlay;

/**
 * Canonical SyncPlay protocol message framing and encoding/decoding.
 *
 * This is the estate SSOT for the SyncPlay envelope law. Before it existed,
 * the same framing rules were transcribed independently in the server's
 * `Phlix\Session\SyncPlay\Messages`, the hub relay and the console's
 * `Api\SyncPlay\Framing` — mirror-by-comment twins with nothing enforcing
 * the mirror, and one twin divisor bug already shipped in that arrangement.
 * Consumers keep their own class as a thin delegating seam so both call
 * sites ride a future bump unchanged; the LAW lives here, once.
 *
 * The `@phlix/syncplay` TypeScript `framing.ts` is the wire reference this
 * port mirrors.
 *
 * The sendable message-type vocabulary is NOT defined here: it lives in the
 * sibling SSOT `Phlix\Shared\Relay\SyncPlayDialect`, whose charter is types
 * only. This class carries the two envelope members that dialect
 * deliberately excludes: the integer protocol version the encoder stamps,
 * and the dispatch-only legacy error type a dispatcher arms on.
 *
 * @since S-playback-038 (console-playback-046 — framing + time-sync math
 *        lifted out of the console/server/hub twins into one canonical
 *        implementation pinned by the golden-vector corpus)
 */
final class Framing
{
    /**
     * Wire protocol version, sent as an integer per SPEC.md §2.
     *
     * @since S-playback-038
     */
    public const int PROTOCOL_VERSION = 1;

    /**
     * Deprecated Tizen-style envelope type still emitted by the server's
     * Connection::sendMessage() error paths (MessageHandler JSON-parse
     * failure and handler-error catch). Carries `{type: 'error', data: {message}, timestamp}`
     * with no error_code. Dispatch-only: deliberately absent from the SSOT
     * sendable vocabulary (SyncPlayDialect::all()), so it is never sent or
     * treated as a current wire type.
     *
     * @since S-playback-038
     */
    public const string LEGACY_TYPE_ERROR = 'error';

    /**
     * Encode a message object into a JSON wire format.
     *
     * Stamps {@see self::PROTOCOL_VERSION} after the payload, so a
     * caller-supplied `protocol_version` is always overwritten.
     *
     * @param array<string, mixed> $message
     *
     * @since S-playback-038
     */
    public static function encode(array $message): string
    {
        $message['protocol_version'] = self::PROTOCOL_VERSION;

        return (string) json_encode($message, JSON_THROW_ON_ERROR);
    }

    /**
     * Decode a raw JSON string into a message array.
     *
     * @return array<string, mixed>
     *
     * @throws \JsonException when the bytes are not JSON, or are JSON that
     *                        does not decode to an object
     *
     * @since S-playback-038
     */
    public static function decode(string $raw): array
    {
        $message = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($message)) {
            throw new \JsonException('Message must be a JSON object');
        }

        /** @var array<string, mixed> $message */
        return $message;
    }

    /**
     * Validate that a decoded message carries a receiveable envelope.
     *
     * This is SPEC §2's `protocol_version` receive law — "a receiver MUST NOT
     * act on a frame whose `protocol_version` it does not understand" — and
     * every consumer must run it at dispatch entry, before any dispatch arm
     * runs.
     *
     * The arms mirror the server's shipped inbound guard (`phlix-server`
     * `src/Server/WebSocket/MessageHandler.php`, including its SRV-46 floor
     * that `0`/negative versions are as unsupported as future ones) and the
     * `@phlix/syncplay` library's LW-049 receiver-side mirror:
     *
     * - `type` must be present and a string (frame-kind sanity);
     * - the version law binds FLAT canonical frames only — a deprecated
     *   `{type, data}` envelope is the server's no-version BC lane and is
     *   exempt even if a stale `protocol_version` rides along;
     * - a PRESENT `protocol_version` must be an integer in
     *   `[1, self::PROTOCOL_VERSION]`, else the frame is refused;
     * - an ABSENT `protocol_version` falls through accepted (pre-1 peers —
     *   the same tolerance the server's deprecated lane ships).
     *
     * Type vocabulary is deliberately NOT checked here: the server and hub
     * dispatchers key inbound handling on `type` alone, unknown types simply
     * reach no dispatch arm, and the dispatch-only
     * {@see self::LEGACY_TYPE_ERROR} is intentionally absent from the
     * sendable vocabulary — membership is the dispatcher's domain, not the
     * envelope's. Refusal posture is a silent drop (the library's
     * `onFrameDropped` mirror): the server's `PROTOCOL_VERSION_MISMATCH`
     * reply is that carrier's own error-channel arm and is not re-minted
     * client-side.
     *
     * @param array<string, mixed> $message
     *
     * @since S-playback-038
     */
    public static function validateEnvelope(array $message): bool
    {
        if (!isset($message['type']) || !is_string($message['type'])) {
            return false;
        }

        if (!array_key_exists('data', $message) && isset($message['protocol_version'])) {
            $protocolVersion = $message['protocol_version'];

            if (
                !is_int($protocolVersion)
                || $protocolVersion < 1
                || $protocolVersion > self::PROTOCOL_VERSION
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build a frame string for sending over the wire.
     *
     * @param array<string, mixed> $payload
     *
     * @since S-playback-038
     */
    public static function frame(string $type, array $payload = []): string
    {
        return self::encode(array_merge(['type' => $type], $payload));
    }
}
