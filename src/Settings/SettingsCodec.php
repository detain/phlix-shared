<?php

/**
 * SettingsCodec.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Settings;

use InvalidArgumentException;
use JsonException;

/**
 * The settings-column value codec: the persisted-text representation of a
 * typed setting value, its decode, and the two pure reader primitives the
 * settings repositories grew independently.
 *
 * Consolidation law (v0.57 leg M-32, charter stricter-ships): the server and
 * hub settings repositories each carry a private `encode()`/`decode()` pair.
 * The DECODE arms are byte-identical between the repos. The ENCODE arms
 * diverge on one axis, and this kernel ships the hub's STRICTER posture:
 * the `json` arm (and the non-scalar default arm) uses
 * `json_encode($value, JSON_THROW_ON_ERROR)` — an unencodable value raises
 * `JsonException` and is NEVER persisted. The server's silent variant renders
 * `(string) json_encode($value)`, which stores an empty string for
 * unencodable payloads — the drift this leg exists to end. Consumer adoption
 * (server S1 1.8) is a DISCLOSED behavior change at that site: an
 * unencodable json value now throws inside `set()` and the PUT path must
 * catch it into its 400 envelope (red-first pin owed at adoption).
 *
 * `effective()` is the getEffective decision arm both repos implement
 * byte-identically, separated from the row-shape unwrap (`['value']`) which
 * is per-repo storage detail; `getEffectiveMany` stays per-repo orchestration
 * (it is DB I/O, not arithmetic). `clampValue()` generalizes the hub
 * resolvers' `clampInt` to the int|float domain, covering the estate's
 * scattered `max($lo, min($hi, $x))` bound sites (charter D-05).
 *
 * Vocabulary (S-shared-19 strict-arm law): `$valueType` is the settings
 * schema family — exactly `string|int|bool|float|json`. Since S-shared-052
 * (shared-092) these five names ship as the public `TYPE_*` constants with
 * `TYPES` as the ordered list — the consumer naming seam for host
 * diagnostics, so no site re-derives the literals; the private
 * `VALUE_TYPES` gate IS that list, one vocabulary, no drift surface. An
 * unknown type
 * RAISES `InvalidArgumentException` in BOTH directions: the twins' silent
 * default-arm fall-through is ended by design, because a type this codec
 * does not implement is either programmer error or a corrupt/tampered
 * stored `value_type`, and settings must never silently pass through a
 * codec that does not understand them. The reject arm is unreachable from
 * legitimate traffic — every server admin write lands inside the arms via
 * `AdminSettingsController::mapSchemaType()` and the hub types each write
 * from its `HubSettingsRepository::ALLOWED_KEYS` map. The `json` DECODE
 * arm is likewise strict: `JSON_THROW_ON_ERROR` under a depth ceiling, so
 * a corrupt stored row raises `JsonException` instead of silently
 * decoding to `null` (the `bool` arm's documented silent-false storage
 * law is deliberately NOT swept up — see the HUB-ENVBOOL note on
 * `decode()`). Consumer relay row, disclosed: the server
 * `SettingsRepository::decode()` delegation and the hub override reads
 * have no catch at those call sites today, so a corrupt `json` row
 * surfaces as an exception at the read on re-vendor; any consumer-side
 * catch (or accepted loud-fail) is the consumer repo's own step, never a
 * codec concession.
 *
 * Encode strictness (S-shared-008): the int and float arms no longer coerce.
 * A non-numeric scalar on an int/float key RAISES — the old arms collapsed
 * 'abc'/''/null/true to '0' with no signal (shared-010) — and INF/NAN are
 * refused by an is_finite guard (shared-011: is_numeric admits both, so the
 * old round-trip stored the literal text 'INF' for INF and answered 0.0 back
 * on decode). The same step gave clampValue() its misuse guards (shared-062):
 * an inverted bound pair and a non-finite candidate now RAISE instead of
 * laundering. CONSUMER IMPACT (contract NOTE, hub/server roll): admin and
 * settings write paths in both consumers start REFUSING values they
 * previously coerced — a PUT or form post that used to store 0 for junk now
 * throws InvalidArgumentException inside set(), and callers passing INF/NAN
 * floats or mis-ordered resolver constants must catch it into their error
 * envelope. Valid numeric traffic is byte-identical: the strictness only
 * converts silent classes into throws, never re-tunes what legal values
 * encode to or decode from.
 *
 * @package Phlix\Shared\Settings
 * @since 0.57.0
 */
final class SettingsCodec
{
    /**
     * Public type-vocabulary seam (S-shared-052, shared-092): the five
     * settings value types the codec implements, each named so host
     * diagnostics, admin surfaces and schema readers can NAME a type
     * through this class instead of re-deriving string literals. Additive
     * contract surface only — the gate below still accepts exactly this
     * set and no arm's bytes changed.
     */
    public const string TYPE_STRING = 'string';

