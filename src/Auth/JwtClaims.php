<?php

/**
 * Jwt Claims.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Auth;

use InvalidArgumentException;
use Phlix\Shared\Support\PayloadAssert;

/**
 * Immutable claim shape for Phlix JWTs (access and refresh).
 *
 * Captures the payload `Phlix\Auth\JwtHandler::createAccessToken()` and
 * `createRefreshToken()` produce today, plus the `aud` and `scope` fields
 * the hub emits alongside them.
 *
 * STATUS (amended 2026-11-06 — retiring an unlanded plan): the
 * hub's verification path deserializes decoded payloads into this DTO. The
 * matching server-side `JwtHandler::validateToken()` wiring was never
 * landed, so it is NO LONGER PROMISED here: `phlix-server` keeps its own
 * claim handling and the two definitions coexist until a future server
 * lane migrates `validateToken()` onto this class — at which
 * point server and hub will finally share one definition of "what's in a
 * Phlix JWT".
 *
 * ## SECURITY: this class performs NO signature verification.
 *
 * `JwtClaims` is purely a typed *view* over an array payload that has
 * **already been decoded and cryptographically verified** by the caller.
 * Neither {@see self::fromPayload()} nor {@see self::fromPayloadStrict()}
 * checks the JWT signature, the `alg` header, key identity, or any HMAC —
 * they only validate field presence and PHP types. Verifying the token
 * signature (and rejecting `alg: none`) is the **caller's responsibility**:
 * server and hub do this in their respective `JwtHandler` before passing
 * the decoded payload here. Constructing a `JwtClaims` from an unverified
 * payload conveys **no** authenticity guarantee.
 *
 * ## Audience (`aud`) handling — owned migration row (shared-060 / S-shared-041)
 *
 * {@see self::fromPayload()} defaults a missing `aud` to {@see self::AUD_SERVER}
 * as a deliberate v0.10.x backward-compat shim for legacy tokens minted by
 * `JwtHandler` before the field existed. The migration this shim awaits is
 * no longer an untracked note: it is an owned estate row.
 *
 * TRIGGER (explicit): once every issuer in the estate carries `aud` on the
 * tokens it mints — the `phlix-server` `JwtHandler`, the `phlix-hub` JWT
 * issuers, and the Trakt plugin issuer — the `fromPayload()` default flips
 * to strict: a missing `aud` becomes the malformed-token throw that
 * {@see self::fromPayloadStrict()} already performs, and the tolerant
 * default retires.
 *
 * CONTRACT: that flip changes decode acceptance for tokens that omit `aud`,
 * so it is owner-gated and must ship with tag disclosure (breaking-change
 * stamp in the version marker and CHANGELOG), never as a quiet patch.
 * Nothing in this paragraph changes behavior today — it names the trigger
 * and assigns the debt.
 *
 * ## Round-trip / `toPayload()` asymmetry (deliberate)
 *
 * {@see self::toPayload()} intentionally **omits** null/empty optional claims
 * (`nbf`, `jti`, `scope`, `serverId`) from its output so that legacy decoders
 * predating those fields never see unexpected keys — this is a wire-compat
 * requirement and must NOT change. The serialization is therefore
 * asymmetric at the array level (a minimal claim set produces fewer keys than
 * the full constructor), yet `fromPayload(toPayload($claims)) == $claims`
 * still holds: `fromPayload()` re-applies the same null/empty defaults for the
 * omitted keys, so the object round-trip is lossless. See the round-trip tests
 * in `JwtClaimsTest` for both the all-fields and minimal-claims cases.
 *
 * ## The `ISS_*` / `AUD_*` / `TYPE_*` constants are conventions, not gates
 *
 * The parse paths validate field PRESENCE, PHP TYPE and NON-EMPTINESS:
 * any non-empty string is accepted for `iss`, `sub`, `aud` and `type`, and
 * an empty one is a malformed token (the code matches the
 * "non-empty" this header has always claimed). The constructor stays a
 * typed holder without content checks: the minting side is trusted code,
 * and wiring content gates into it would change behavior for the direct
 * constructors `phlix-hub` uses today. Constants name the values the
 * estate's issuers emit; legacy and third-party issuers can carry
 * well-typed other values, and the tolerant parse path is deliberate —
 * an `in_array` gate here would change behavior for a class
 * `phlix-server` and `phlix-hub` already consume, so tightening the VALUE
 * set is reserved for a coordinated breaking release, not a patch.
 *
 * @package Phlix\Shared\Auth
 * @since 0.2.0
 */
final class JwtClaims
{
    use PayloadAssert;

    public const ISS_PHLIX = 'phlix';
    public const ISS_PHLIX_HUB = 'phlix-hub';
    public const AUD_SERVER = 'server';
    public const AUD_HUB    = 'hub';
    public const AUD_CLIENT = 'client';
    public const TYPE_ACCESS  = 'access';
    public const TYPE_REFRESH = 'refresh';

