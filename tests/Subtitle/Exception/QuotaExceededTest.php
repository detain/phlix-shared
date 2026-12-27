<?php

/**
 * Quota Exceeded Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Subtitle\Exception;

use DateTimeImmutable;
use Phlix\Shared\Subtitle\Exception\QuotaExceeded;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * Pins for the quota exception and its convention-shaped alias.
 *
 * The behavior arms below cover the canonical kernel. The alias arms at the
 * foot of the file prove what S-shared-049 (shared-087) promises: the
 * Exception-suffixed name exists, resolves to this class, and routes
 * construction byte-identically. The string-literal class references there
 * are deliberate — the new name is created by `class_alias`, so PHPStan sees
 * no symbol at that address and it must be addressed by string, not by
 * import (the `tests/Arr/SecretRedactorTest.php` precedent law).
 */
#[CoversClass(\Phlix\Shared\Subtitle\Exception\QuotaExceeded::class)]
final class QuotaExceededTest extends TestCase
{
    /**
     * The convention-shaped FQCN added by the S-shared-049 class_alias shim.
     *
     * Only reachable as a string: the name exists via a class_alias()
     * registration, so any class-string tag or literal-folded read at that
     * address binds to a non-existent class. Reflection and construction
     * consumers therefore read it through conventionName(), whose declared
     * `string` return keeps it opaque until class_exists() narrows it back.
     */
    private const CONVENTION_NAME = 'Phlix\Shared\Subtitle\Exception\QuotaExceededException';

    private function conventionName(): string
    {
        return self::CONVENTION_NAME;
    }

    public function test_is_a_runtime_exception(): void
    {
        $this->assertInstanceOf(RuntimeException::class, new QuotaExceeded());
    }

    public function test_default_context_is_null(): void
    {
        $e = new QuotaExceeded();

        $this->assertSame('Subtitle provider download quota exceeded.', $e->getMessage());
        $this->assertNull($e->getDownloadsRemaining());
        $this->assertNull($e->getResetTimeUtc());
    }

    public function test_carries_string_context(): void
    {
        $e = new QuotaExceeded(
            'Out of downloads.',
            downloadsRemaining: 0,
            resetTimeUtc: '2026-07-22T00:00:00+00:00',
        );

        $this->assertSame('Out of downloads.', $e->getMessage());
        $this->assertSame(0, $e->getDownloadsRemaining());
        $this->assertSame('2026-07-22T00:00:00+00:00', $e->getResetTimeUtc());
    }

    public function test_normalizes_datetimeimmutable_reset_time_to_iso8601(): void
    {
        $reset = new DateTimeImmutable('2026-07-22T06:30:00+00:00');
        $e = new QuotaExceeded('x', resetTimeUtc: $reset);

        $this->assertSame('2026-07-22T06:30:00+00:00', $e->getResetTimeUtc());
    }

    public function test_normalizes_non_utc_datetimeimmutable_reset_time_to_utc(): void
    {
        $reset = new DateTimeImmutable('2026-07-22T08:30:00+02:00');
        $e = new QuotaExceeded('x', resetTimeUtc: $reset);

        $this->assertSame('2026-07-22T06:30:00+00:00', $e->getResetTimeUtc());
    }

