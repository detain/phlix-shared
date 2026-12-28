<?php

/**
 * Envelope.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Http;

/**
 * Canonical envelope CLASSIFICATION kernel — the parse twin of
 * {@see ErrorEnvelope} (0.60.0; finding phlix-console-api-021).
 *
 * ErrorEnvelope owns the EMIT side of the estate's JSON envelope law (the
 * `{error, code}` body). This class owns the mirror question every client
 * answers when reading a response back: given an HTTP status and a decoded
 * JSON object, which envelope category is this body, which server-supplied
 * message does the category nominate, and which payload should the caller
 * carry forward? Consolidating the PARSE side here removes the drift seam the
 * finding names: phlix-console-client `src/Api/ApiClient.php::decode()`
 * re-implemented this decision inline, and the console-api-012/-013 gap class
 * lived precisely at that re-implementation seam.
 *
 * The decision table is a verbatim characterization of the console decode()
 * hardening era (console-api-012 non-array `data` fails closed;
 * console-api-013/017 scalar and invalid-JSON arms stay consumer-side — see
 * the boundary note below; CON-6 fail-closed posture):
 *
 *  - 2xx `{success:true, data:<array>}`      -> UNWRAP,   payload = data
 *  - 2xx `{success:true, data:<non-array>}`  -> INVALID_DATA (contract break)
 *  - 2xx `{success:false, ...}`              -> ERROR,    message from
 *        `message` then `error` (first string member wins), payload = body
 *  - 2xx anything else (bare object/array,   -> BARE,     payload = body
 *        `success:true` without `data`, non-boolean `success`)
 *  - non-2xx                                 -> ERROR,    message from
 *        `error` only, payload = body
 *
 * Boundaries the kernel deliberately does NOT cross (each stays a consumer
 * policy, so no wire-visible bytes can move here):
 *
 *  - JSON decoding and its failure arms. `classify()` receives an ALREADY
 *    decoded PHP array; the invalid-JSON / bare-scalar / whitespace-empty
 *    triage (console-api-013/-017) is transport-facing and consumer-local.
 *  - Message sanitization. The selected `message` is returned RAW; display
 *    boundary policy (`Sanitize::untrustedForDisplay` and the curated
 *    fallback sentences) belongs to the surface rendering it.
 *  - Typed-error mapping. Which exception class an ERROR/INVALID_DATA verdict
 *    becomes (`ApiError` vs `AuthError` on 401 vs a retry-hinted 429) is the
 *    consumer's taxonomy; this kernel has no exception vocabulary and mints
 *    no error codes — the estate "no new wire codes" law holds: the kind
 *    constants are a parse vocabulary internal to PHP callers, never wire
 *    bytes, and every nominated message is a server-supplied string, not a
 *    registry member.
 *
 * ADOPTION STATUS — LIVE (console), PENDING (server/hub): phlix-console-client
 * has flipped. `src/Api/ApiClient.php` imports this class (:47) and its
 * `decode()` delegates the verdict to `Envelope::classify()` (:1980), landed
 * in d78b34c (2026-12-10) together with the repo's `detain/phlix-shared`
 * `^0.60.0` pin — census re-derived 2026-12-23. What is still owed is the
 * EMIT side: `Phlix\Shared\Http` has zero imports in the committed
 * phlix-server `src/` tree and zero in the committed phlix-hub `src/` tree,
 * so both hosts still hand-roll the `{error, code}` body through their
 * private `Response::error()` twins (see
 * {@see ErrorEnvelope} above). phlix-server carries
 * `tests/Unit/Server/Http/EnvelopeWireCorpusTest.php`, whose header states
 * the same plan: those pins are the mechanical before/after equality proof
 * the adoption commit must satisfy. Until the emit wave lands, treating any
 * behavior here as host-live behavior is wrong for the emit side and right
 * for the parse side — console is the live consumer. The corpus in this
 * repo's `EnvelopeTest` pins the table above so the remaining flip is
 * mechanical and byte-checked, not re-invented.
 *
 * @see \Phlix\Shared\Http\ErrorEnvelope for the emit-side twin.
 *
 * @package Phlix\Shared\Http
 * @since 0.60.0
 */
final class Envelope
{
    /**
     * 2xx `{success:true, data:<array>}`: the envelope's `data` member is the
     * payload the caller wants; it is returned as `payload`.
     */
    public const string KIND_UNWRAP = 'unwrap';

    /**
     * 2xx body that is not a success envelope in a consuming shape: a bare
     * object/array, a `{success:true}` envelope without a `data` member, or a
     * `success` value that is neither boolean `true` nor boolean `false`. The
     * whole decoded body passes through as `payload`, keys intact.
     */
    public const string KIND_BARE = 'bare';

