<?php

/**
 * Payload Assert.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Support;

use InvalidArgumentException;

/**
 * Reusable payload assertion helpers for DTOs.
 *
 * @package Phlix\Shared\Support
 * @since 0.11.1
 */
trait PayloadAssert
{
    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireString(array $payload, string $key, string $context): string
    {
        if (!array_key_exists($key, $payload)) {
            throw new InvalidArgumentException(sprintf('%s "%s" is required.', $context, $key));
        }

        $value = $payload[$key];

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a string.', $context, $key));
        }

        return $value;
    }

    /**
     * String assertion that also rejects the empty value.
     *
     * For identifiers (JWT claims, library refs) an empty string is absence in
     * all but name — `requireString` alone let `''` pass its way into DTOs.
     * Sibling law: `Hub\LibraryRef::fromPayload()`. The missing/non-string
     * messages are verbatim from {@see self::requireString()} so consumers
     * matching on them keep working; only the empty-string arm is new.
     *
     * @param array<string, mixed> $payload
     */
    protected static function requireNonEmptyString(array $payload, string $key, string $context): string
    {
        $value = self::requireString($payload, $key, $context);

        if ($value === '') {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a non-empty string.', $context, $key));
        }

        return $value;
    }

    /**
     * Integer assertion with an optional closed range.
     *
     * The bounds are wire law, not business rules: a bare `is_int` accept
     * stamped any 64-bit value straight through a DTO into consumer
     * arithmetic and storage, so a fed or hostile payload could carry
     * `activeSessions = -1` or a `PHP_INT_MAX` counter (shared-032).
     * `null` on either side means "unbounded on that side", so every
     * pre-existing call site keeps its exact accept set — only sites that
     * name a bound get stricter. The missing/non-int messages are verbatim
     * from the unbounded form, so consumers matching on them keep working;
     * the range arms are new. The offending value is echoed because after
     * the type arm it can only ever be an integer — it carries no
     * attacker-controlled text into a relayed message.
     *
     * @param array<string, mixed> $payload
     *
     * @throws InvalidArgumentException When the key is missing, the value is
     *                                  not an int, the value falls outside
     *                                  [`$min`, `$max`], or the caller
     *                                  declares an impossible range.
     */
    protected static function requireInt(
        array $payload,
        string $key,
        string $context,
        ?int $min = null,
        ?int $max = null,
    ): int {
        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException(sprintf(
                '%s "%s" declares an impossible integer range (%d > %d).',
                $context,
                $key,
                $min,
                $max,
            ));
        }

        if (!array_key_exists($key, $payload)) {
            throw new InvalidArgumentException(sprintf('%s "%s" is required.', $context, $key));
        }

        $value = $payload[$key];

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be an integer.', $context, $key));
        }

        if ($min !== null && $value < $min) {
            throw new InvalidArgumentException(sprintf(
                '%s "%s" must be an integer >= %d, got %d.',
                $context,
                $key,
                $min,
                $value,
            ));
        }

        if ($max !== null && $value > $max) {
            throw new InvalidArgumentException(sprintf(
                '%s "%s" must be an integer <= %d, got %d.',
                $context,
                $key,
                $max,
                $value,
            ));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireBool(array $payload, string $key, string $context): bool
    {
        if (!array_key_exists($key, $payload)) {
            throw new InvalidArgumentException(sprintf('%s "%s" is required.', $context, $key));
        }

        $value = $payload[$key];

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a boolean.', $context, $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalString(array $payload, string $key, string $context, string $default = ''): string
    {
        if (!array_key_exists($key, $payload)) {
            return $default;
        }

        $value = $payload[$key];

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a string.', $context, $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalInt(array $payload, string $key, string $context, int $default = 0): int
    {
        if (!array_key_exists($key, $payload)) {
            return $default;
        }

        $value = $payload[$key];

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be an integer.', $context, $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalBool(array $payload, string $key, string $context, bool $default = false): bool
    {
        if (!array_key_exists($key, $payload)) {
            return $default;
        }

        $value = $payload[$key];

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a boolean.', $context, $key));
        }

        return $value;
    }
}