    public function test_normalizes_system_timezone_datetimeimmutable_reset_time_to_utc(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            // Same instant, expressed in a +02:00 local zone by the default TZ.
            $reset = new DateTimeImmutable('2026-07-22T08:30:00');
            $e = new QuotaExceeded('x', resetTimeUtc: $reset);

            $this->assertSame('2026-07-22T06:30:00+00:00', $e->getResetTimeUtc());
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_preserves_code_and_previous(): void
    {
        $previous = new RuntimeException('root cause');
        $e = new QuotaExceeded('x', code: 429, previous: $previous);

        $this->assertSame(429, $e->getCode());
        $this->assertSame($previous, $e->getPrevious());
    }

    public function test_normalizes_provider_string_reset_time_to_utc_atom(): void
    {
        // OpenSubtitles reports fractional-second `Z` timestamps.
        $this->assertSame(
            '2022-04-08T13:03:16+00:00',
            (new QuotaExceeded('x', resetTimeUtc: '2022-04-08T13:03:16.000Z'))->getResetTimeUtc(),
        );
        $this->assertSame(
            '2026-07-22T06:30:00+00:00',
            (new QuotaExceeded('x', resetTimeUtc: '2026-07-22T08:30:00+02:00'))->getResetTimeUtc(),
        );
    }

    public function test_z_and_plus_zero_inputs_emit_the_same_canonical_form(): void
    {
        $z = (new QuotaExceeded('x', resetTimeUtc: '2026-07-22T06:30:00Z'))->getResetTimeUtc();
        $off = (new QuotaExceeded('x', resetTimeUtc: '2026-07-22T06:30:00+00:00'))->getResetTimeUtc();

        $this->assertSame('2026-07-22T06:30:00+00:00', $z);
        $this->assertSame($z, $off);
        $this->assertSame($z, (new QuotaExceeded('x', resetTimeUtc: $z))->getResetTimeUtc());
    }

    public function test_offsetless_string_reset_time_is_read_as_utc(): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');

        try {
            $e = new QuotaExceeded('x', resetTimeUtc: '2026-07-22 00:00:00');

            $this->assertSame('2026-07-22T00:00:00+00:00', $e->getResetTimeUtc());
        } finally {
            date_default_timezone_set($previous);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidResetStrings(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'relative' => ['tomorrow'],
            'military zone letter' => ['a'],
            'impossible date' => ['2026-02-30T00:00:00Z'],
            'impossible hour' => ['2026-07-22T25:00:00Z'],
            'trailing garbage' => ['2026-07-22 garbage'],
            'date-prefixed relative' => ['2026-07-13 next monday'],
            'date-prefixed relative offset' => ['2026-07-13 +1 year'],
            'oversized junk' => [str_repeat('9', 200)],
        ];
    }

    #[DataProvider('invalidResetStrings')]
    public function test_invalid_string_reset_time_degrades_to_null_without_masking_quota(string $value): void
    {
        $e = new QuotaExceeded('Out of downloads.', downloadsRemaining: 0, resetTimeUtc: $value);

        $this->assertNull($e->getResetTimeUtc());
        $this->assertSame('Out of downloads.', $e->getMessage());
        $this->assertSame(0, $e->getDownloadsRemaining());
    }

    public function testTheConventionNameStillExists(): void
    {
        $this->assertTrue(
            class_exists(self::CONVENTION_NAME),
            'S-shared-049 promised Subtitle\Exception\QuotaExceededException exists via class_alias.'
        );
    }

    public function testTheConventionNameResolvesToTheCanonicalClass(): void
    {
        $convention = $this->conventionName();
        $this->assertNotSame(
            QuotaExceeded::class,
            $convention,
            'The boundary must carry the aliased address, not the canonical name.'
        );
        if (!class_exists($convention)) {
            $this->fail('The convention name must exist via the S-shared-049 class_alias shim.');
        }

        $this->assertSame(
            QuotaExceeded::class,
            (new ReflectionClass($convention))->getName(),
            'The alias must name the canonical QuotaExceeded kernel, not a duplicate.'
        );
    }

    public function testConstructionRoutesThroughTheConventionNameByteIdentically(): void
    {
        /** @var class-string<QuotaExceeded> $convention */
        $convention = $this->conventionName();

        $viaAlias = new $convention(
            'Out of downloads.',
            downloadsRemaining: 0,
            resetTimeUtc: '2026-07-22T08:30:00+02:00',
            code: 429,
        );

        $this->assertInstanceOf(QuotaExceeded::class, $viaAlias);
        $this->assertSame('Out of downloads.', $viaAlias->getMessage());
        $this->assertSame(0, $viaAlias->getDownloadsRemaining());
        $this->assertSame('2026-07-22T06:30:00+00:00', $viaAlias->getResetTimeUtc());
        $this->assertSame(429, $viaAlias->getCode());

        // The reset-time degradation law is reachable through the alias exactly as before.
        $this->assertNull((new $convention('x', resetTimeUtc: 'tomorrow'))->getResetTimeUtc());
    }
}
