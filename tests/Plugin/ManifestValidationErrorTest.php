<?php

/**
 * Manifest Validation Error Test.
 *
 * Pins for the validation DTO and its deprecated legacy name.
 *
 * The behavior arms below cover the canonical kernel under its promoted
 * name: `ManifestValidationError` became a `class_alias` over
 * `ManifestValidationReport` at S-shared-022 (phlix-shared-031b), and a
 * name that only exists via class_alias is invisible to PHPStan, so the
 * typed arms import the declared class and the alias arms at the foot
 * of the file address the legacy spelling by string only (the
 * `tests/Arr/SecretRedactorTest.php` precedent law). Those alias arms
 * prove what the shim promises: the legacy name exists, resolves to the
 * declared class, and routes construction byte-identically — which is
 * what every live consumer (`phlix-server`'s `ManifestSchema`,
 * `Manifest`, `PluginInstallException` and `AliasCompatShim`) keeps
 * relying on during the BC window.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Plugin;

use Phlix\Shared\Plugin\ManifestValidationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ManifestValidationReport::class)]
final class ManifestValidationErrorTest extends TestCase
{
    /**
     * The deprecated legacy FQCN kept alive by the S-shared-022 class_alias shim.
     *
     * Only reachable as a string: the name exists via a class_alias()
     * registration, so any class-string tag or literal-folded read at that
     * address binds to a non-existent class. Reflection and construction
     * consumers therefore read it through legacyName(), whose declared
     * `string` return keeps it opaque until class_exists() narrows it back.
     */
    private const LEGACY_NAME = 'Phlix\Shared\Plugin\ManifestValidationError';

    private function legacyName(): string
    {
        return self::LEGACY_NAME;
    }

    public function test_readonly_props_populated(): void
    {
        $error = new ManifestValidationReport('settings.key', 'required', 'Field is required.');

        $this->assertSame('settings.key', $error->field);
        $this->assertSame('required', $error->code);
        $this->assertSame('Field is required.', $error->message);
    }

    public function test_toArray_returns_map(): void
    {
        $error = new ManifestValidationReport('name', 'pattern', 'Does not match pattern.');

        $this->assertSame(
            [
                'field' => 'name',
                'code' => 'pattern',
                'message' => 'Does not match pattern.',
            ],
            $error->toArray()
        );
    }

    public function test_the_dto_is_not_throwable(): void
    {
        // The whole point of the rename (phlix-shared-031b): an *Error
        // spelling invites catch-misuse; the declared class can never be
        // thrown because it extends nothing. Checked through reflection
        // rather than `instanceof \Throwable`, which the analysers would
        // (correctly) convict as always-false on a final class.
        $reflection = new \ReflectionClass(ManifestValidationReport::class);

        $this->assertTrue($reflection->isFinal(), 'the DTO stays final as shipped');
        $this->assertFalse($reflection->getParentClass(), 'the DTO declares no parent');
        $this->assertSame(
            [],
            $reflection->getInterfaceNames(),
            'the DTO implements no interface — above all not Throwable'
        );
    }

    public function testTheLegacyNameStillExists(): void
    {
        $this->assertTrue(
            class_exists(self::LEGACY_NAME),
            'S-shared-022 promised Plugin\ManifestValidationError exists via class_alias.'
        );
    }

    public function testTheLegacyNameResolvesToTheCanonicalClass(): void
    {
        $legacy = $this->legacyName();
        $this->assertNotSame(
            ManifestValidationReport::class,
            $legacy,
            'The boundary must carry the aliased address, not the canonical name.'
        );
        if (!class_exists($legacy)) {
            $this->fail('The legacy name must exist via the S-shared-022 class_alias shim.');
        }

        $this->assertSame(
            ManifestValidationReport::class,
            (new \ReflectionClass($legacy))->getName(),
            'The alias must name the canonical ManifestValidationReport kernel, not a duplicate.'
        );
    }

    public function testConstructionRoutesThroughTheLegacyNameByteIdentically(): void
    {
        /** @var class-string<ManifestValidationReport> $legacy */
        $legacy = $this->legacyName();

        $viaAlias = new $legacy('settings.api_key.type', 'unknown_field', 'Unknown top-level key.');

        $this->assertInstanceOf(ManifestValidationReport::class, $viaAlias);
        $this->assertSame('settings.api_key.type', $viaAlias->field);
        $this->assertSame('unknown_field', $viaAlias->code);
        $this->assertSame('Unknown top-level key.', $viaAlias->message);
        $this->assertSame(
            ['field' => 'settings.api_key.type', 'code' => 'unknown_field', 'message' => 'Unknown top-level key.'],
            $viaAlias->toArray()
        );
    }
}