    /** The `int` settings type (see {@see self::TYPE_STRING}). */
    public const string TYPE_INT = 'int';

    /** The `bool` settings type (see {@see self::TYPE_STRING}). */
    public const string TYPE_BOOL = 'bool';

    /** The `float` settings type (see {@see self::TYPE_STRING}). */
    public const string TYPE_FLOAT = 'float';

    /** The `json` settings type (see {@see self::TYPE_STRING}). */
    public const string TYPE_JSON = 'json';

    /**
     * The full vocabulary as an ordered list — the gate's accept-set, now
     * public. Order is the documented arms order (string, int, bool,
     * float, json) and is pinned by the test suite; consumers reading the
     * seam get the same list `assertValueType()` validates against.
     */
    public const array TYPES = [
        self::TYPE_STRING,
        self::TYPE_INT,
        self::TYPE_BOOL,
        self::TYPE_FLOAT,
        self::TYPE_JSON,
    ];

    /**
     * The exact `$valueType` vocabulary implemented by the arms — the sole
     * gate's accept-set; drift-pinned against the arms by the test suite.
     * This IS the public {@see self::TYPES} seam: one list, no second
     * vocabulary that could drift away from what hosts can name.
     */
    private const array VALUE_TYPES = self::TYPES;

    /**
     * Recursion ceiling for the strict `json` decode arm: PHP's own default
     * budget, the same number `Support\Json::MAX_INBOUND_DEPTH` pins for
     * inbound wire payloads — a stored settings value has no business
     * nesting deeper than an inbound request body.
     */
    private const int JSON_MAX_DEPTH = 512;

    /**
     * Not instantiable — this is a codec, not an object.
     */
    private function __construct()
    {
    }

    /**
     * Serialize a PHP value to its text representation for storage.
     *
     * @param mixed  $value     Value to encode.
     * @param string $valueType One of string|int|bool|float|json.
     *
     * @return string Text form suitable for the `setting_value` column.
     *
     * @throws JsonException          When the value cannot be JSON-encoded (never
     *                                 persists an empty string for an unencodable value).
     * @throws InvalidArgumentException When $valueType is outside the arms
     *                                 (S-shared-19: fail loud, never fall through),
     *                                 or when an int/float key receives a
     *                                 non-numeric or non-finite value
     *                                 (S-shared-008: no more silent 0).
     */
    public static function encode(mixed $value, string $valueType): string
    {
        self::assertValueType($valueType);

        return match ($valueType) {
            'bool'  => ($value ? '1' : '0'),
            'int'   => (string) self::assertNumericScalar($value, $valueType),
            'float' => (string) self::assertNumericScalar($value, $valueType),
            'json'  => json_encode($value, JSON_THROW_ON_ERROR),
            // The 'string' arm is the twins' old default body verbatim:
            // scalars cast, null (not scalar) JSON-encodes to 'null'.
            default => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
        };
    }

    /**
     * Decode a stored text value back into a PHP value per its type.
     *
     * HUB-ENVBOOL census row: the 'bool' limb is the PERSISTED-FORMAT decode
     * paired with encode()'s '1'/'0' — a storage round-trip, NOT an env read.
     * The tolerant strtolower==='true' leg exists for legacy rows; the estate
     * bool grammar's semantics (trim, caller default, junk warning) belong on
     * env knobs, never on how a column decodes, so this stays local by law.
     * Reachable vocabulary via the API is exactly '1'/'0'; garbage decodes
     * false silently, which is correct here (a corrupt stored row must not
     * flip a setting) and would be wrong for an operator-facing knob.
     *
     * The 'json' arm is STRICT (S-shared-19): malformed stored text RAISES
     * `JsonException` — with `JSON_THROW_ON_ERROR` in play a corrupt document
     * can no longer arrive as a silent `null` wearing the shape of a legal
     * one — under the `self::JSON_MAX_DEPTH` ceiling, so depth exhaustion
     * raises too instead of truncating. Whether the corrupt-row signal is
     * swallowed per read is each consumer's documented decision at its own
     * call site, never this codec's.
     *
     * @param string $raw       Stored text value.
     * @param string $valueType One of string|int|bool|float|json.
     *
     * @return mixed The decoded PHP value.
     *
     * @throws JsonException          When $valueType is 'json' and $raw is not a
     *                                 well-formed, ceiling-depth JSON document.
     * @throws InvalidArgumentException When $valueType is outside the arms.
     */
    public static function decode(string $raw, string $valueType): mixed
    {
        self::assertValueType($valueType);

        return match ($valueType) {
            'bool'  => $raw === '1' || strtolower($raw) === 'true',
            'int'   => (int) $raw,
            'float' => (float) $raw,
            'json'  => json_decode($raw, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR),
            default => $raw,
        };
    }

