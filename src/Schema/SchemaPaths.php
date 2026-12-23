<?php

/**
 * Schema Paths.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Schema;

/**
 * Pure path resolver for the JSON files bundled under the package's
 * `schemas/` directory.
 *
 * Consumers (notably `phlix-server`) need to locate the bundled schema
 * and catalog files inside `vendor/detain/phlix-shared/schemas/` without
 * hardcoding the vendor path. This helper computes those absolute paths
 * relative to its own location, so the result is correct whether the
 * package is checked out for development or installed under `vendor/`.
 *
 * Honors the package's zero-I/O charter: every method here performs pure
 * string computation against `__DIR__`. It does NOT read, stat, or open
 * any file — callers decide whether and how to load the contents.
 *
 * NAMING ASYMMETRY (finding shared-090). Five of the six bundled files
 * carry the `.schema.json` suffix; `webhook-events.json` does not, because
 * it is a data catalog rather than a JSON Schema. The rename to
 * `webhook-events.schema.json` is scheduled at the next minor — it is not
 * performed here because the filename is hardcoded in
 * {@see self::webhookEvents()} and pinned by this package's
 * `tests/Schema/SchemaPathsTest.php` and by phlix-server's
 * `WebhookEventVocabularyTest`, so the move must land as one coordinated
 * change with those pins, not as a docs edit.
 *
 * SELF-TEST SURFACE (finding shared-090). {@see self::mediaItem()},
 * {@see self::libraryQuery()} and {@see self::manifest()} have no
 * production consumer anywhere in the estate: their only call sites are
 * this package's own `tests/Schema/`. They are kept deliberately as the
 * complete accessor family — the README names all six and the family pin
 * in `SchemaPathsTest` refuses a shipped file without one — and each
 * accessor docblock below carries the marking.
 *
 * @package Phlix\Shared\Schema
 * @since 0.7.0
 */
final class SchemaPaths
{
    /** @var non-empty-string|null Cached schemas directory path */
    private static ?string $dirCache = null;

    /**
     * Absolute path to the bundled `schemas/` directory.
     *
     * `dirname(__DIR__, 2)` walks two levels up from `src/Schema/` to the
     * package root, then appends `/schemas`. Result is cached in a static
     * variable to avoid repeated dirname computation.
     *
     * @return non-empty-string Absolute filesystem path to the schemas dir.
     *
     * @since 0.7.0
     */
    public static function dir(): string
    {
        if (self::$dirCache === null) {
            self::$dirCache = dirname(__DIR__, 2) . '/schemas';
        }

        return self::$dirCache;
    }

    /**
     * Absolute path to the server-settings JSON Schema (draft 2020-12).
     *
     * @return non-empty-string Absolute path to `server-settings.schema.json`.
     *
     * @since 0.7.0
     */
    public static function serverSettings(): string
    {
        return self::dir() . '/server-settings.schema.json';
    }

    /**
     * Absolute path to the hub-settings JSON Schema (draft 2020-12).
     *
     * @return non-empty-string Absolute path to `hub-settings.schema.json`.
     *
     * @since 0.7.0
     */
    public static function hubSettings(): string
    {
        return self::dir() . '/hub-settings.schema.json';
    }

    /**
     * Absolute path to the webhook event catalog data document.
     *
     * This is the one shipped file whose name lacks the `.schema` infix its
     * siblings carry — a deliberate asymmetry (it is a data catalog, not a
     * JSON Schema), documented with the rename to
     * `webhook-events.schema.json` scheduled at the next minor (finding
     * shared-090). Until that coordinated move lands, the bare filename
     * below is the live path string. Consumer of record: phlix-server's
     * `WebhookEventVocabularyTest` (via this accessor) and the admin SPA
     * webhook picker.
     *
     * @return non-empty-string Absolute path to `webhook-events.json`.
     *
     * @since 0.7.0
     */
    public static function webhookEvents(): string
    {
        return self::dir() . '/webhook-events.json';
    }

    /**
     * Absolute path to the media-item JSON Schema (draft 2020-12) — the
     * canonical client-facing shape returned by the browse API, including the
     * series→season→episode hierarchy fields.
     *
     * SELF-TEST SURFACE (finding shared-090): no production consumer in the
     * estate calls this accessor — its only call sites are this package's
     * `tests/Schema/`. Kept as a member of the complete six-accessor family.
     *
     * @return non-empty-string Absolute path to `media-item.schema.json`.
     *
     * @since 0.9.0
     */
    public static function mediaItem(): string
    {
        return self::dir() . '/media-item.schema.json';
    }

    /**
     * Absolute path to the library-query JSON Schema (draft 2020-12) — the
     * query parameters accepted by the browse API (filters, paging, and the
     * `libraryId`/`parentId`/`topLevel` scoping parameters).
     *
     * SELF-TEST SURFACE (finding shared-090): no production consumer in the
     * estate calls this accessor — its only call sites are this package's
     * `tests/Schema/`. Kept as a member of the complete six-accessor family.
     *
     * @return non-empty-string Absolute path to `library-query.schema.json`.
     *
     * @since 0.9.0
     */
    public static function libraryQuery(): string
    {
        return self::dir() . '/library-query.schema.json';
    }

    /**
     * Absolute path to the plugin-manifest JSON Schema (draft 2020-12) —
     * the install-time validation contract for every plugin's `plugin.json`,
     * loaded by `phlix-server`'s `Phlix\Plugins\Manifest\ManifestSchema`
     * validator. Shipped since 0.6.0; this accessor closes the last schema
     * file the README prescribed resolving by `dir()` string concatenation.
     *
     * SELF-TEST SURFACE (finding shared-090): no production consumer in the
     * estate calls this accessor — the server's `ManifestSchema` validator
     * resolves the manifest path through its own seam, and this accessor's
     * only call sites are this package's `tests/Schema/`. Kept as a member
     * of the complete six-accessor family.
     *
     * @return non-empty-string Absolute path to `manifest.schema.json`.
     *
     * @since S-shared-31 (phlix-shared-037 — the manifest joins the
     *        accessor family; ships in the next coordinated release)
     */
    public static function manifest(): string
    {
        return self::dir() . '/manifest.schema.json';
    }

    /**
     * Prevent instantiation — this class is a static path resolver only.
     */
    private function __construct()
    {
    }
}
