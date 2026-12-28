<?php

/**
 * Payload Assert Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Support;

use InvalidArgumentException;
use Phlix\Shared\Support\PayloadAssert;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
trait PayloadAssertTraitStub
{
    use PayloadAssert;

    private const CONTEXT = 'StubClass';

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireStringStub(array $payload, string $key): string
    {
        return self::requireString($payload, $key, self::CONTEXT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireNonEmptyStringStub(array $payload, string $key): string
    {
        return self::requireNonEmptyString($payload, $key, self::CONTEXT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireIntStub(array $payload, string $key): int
    {
        return self::requireInt($payload, $key, self::CONTEXT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireIntBoundedStub(array $payload, string $key, ?int $min, ?int $max): int
    {
        return self::requireInt($payload, $key, self::CONTEXT, $min, $max);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function requireBoolStub(array $payload, string $key): bool
    {
        return self::requireBool($payload, $key, self::CONTEXT);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalStringStub(array $payload, string $key, string $default = ''): string
    {
        return self::optionalString($payload, $key, self::CONTEXT, $default);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalIntStub(array $payload, string $key, int $default = 0): int
    {
        return self::optionalInt($payload, $key, self::CONTEXT, $default);
    }

    /**
     * @param array<string, mixed> $payload
     */
    protected static function optionalBoolStub(array $payload, string $key, bool $default = false): bool
    {
        return self::optionalBool($payload, $key, self::CONTEXT, $default);
    }
}

#[CoversTrait(\Phlix\Shared\Support\PayloadAssert::class)]
final class PayloadAssertTest extends TestCase
{
    use PayloadAssertTraitStub;

    public function test_require_string_returns_string_value(): void
    {
        $payload = ['key' => 'value'];
        $result = $this->requireStringStub($payload, 'key');

        $this->assertSame('value', $result);
    }

    public function test_require_string_throws_on_missing_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "missing" is required.');

