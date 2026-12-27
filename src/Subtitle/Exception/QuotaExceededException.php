<?php

/**
 * Quota Exceeded Exception — convention-shaped alias (class_alias shim).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Subtitle\Exception;

/**
 * BC alias: `QuotaExceededException` is the Exception-suffixed spelling of the
 * canonical {@see \Phlix\Shared\Subtitle\Exception\QuotaExceeded}, added by
 * S-shared-049 to cure shared-087 — the Subtitle quota exception was the sole
 * member of this package's exception family off the `*Exception` convention,
 * and the finding's prescribed cure is the alias rather than a break.
 *
 * Zero-cascade contract (seat law): a name that only gains an alias cannot
 * break a consumer, so nothing is re-pointed here. The canonical class stays
 * declared at `src/Subtitle/Exception/QuotaExceeded.php` and stays the name
 * `SubtitleSourceInterface` imports, documents in its `@throws` arm and
 * requires implementations to throw; every consumer that spells the old name
 * keeps working byte-identically, and new code may adopt the convention
 * shape. Deleting the old name is the later breaking half, not this step.
 *
 * adoption: census at landing — the old name is the one in live use
 * (`phlix-server` `SubtitleProviderQuotaRepository` and `SubtitleFetchService`,
 * the OpenSubtitles plugin's provider, plus this package's own interface and
 * suites); the aliased name is referenced by nothing outside this package
 * except this shim's own definition, docblock mentions, and the alias arms of
 * `tests/Subtitle/Exception/QuotaExceededTest.php` (which pins both names).
 *
 * REMOVAL MILESTONE: the doomed name here is the OLD one, not this alias —
 * the mirror of the `Arr/SecretRedactor` clock (phlix-shared-089), where the
 * shim carried the dying spelling. `QuotaExceeded` is kept through the whole
 * 0.x BC window and is removed no earlier than 1.0.0 (next major), after a
 * final estate census proves zero spellings of it in the wild; at that cut
 * this alias is promoted to the declared class and this file's body becomes
 * the class itself. Until then both names are test-pinned, so the removal
 * cannot ship silently.
 *
 * @package Phlix\Shared\Subtitle\Exception
 * @since S-shared-049 (phlix-shared-087 — Exception-suffixed alias over the
 *        canonical QuotaExceeded; ships in the next coordinated release)
 */
class_alias('Phlix\Shared\Subtitle\Exception\QuotaExceeded', 'Phlix\Shared\Subtitle\Exception\QuotaExceededException');