    /**
     * A body the envelope law reads as an error: 2xx `{success:false, ...}`
     * (message nominated from `message` then `error`), or any non-2xx status
     * (message nominated from `error` only). `payload` carries the whole
     * decoded body; the caller decides the typed error, the display message,
     * and the status-band specializations (401 auth, 429 backoff hint).
     */
    public const string KIND_ERROR = 'error';

    /**
     * 2xx `{success:true, data:<non-array>}`: a server contract break, not a
     * payload. `payload` carries the whole decoded body so the caller can
     * attach it to its typed failure; `message` is null (there is nothing
     * server-supplied to nominate — the consumer supplies its own
     * invalid-response diagnostic).
     */
    public const string KIND_INVALID_DATA = 'invalid_data';

    /**
     * Non-instantiable: static wire-shape kernel only.
     */
    private function __construct()
    {
    }

    /**
     * Classify a decoded JSON response body against the envelope law.
     *
     * Pure and total: every `(int $status, array $decoded)` pair lands on
     * exactly one kind; nothing throws, nothing sanitizes, nothing logs.
     *
     * @param int                      $status  HTTP status code of the response
     * @param array<array-key, mixed>  $decoded the JSON body already decoded to
     *                                          a PHP array (object or list;
     *                                          the caller triaged scalars and
     *                                          decode failures)
     *
     * @return array{kind: self::KIND_*, message: string|null, payload: array<array-key, mixed>}
     *         `kind` is one of the four KIND_ constants; `message` is the RAW
     *         server-supplied string the category nominates, or null when the
     *         caller's own fallback copy applies; `payload` is the `data`
     *         member for UNWRAP and the whole decoded body otherwise.
     */
    public static function classify(int $status, array $decoded): array
    {
        if ($status < 200 || $status >= 300) {
            return [
                'kind' => self::KIND_ERROR,
                'message' => self::firstStringMember($decoded, ['error']),
                'payload' => $decoded,
            ];
        }

        if (!array_key_exists('success', $decoded)) {
            return ['kind' => self::KIND_BARE, 'message' => null, 'payload' => $decoded];
        }

        if ($decoded['success'] === false) {
            return [
                'kind' => self::KIND_ERROR,
                'message' => self::firstStringMember($decoded, ['message', 'error']),
                'payload' => $decoded,
            ];
        }

        if ($decoded['success'] === true && array_key_exists('data', $decoded)) {
            /** @var mixed $data */
            $data = $decoded['data'];
            if (!is_array($data)) {
                return ['kind' => self::KIND_INVALID_DATA, 'message' => null, 'payload' => $decoded];
            }

            return ['kind' => self::KIND_UNWRAP, 'message' => null, 'payload' => $data];
        }

        return ['kind' => self::KIND_BARE, 'message' => null, 'payload' => $decoded];
    }

    /**
     * The same decision table as {@see self::classify()}, returned as a
     * shaped {@see EnvelopeVerdict} instead of a raw array.
     *
     * Added by S-shared-022 (phlix-shared-031c): the sibling kits ship
     * shaped verdict DTOs and this is the envelope kernel's, so a
     * consumer reads `$v->kind`/`$v->payload` (analysis-checked) rather
     * than string keys. Purely additive — the two verbs share one
     * decision, and {@see EnvelopeVerdict::toArray()} reproduces the
     * legacy shape byte-for-byte, so the live console consumer on
     * {@see self::classify()} is untouched during the BC window.
     *
     * @param int                      $status  HTTP status code of the response
     * @param array<array-key, mixed>  $decoded the JSON body already decoded to
     *                                          a PHP array (object or list;
     *                                          the caller triaged scalars and
     *                                          decode failures)
     */
    public static function classifyVerdict(int $status, array $decoded): EnvelopeVerdict
    {
        $verdict = self::classify($status, $decoded);

        return new EnvelopeVerdict($verdict['kind'], $verdict['message'], $verdict['payload']);
    }

    /**
     * First string-valued member among `$keys`, or null when none qualifies.
     *
     * The order of `$keys` IS the envelope message-precedence law
     * (`message` before `error` on 2xx `{success:false}`; `error` only on
     * non-2xx), so callers must pass the law's order, not a sorted copy.
     *
     * @param array<array-key, mixed> $body the decoded body
     * @param list<string>            $keys member names in precedence order
     */
    private static function firstStringMember(array $body, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $body) && is_string($body[$key])) {
                return $body[$key];
            }
        }

        return null;
    }
}
