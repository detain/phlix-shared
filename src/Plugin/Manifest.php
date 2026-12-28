<?php

/**
 * Manifest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Plugin;

use JsonException;
use RuntimeException;

/**
 * Immutable value object representing a parsed `plugin.json`.
 *
 * Construction is split into two phases:
 *
 *  1. {@see self::fromJson()} / {@see self::fromArray()} — cheap parsing
 *     that throws {@see RuntimeException} only on hard structural
 *     problems (malformed JSON, non-object root). All other issues,
 *     including unknown {@see ManifestType} values and missing required
 *     fields, are deferred so the caller sees every problem at once via
 *     a separate validator pass.
 *  2. Validation runs against the plugin-manifest JSON Schema (bundled
 *     here in `schemas/manifest.schema.json`; `phlix-server`'s
 *     `Phlix\Plugins\Manifest\ManifestSchema` validates). The validator
 *     consumes a `Manifest` via {@see self::getRawData()} and
 *     {@see self::getUnknownFields()} and emits a list of
 *     {@see ManifestValidationReport} (the canonical name of the DTO
 *     historically published as `ManifestValidationError`).
 *
 * Unknown top-level fields are accepted at construction time but
 * preserved via {@see self::getUnknownFields()} so the validator can
 * surface them.
 *
 * ## Subclassing and the path to `final`
 *
 * This class is **not** `final` so the `phlix-server` deprecation
 * wrapper at `Phlix\Plugins\Manifest` can extend it for one release.
 * Other callers should not subclass — treat the class as effectively
 * final.
 *
 * The `final protected __construct` on a non-final class is the
 * one-release BC hole that enables the above. Once phlix-server
 * removes its `Phlix\Plugins\Manifest` subclass wrapper, this class
 * can be made `final` with the constructor changed to `private`
 * (or `final private`). That flip is a BREAKING change that must be
 * coordinated with phlix-server. It is kept here as a plan-tracking
 * note rather than a shipped tooling tag: the phlix-server
 * `src/Plugins/Manifest.php` subclass wrapper is still present, so the
 * server-subclass retirement row stays open.
 *
 * @package Phlix\Shared\Plugin
 * @since 0.2.0
 * @api
 */
class Manifest
{
    /**
     * Top-level keys recognized by the schema. Anything else is reported
     * as `unknown_field` by the validator.
     *
     * @var list<string>
     */
    public const array KNOWN_TOP_LEVEL_KEYS = [
        'name',
        'version',
        'phlix_min_server_version',
        'type',
        'entry',
        'events',
        'settings',
        'signature',
    ];