    /**
     * The getEffective decision arm: an override that EXISTS wins verbatim;
     * only an absent (null) override falls through to the default. `not null`
     * means a stored `false`/`0`/`''` is a real setting, never "unset".
     *
     * @param mixed $override  The stored override value, or null when absent.
     * @param mixed $default   The config-file/schema default.
     */
    public static function effective(mixed $override, mixed $default): mixed
    {
        return $override !== null ? $override : $default;
    }

    /**
     * Clamp a numeric value into inclusive bounds.
     *
     * The one-liner both repos repeat across their bound-check sites, on the
     * int|float domain (charter D-05: this is the shared shape; per-site
     * bounds VALUES remain each knob's own policy). The S-shared-008 guards
     * replaced the old "no guard is invented" posture: a mis-ordered bound
     * pair used to pass silently — min>max answers $min for every input in
     * the gap, laundering the code bug the clamp was meant to bound — and a
     * NAN candidate rode max(min(...)) through to the caller. Both are
     * programmer misuse and now RAISE; bounds stay (int) because every
     * original site passed int constants.
     *
     * @param int|float $value Candidate value.
     * @param int       $min   Inclusive lower bound.
     * @param int       $max   Inclusive upper bound.
     *
     * @return int|float The bounded value: the input verbatim when in range,
     *                   otherwise one of the (int) bounds.
     *
     * @throws InvalidArgumentException When $value is not finite (NAN/INF)
     *                                 or $min > $max (S-shared-008).
     */
    public static function clampValue(int|float $value, int $min, int $max): int|float
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException(sprintf(
                'clampValue() requires a finite candidate; got %s.',
                self::describeNumeric($value),
            ));
        }

        if ($min > $max) {
            throw new InvalidArgumentException(sprintf(
                'clampValue() bounds are inverted: min %d is greater than max %d.',
                $min,
                $max,
            ));
        }

        return max($min, min($max, $value));
    }

    /**
     * Fail-loud gate shared by both codec directions.
     *
     * @throws InvalidArgumentException When $valueType is outside the arms.
     */
    private static function assertValueType(string $valueType): void
    {
        if (in_array($valueType, self::VALUE_TYPES, true)) {
            return;
        }

        throw new InvalidArgumentException(sprintf(
            'Unknown settings valueType "%s"; the codec vocabulary is exactly %s.',
            $valueType,
            implode('|', self::VALUE_TYPES),
        ));
    }

    /**
     * Strict numeric gate for the int/float encode arms (S-shared-008).
     *
     * Accepts exactly int, float and numeric strings — the old arms answered
     * 0 for everything else (bool, null, '', 'abc'), storing a number the
     * writer never sent. Non-finite values are refused here too: is_numeric
     * admits INF/NAN, and the old round-trip corrupted them into 0 (or into
     * the literal text 'INF') with no signal. Finiteness is judged on the
     * float reading of the value, so an overflowing numeric string ('1e400')
     * is refused as well instead of laundering through the (int) cast. The
     * cast per arm matches the old arms byte-for-byte on every accepted
     * value.
     *
     * @param mixed  $value     Candidate encode input.
     * @param string $valueType 'int' or 'float' (the calling arm).
     *
     * @return int|float The arm-cast value.
     *
     * @throws InvalidArgumentException When $value is not an int, float or
     *                                 numeric string, or is non-finite.
     */
    private static function assertNumericScalar(mixed $value, string $valueType): int|float
    {
        $ok = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));

        if (!$ok) {
            throw new InvalidArgumentException(sprintf(
                'Settings valueType "%s" requires a numeric value; got %s — the codec no longer coerces to 0.',
                $valueType,
                get_debug_type($value),
            ));
        }

        /** @var int|float|string $value — narrowed by the refusal above. */
        $asFloat = (float) $value;

        if (!is_finite($asFloat)) {
            throw new InvalidArgumentException(sprintf(
                'Settings valueType "%s" requires a finite numeric value; got %s — '
                . 'a non-finite float must never persist as 0.',
                $valueType,
                self::describeNumeric($asFloat),
            ));
        }

        return $valueType === 'int' ? (int) $value : $asFloat;
    }

    /**
     * Exception-message rendering of a numeric value: NAN/INF under their
     * names, everything else through its native string form.
     *
     * @param int|float $value The numeric to name.
     */
    private static function describeNumeric(int|float $value): string
    {
        if (is_nan($value)) {
            return 'NAN';
        }

        if (is_infinite($value)) {
            return $value > 0 ? 'INF' : '-INF';
        }

        return (string) $value;
    }
}
