<?php

/**
 * Manifest Validation Error — deprecated legacy name (class_alias shim).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Plugin;

/**
 * BC alias: the DTO was promoted to {@see \Phlix\Shared\Plugin\ManifestValidationReport}
 * by S-shared-022 to cure phlix-shared-031b — a final NON-Throwable DTO named
 * `*Error` invites `catch (…)` misuse against the package's `*Exception`
 * convention, where a validation problem is a returned report, never a thrown
 * fault. The canonical class is declared at
 * `src/Plugin/ManifestValidationReport.php`; this file only registers the old
 * spelling over it.
 *
 * Zero-cascade contract (seat law): a name that only gains an alias cannot
 * break a consumer, so nothing is re-pointed here. Every consumer that spells
 * the old name — `phlix-server`'s `ManifestSchema`, `Manifest`,
 * `PluginInstallException` and its `AliasCompatShim` table, plus this
 * package's own suites — keeps working byte-identically: construction,
 * type-hints, `instanceof` and `toArray()` all route to the same declared
 * class. New consumers import the canonical `ManifestValidationReport` name;
 * this one is deprecated and kept for compatibility and roster hygiene.
 *
 * adoption: census at landing — the old name is the one in live use
 * (`phlix-server` imports `Phlix\Shared\Plugin\ManifestValidationError` in
 * `src/Plugins/Manifest/ManifestSchema.php`, `src/Plugins/Manifest.php` and
 * `src/Plugins/Exception/PluginInstallException.php`, and its
 * `AliasCompatShim` maps `Phlix\Plugins\ManifestValidationError` onto it);
 * the new name is referenced by this shim's canonical declaration and the
 * alias arms of `tests/Plugin/ManifestValidationErrorTest.php` (which pins
 * both spellings).
 *
 * REMOVAL MILESTONE: the doomed name here is the OLD one, not this alias —
 * the mirror of the `Arr/SecretRedactor` clock (phlix-shared-089).
 * `ManifestValidationError` is kept through the whole 0.x BC window and is
 * removed no earlier than 1.0.0 (next major), after a final estate census
 * proves zero spellings of it in the wild; at that cut this alias is
 * promoted to the declared class. The removal is the breaking half the seat
 * NOTE names as needing the deprecate cycle — this step ships only the
 * alias and the canonical name, so the tag roll is zero-cost. Until then
 * both names are test-pinned, so the removal cannot ship silently.
 *
 * @package Phlix\Shared\Plugin
 * @since 0.2.0; deprecated as of S-shared-022 (phlix-shared-031b) in favour
 *        of {@see ManifestValidationReport}
 */
class_alias('Phlix\Shared\Plugin\ManifestValidationReport', 'Phlix\Shared\Plugin\ManifestValidationError');