        $this->requireStringStub([], 'missing');
    }

    public function test_require_string_throws_on_non_string_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a string.');

        $this->requireStringStub(['key' => 123], 'key');
    }

    // --- LW-059 [review shared__srphp #5]: requireNonEmptyString -----------

    public function test_require_non_empty_string_returns_value(): void
    {
        $result = $this->requireNonEmptyStringStub(['key' => 'value'], 'key');

        $this->assertSame('value', $result);
    }

    public function test_require_non_empty_string_throws_on_missing_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "missing" is required.');

        $this->requireNonEmptyStringStub([], 'missing');
    }

    public function test_require_non_empty_string_throws_on_non_string_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a string.');

        $this->requireNonEmptyStringStub(['key' => 42], 'key');
    }

    public function test_require_non_empty_string_throws_on_empty_string(): void
    {
        // The whole point over requireString: an empty identifier is absence
        // in all but name (sibling law: Hub\LibraryRef).
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a non-empty string.');

        $this->requireNonEmptyStringStub(['key' => ''], 'key');
    }

    public function test_require_int_returns_int_value(): void
    {
        $payload = ['key' => 42];
        $result = $this->requireIntStub($payload, 'key');

        $this->assertSame(42, $result);
    }

    public function test_require_int_throws_on_missing_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "missing" is required.');

        $this->requireIntStub([], 'missing');
    }

    public function test_require_int_throws_on_non_int_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer.');

        $this->requireIntStub(['key' => 'not-an-int'], 'key');
    }

    // --- shared-032 [S-shared-023]: requireInt optional range guard --------

    public function test_require_int_without_bounds_accepts_any_int(): void
    {
        // BC law: the unbounded form — every pre-existing call site — keeps
        // its exact accept set. Only sites that name a bound get stricter.
        $this->assertSame(PHP_INT_MIN, $this->requireIntStub(['key' => PHP_INT_MIN], 'key'));
        $this->assertSame(PHP_INT_MAX, $this->requireIntStub(['key' => PHP_INT_MAX], 'key'));
    }

    public function test_require_int_bounded_accepts_in_range_values(): void
    {
        $this->assertSame(0, $this->requireIntBoundedStub(['key' => 0], 'key', 0, 600));
        $this->assertSame(600, $this->requireIntBoundedStub(['key' => 600], 'key', 0, 600));
    }

    public function test_require_int_bounded_min_only_rejects_below_floor(): void
    {
        $this->assertSame(PHP_INT_MAX, $this->requireIntBoundedStub(['key' => PHP_INT_MAX], 'key', 0, null));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer >= 0, got -1.');

        $this->requireIntBoundedStub(['key' => -1], 'key', 0, null);
    }

    public function test_require_int_bounded_max_only_rejects_above_ceiling(): void
    {
        $this->assertSame(-PHP_INT_MAX, $this->requireIntBoundedStub(['key' => -PHP_INT_MAX], 'key', null, 0));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer <= 600, got 601.');

        $this->requireIntBoundedStub(['key' => 601], 'key', null, 600);
    }

    public function test_require_int_bounded_rejects_above_closed_range(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer <= 600, got 9223372036854775807.');

        $this->requireIntBoundedStub(['key' => PHP_INT_MAX], 'key', 0, 600);
    }

    public function test_require_int_bounded_missing_key_keeps_required_message(): void
    {
        // Verbatim from the unbounded arm: consumers matching on it keep working.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "missing" is required.');

        $this->requireIntBoundedStub([], 'missing', 0, 600);
    }

    public function test_require_int_bounded_non_int_keeps_type_message(): void
    {
        // The type arm runs before the range arms: a string never reaches
        // the comparison, so the message stays the pre-existing one.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer.');

        $this->requireIntBoundedStub(['key' => '5'], 'key', 0, 600);
    }

    public function test_require_int_impossible_declared_range_throws(): void
    {
        // Caller-side law: min > max is a wiring bug, not a payload verdict.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" declares an impossible integer range (600 > 0).');

        $this->requireIntBoundedStub(['key' => 5], 'key', 600, 0);
    }

    public function test_require_bool_returns_bool_value(): void
    {
        $payloadTrue = ['key' => true];
        $payloadFalse = ['key' => false];

        $this->assertTrue($this->requireBoolStub($payloadTrue, 'key'));
        $this->assertFalse($this->requireBoolStub($payloadFalse, 'key'));
    }

    public function test_require_bool_throws_on_missing_key(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "missing" is required.');

        $this->requireBoolStub([], 'missing');
    }

    public function test_require_bool_throws_on_non_bool_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a boolean.');

        $this->requireBoolStub(['key' => 'not-a-bool'], 'key');
    }

    public function test_optional_string_returns_value_when_present(): void
    {
        $payload = ['key' => 'value'];
        $result = $this->optionalStringStub($payload, 'key');

        $this->assertSame('value', $result);
    }

    public function test_optional_string_returns_default_when_missing(): void
    {
        $result = $this->optionalStringStub([], 'missing');

        $this->assertSame('', $result);
    }

    public function test_optional_string_returns_custom_default_when_missing(): void
    {
        $result = $this->optionalStringStub([], 'missing', 'custom-default');

        $this->assertSame('custom-default', $result);
    }

    public function test_optional_string_throws_on_non_string_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a string.');

        $this->optionalStringStub(['key' => 123], 'key');
    }

    public function test_optional_int_returns_value_when_present(): void
    {
        $payload = ['key' => 42];
        $result = $this->optionalIntStub($payload, 'key');

        $this->assertSame(42, $result);
    }

    public function test_optional_int_returns_default_when_missing(): void
    {
        $result = $this->optionalIntStub([], 'missing');

        $this->assertSame(0, $result);
    }

    public function test_optional_int_returns_custom_default_when_missing(): void
    {
        $result = $this->optionalIntStub([], 'missing', 99);

        $this->assertSame(99, $result);
    }

    public function test_optional_int_throws_on_non_int_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be an integer.');

        $this->optionalIntStub(['key' => 'not-an-int'], 'key');
    }

    public function test_optional_bool_returns_true_when_present(): void
    {
        $payload = ['key' => true];
        $result = $this->optionalBoolStub($payload, 'key');

        $this->assertTrue($result);
    }

    public function test_optional_bool_returns_false_when_present(): void
    {
        $payload = ['key' => false];
        $result = $this->optionalBoolStub($payload, 'key');

        $this->assertFalse($result);
    }

    public function test_optional_bool_returns_default_when_missing(): void
    {
        $result = $this->optionalBoolStub([], 'missing');

        $this->assertFalse($result);
    }

    public function test_optional_bool_returns_custom_default_when_missing(): void
    {
        $result = $this->optionalBoolStub([], 'missing', true);

        $this->assertTrue($result);
    }

    public function test_optional_bool_throws_on_non_bool_value(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('StubClass "key" must be a boolean.');

        $this->optionalBoolStub(['key' => 'not-a-bool'], 'key');
    }
}
