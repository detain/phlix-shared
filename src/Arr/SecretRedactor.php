<?php

/**
 * Secret Redactor — legacy Arr name (class_alias shim).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Arr;

/**
 * BC alias: the kernel was promoted to {@see \Phlix\Shared\Security\SecretRedactor}
 * by S-shared-10 (phlix-shared-010). The four concrete *arr clients and the
 * shared base — the same-namespace callers — all import the canonical
 * Security name explicitly since the promotion, so nothing in `src/`
 * resolves through this alias any more; it survives only for external `use`
 * lines that still spell the old name. The exact-value kernel here is the
 * same code that has shipped under this name since 0.11.0, now with the
 * pattern arms added at the canonical home. New consumers should import the
 * Security name; this one is kept for compatibility and roster hygiene
 * (S-shared-15).
 *
 * adoption: unadopted — estate census re-derived 2026-12-23: the aliased
 * name is referenced by nothing outside this package except this shim's
 * own definition, docblock mentions, and the alias arms of
 * `tests/Arr/SecretRedactorTest.php` (which pins both names).
 *
 * REMOVAL MILESTONE (phlix-shared-089): keep through the whole 0.x BC
 * window; the alias is removed no earlier than 1.0.0 (next major), after a
 * final estate census proves zero spellings of the old name in the wild.
 *
 * @package Phlix\Shared\Arr
 * @since 0.11.0
 */
class_alias('Phlix\Shared\Security\SecretRedactor', 'Phlix\Shared\Arr\SecretRedactor');