    /**
     * @param string $name Plugin identifier, kebab-case, prefixed `phlix-plugin-`.
     * @param string $version Plugin semver.
     * @param string $phlixMinServerVersion Minimum Phlix server semver.
     * @param string $type Raw type string. Resolve via {@see self::manifestType()}.
     * @param string $entry Fully-qualified entry-class name.
     * @param list<string> $events Manifest event aliases.
     * @param array<string, array{type: string, required?: bool, secret?: bool, default?: mixed}> $settings
     *     Settings schema keyed by setting name. The `type: string` element
     *     is enforced at the parse boundary by {@see self::fromArray()};
     *     the optional `required`/`secret`/`default` elements are
     *     value-checked downstream by the consuming schema validator, which
     *     reads the untouched {@see self::rawData()}.
     * @param string|null $signature `sha256:<hex>` signature or null when unsigned.
     * @param array<string, mixed> $rawData Original decoded array, retained for the validator.
     * @param list<string> $unknownFields Top-level keys not in {@see self::KNOWN_TOP_LEVEL_KEYS}.
     */
    final protected function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly string $phlixMinServerVersion,
        public readonly string $type,
        public readonly string $entry,
        public readonly array $events,
        public readonly array $settings,
        public readonly ?string $signature,
        protected readonly array $rawData,
        protected readonly array $unknownFields,
    ) {
    }

    /**
     * Parse a JSON-encoded manifest. Throws when the payload cannot
     * become a {@see Manifest} at all.
     *
     * ## Stricter parse since the shared-012 cure (contract disclosure)
     *
     * A JSON **list** root (`'[1,2,3]'`) is now refused. It used to pass the
     * `!is_array()` guard — an assoc decode turns a list into a PHP array —
     * and silently build a blank `Manifest` with an empty `name`, `version`
     * and `type`, which the validator then reported as a pile of missing
     * required fields instead of what it actually is: the wrong shape. This
     * mirrors the refusal in `Jwt::decodeJsonObject()`
     * ({@see \Phlix\Shared\Security\Jwt}), the estate precedent for the same
     * object/list confusion. Manifests were never lists in practice, so the
     * cascade risk is low, but this is a stricter parse and is disclosed in
     * the tag notes for the release that carries it.
     *
     * The refusal is **top-level only**: a list as the value of a named
     * member (`"events": ["phlix.x"]`) is ordinary manifest material and
     * stays legal. And the **empty class stays with the schema validator**
     * rather than throwing — unlike `Jwt`, which refuses it: after an assoc
     * decode `'{}'` and `'[]'` are the same PHP `[]`, so a refusal could not
     * tell an empty object from an empty array, and an empty object root is
     * a missing-required-fields report, not a structural failure.
     *
     * @throws RuntimeException When the JSON is malformed or the decoded root is not a JSON object mapping.
     */
    public static function fromJson(string $json): static
    {
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                'Manifest is not valid JSON: ' . $e->getMessage(),
                0,
                $e,
            );
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(
                'Manifest root must be a JSON object, got ' . gettype($decoded) . '.',
            );
        }

        // shared-012: a list root is the wrong shape, not a sparse manifest.
        // `$decoded !== []` is the deliberate half of the Jwt::decodeJsonObject
        // mirror — the empty array keeps falling through to the validator so
        // an '{}' object root stays a field report (see the docblock above).
        if ($decoded !== [] && array_is_list($decoded)) {
            throw new RuntimeException(
                'Manifest root must be a JSON object, got a JSON array.',
            );
        }

        /** @var array<string, mixed> $decoded */
        return static::fromArray($decoded);
    }

    /**
     * Build a {@see Manifest} from an already-decoded array. Performs
     * the minimum coercion needed to populate the readonly properties;
     * full schema validation is opt-in via a separate validator.
     *
     * @param array<string, mixed> $data Decoded manifest payload.
     */
    public static function fromArray(array $data): static
    {
        $rawType = is_string($data['type'] ?? null) ? (string) $data['type'] : '';

        $name = is_string($data['name'] ?? null) ? (string) $data['name'] : '';
        $version = is_string($data['version'] ?? null) ? (string) $data['version'] : '';
        $minVersion = is_string($data['phlix_min_server_version'] ?? null)
            ? (string) $data['phlix_min_server_version']
            : '';
        $entry = is_string($data['entry'] ?? null) ? (string) $data['entry'] : '';

        $events = [];
        if (isset($data['events']) && is_array($data['events'])) {
            /** @var mixed $event */
            foreach ($data['events'] as $event) {
                if (is_string($event)) {
                    $events[] = $event;
                }
            }
        }

        $settings = [];
        if (isset($data['settings']) && is_array($data['settings'])) {
            /** @var mixed $value */
            foreach ($data['settings'] as $key => $value) {
                // The property's shape promise starts HERE. An entry
                // must carry a string `type` to join the typed view; anything
                // else is malformed and is dropped exactly like the non-array
                // and int-keyed arms below, while the untouched payload stays
                // in rawData for the consuming schema validator's report.
                // (`required`/`secret`/`default` keep their optional-shape
                // claim: those are value-typed by the validator, not here.)
                if (
                    is_string($key)
                    && is_array($value)
                    && isset($value['type'])
                    && is_string($value['type'])
                ) {
                    /** @var array{type: string, required?: bool, secret?: bool, default?: mixed} $value */
                    $settings[$key] = $value;
                }
            }
        }

        $signature = null;
        if (array_key_exists('signature', $data) && is_string($data['signature'])) {
            $signature = $data['signature'];
        }

        $unknownFields = [];
        /** @var array-key $key the `array<string, mixed>` key claim is not runtime truth */
        foreach (array_keys($data) as $key) {
            // PHP folds a decimal-integer-looking key ("42") to int 42, so the
            // `list<string>` promise needs the explicit cast: without it an
            // int reaches the strict-typed `string $field` of the consumer's
            // ManifestValidationReport and throws a TypeError. The cast is
            // wire-identical — the string form IS the key as written in JSON.
            $key = (string) $key;
            if (!in_array($key, self::KNOWN_TOP_LEVEL_KEYS, true)) {
                $unknownFields[] = $key;
            }
        }

        return new static(
            name: $name,
            version: $version,
            phlixMinServerVersion: $minVersion,
            type: $rawType,
            entry: $entry,
            events: $events,
            settings: $settings,
            signature: $signature,
            rawData: $data,
            unknownFields: $unknownFields,
        );
    }

    /**
     * Resolve the typed {@see ManifestType} enum for this manifest, or
     * null when the raw `type` string is not one of the known cases.
     * Callers that need a guaranteed-valid type should run the
     * validator first.
     */
    public function manifestType(): ?ManifestType
    {
        if ($this->type === '') {
            return null;
        }

        return ManifestType::tryFrom($this->type);
    }

    /**
     * Serialize the manifest back to its original decoded shape.
     *
     * Note: this returns the original decoded payload (`$this->rawData`)
     * verbatim — it is NOT a re-serialization of the mutated typed
     * properties. Any changes made to typed props after construction are
     * not reflected here.
     *
     * @deprecated since 0.12.0, use {@see self::getRawData()} instead.
     *             This method is kept for caller compatibility. Its removal
     *             clock is pinned to a consumer this package cannot move:
     *             `phlix-server`'s `Phlix\Plugins\Repository\PluginRepository`
     *             still calls `toArray()` when it upserts the installed-plugin
     *             row (its manifest_json stamp), so removal is gated on that
     *             caller migrating to {@see self::getRawData()} — a server
     *             ticket, tracked as shared-027. Until that migration lands
     *             this method stays; do not schedule a removal version.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->rawData;
    }

    /**
     * Access the original decoded manifest payload. Used by the
     * `phlix-server` validator (`Phlix\Plugins\Manifest\ManifestSchema`)
     * to feed the JSON Schema engine.
     *
     * @return array<string, mixed>
     *
     * @since 0.2.0
     */
    public function getRawData(): array
    {
        return $this->rawData;
    }

    /**
     * Top-level keys present in the manifest payload that are not part
     * of the recognized schema. Used by the validator to emit
     * `unknown_field` errors.
     *
     * @return list<string>
     *
     * @since 0.2.0
     */
    public function getUnknownFields(): array
    {
        return $this->unknownFields;
    }
}