    /**
     * @param string         $iss   Issuer. `phlix` for server-minted, `phlix-hub` for hub-minted.
     * @param string         $aud   Audience. Conventionally one of self::AUD_* (not enforced — see class docblock).
     * @param string         $sub   Subject — user UUID.
     * @param int            $iat   Issued-at, UNIX seconds.
     * @param int            $exp   Expires-at, UNIX seconds.
     * @param int|null       $nbf   Not-before, UNIX seconds. Null when unset.
     * @param string         $type  Token kind. Conventionally one of self::TYPE_* (not enforced — see class docblock).
     * @param string|null    $jti   Refresh-only token identifier. Null on access tokens.
     * @param list<string>   $scope Permissions list (e.g. `["library:read","playback:write"]`). Empty when unscoped.
     * @param string|null    $serverId Optional server UUID for hub-minted client tokens. Null on server-minted.
     */
    public function __construct(
        public readonly string $iss,
        public readonly string $aud,
        public readonly string $sub,
        public readonly int $iat,
        public readonly int $exp,
        public readonly ?int $nbf,
        public readonly string $type,
        public readonly ?string $jti,
        public readonly array $scope,
        public readonly ?string $serverId,
    ) {
    }

    /**
     * Build from the array shape `JwtHandler::validateToken()` returns today.
     *
     * Tolerant of missing optional fields (`nbf`, `jti`, `scope`,
     * `serverId`) and of a missing `aud` (defaulted to {@see self::AUD_SERVER}
     * for legacy tokens — see the class docblock). Throws
     * {@see InvalidArgumentException} when any of the RFC 7519 required fields
     * is missing, has the wrong type, or is empty.
     *
     * Performs **no** signature verification — see the class docblock.
     *
     * @param array<string, mixed> $payload Decoded token payload.
     *
     * @throws InvalidArgumentException When a required field is missing,
     *                                  wrong-typed, or empty.
     */
    public static function fromPayload(array $payload): self
    {
        // `aud` is required per the shared shape; default to AUD_SERVER
        // for tokens emitted by the legacy `JwtHandler` that pre-date
        // the field. This keeps `fromPayload()` tolerant of v0.10.x
        // payloads but still surfaces wrong-typed values. Migrate to
        // fromPayloadStrict() once every issuer emits `aud`. The
        // tolerance is for a MISSING claim only: an explicitly empty
        // `aud` is a malformed token, not a legacy one.
        $aud = self::AUD_SERVER;
        if (array_key_exists('aud', $payload)) {
            if (!is_string($payload['aud'])) {
                throw new InvalidArgumentException('JWT claim "aud" must be a string.');
            }
            if ($payload['aud'] === '') {
                throw new InvalidArgumentException('JWT claim "aud" must be a non-empty string.');
            }
            $aud = $payload['aud'];
        }

        return self::build($payload, $aud);
    }

    /**
     * Strict variant of {@see self::fromPayload()} that requires an explicit
     * `aud` claim and throws when it is absent, instead of defaulting it to
     * {@see self::AUD_SERVER}.
     *
     * Use this once all token issuers (server and hub `JwtHandler`) emit `aud`
     * so a missing audience is treated as a malformed token rather than
     * silently accepted as a legacy server-audience token.
     *
     * Performs **no** signature verification — see the class docblock.
     *
     * @param array<string, mixed> $payload Decoded token payload.
     *
     * @throws InvalidArgumentException When a required field (including `aud`)
     *                                  is missing, wrong-typed, or empty.
     */
    public static function fromPayloadStrict(array $payload): self
    {
        $aud = self::requireNonEmptyString($payload, 'aud', 'JWT claim');

        return self::build($payload, $aud);
    }

    /**
     * Build the DTO from a payload using a pre-resolved `aud`.
     *
     * `iss`, `sub` and `type` must be non-empty strings: an empty identifier
     * is absence in all but name; missing
     * or wrong-typed values keep their earlier messages verbatim.
     *
     * @param array<string, mixed> $payload Decoded token payload.
     *
     * @throws InvalidArgumentException When a required field is missing,
     *                                  wrong-typed, or empty.
     */
    private static function build(array $payload, string $aud): self
    {
        $iss = self::requireNonEmptyString($payload, 'iss', 'JWT claim');
        $sub = self::requireNonEmptyString($payload, 'sub', 'JWT claim');
        $iat = self::requireInt($payload, 'iat', 'JWT claim');
        $exp = self::requireInt($payload, 'exp', 'JWT claim');
        $type = self::requireNonEmptyString($payload, 'type', 'JWT claim');

        $nbf = null;
        if (array_key_exists('nbf', $payload) && $payload['nbf'] !== null) {
            if (!is_int($payload['nbf'])) {
                throw new InvalidArgumentException('JWT claim "nbf" must be an integer when present.');
            }
            $nbf = $payload['nbf'];
        }

        $jti = null;
        if (array_key_exists('jti', $payload) && $payload['jti'] !== null) {
            if (!is_string($payload['jti'])) {
                throw new InvalidArgumentException('JWT claim "jti" must be a string when present.');
            }
            $jti = $payload['jti'];
        }

        $scope = [];
        if (array_key_exists('scope', $payload) && $payload['scope'] !== null) {
            if (!is_array($payload['scope'])) {
                throw new InvalidArgumentException('JWT claim "scope" must be a list of strings when present.');
            }
            foreach ($payload['scope'] as $entry) {
                if (!is_string($entry)) {
                    throw new InvalidArgumentException('JWT claim "scope" must contain only strings.');
                }
                $scope[] = $entry;
            }
        }

        $serverId = null;
        if (array_key_exists('serverId', $payload) && $payload['serverId'] !== null) {
            if (!is_string($payload['serverId'])) {
                throw new InvalidArgumentException('JWT claim "serverId" must be a string when present.');
            }
            $serverId = $payload['serverId'];
        }

        return new self(
            iss: $iss,
            aud: $aud,
            sub: $sub,
            iat: $iat,
            exp: $exp,
            nbf: $nbf,
            type: $type,
            jti: $jti,
            scope: $scope,
            serverId: $serverId,
        );
    }

    /**
     * Serialize to the array shape `JwtHandler::encode()` expects today.
     *
     * Optional fields (`nbf`, `jti`, `scope`, `serverId`) are **deliberately
     * omitted** when null/empty so v0.10.x decoders that pre-date them don't
     * see unexpected keys (wire-compat — must not change). This makes the
     * array output asymmetric versus the constructor, but the object
     * round-trip remains lossless: `fromPayload(toPayload($claims)) == $claims`
     * because `fromPayload()` re-applies the same defaults. See the class
     * docblock and the round-trip tests.
     *
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'iss' => $this->iss,
            'aud' => $this->aud,
            'sub' => $this->sub,
            'iat' => $this->iat,
            'exp' => $this->exp,
            'type' => $this->type,
        ];

        if ($this->nbf !== null) {
            $payload['nbf'] = $this->nbf;
        }
        if ($this->jti !== null) {
            $payload['jti'] = $this->jti;
        }
        if ($this->scope !== []) {
            $payload['scope'] = $this->scope;
        }
        if ($this->serverId !== null) {
            $payload['serverId'] = $this->serverId;
        }

        return $payload;
    }

    /**
     * True when the token has expired: `exp <= $now` (`$now` defaults to
     * `time()`). Per RFC 7519 §4.1.4 the token must NOT be accepted on or
     * after the `exp` instant, so the boundary second itself is expired.
     *
     * `exp` is a wall-clock (Unix epoch) claim, so this must compare against
     * `time()` — `hrtime(true)` measures elapsed monotonic time since an
     * arbitrary start point (e.g. system boot), not calendar time, and is
     * not comparable to an epoch timestamp.
     */
    public function isExpired(?int $now = null): bool
    {
        $now ??= time();
        return $this->exp <= $now;
    }

    /**
     * True when the token's `nbf` (not-before) claim is still in the future,
     * past the supplied clock-skew `$leeway` — i.e. the token exists but is
     * not yet acceptable.
     *
     * `nbf` is a wall-clock (Unix epoch) claim, so this compares against
     * `time()` (or an injected `$now`), mirroring {@see self::isExpired()}.
     * A token with no `nbf` claim is always valid from the moment it is
     * issued, so this returns false for it (early exit).
     *
     * The hub consumes this predicate directly: `validateToken()` calls
     * `$claims->isNotYetValid()` with ZERO leeway
     * (`phlix-hub/src/Auth/JwtHandler.php:223`; the minting side never sets
     * `nbf`, so any future-dated `nbf` is forgery or clock drift, and
     * strictness is the safe default). The server does not use this helper
     * yet — its OIDC ID-token check guards `nbf` inline pending its next
     * re-pin, with a deliberately different leeway policy: it tolerates 60
     * seconds of provider clock skew —
     * `phlix-server/src/Plugins/Oidc/IdTokenValidator.php:204-208`
     * (`$nbf > time() + 60`), matching the OIDC practice of allowing
     * bounded skew against third-party issuers.
     *
     * Callers minting-and-verifying in-process pass no `$leeway`; callers
     * verifying externally-issued tokens pass their configured skew.
     *
     * @param int      $leeway Seconds of clock skew to forgive before the
     *                         token becomes valid. Default 0 (strict).
     * @param int|null $now    Reference wall-clock time; `time()` when null.
     *
     * @return bool True when `nbf` is set and later than `$now + $leeway`.
     */
    public function isNotYetValid(int $leeway = 0, ?int $now = null): bool
    {
        if ($this->nbf === null) {
            return false;
        }

        $now ??= time();
        return $this->nbf > $now + $leeway;
    }

    /**
     * True when `$scope` is present in this token's scope list.
     */
    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->scope, true);
    }
}
