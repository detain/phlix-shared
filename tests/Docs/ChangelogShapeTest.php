<?php

/**
 * Changelog Shape Test.
 *
 * shared-044 + shared-096 (S-shared-031): pins the CHANGELOG house form
 * forward under the `[Unreleased]` bucket. AGENTS.md "CHANGELOG entry
 * style (forward-only)" settles ONE shape: a category label at the start
 * of a line (`Added:`, `Changed:`, `Fixed:`, `Tests:` or `Docs:`), a
 * colon, then the substance as the paragraph itself — and rejects the
 * drifted shapes: asterisk/hyphen-bulleted category entries, `###`
 * sub-headings, and the stray "Also this cut:" lead-in (phlix-shared-041).
 * The guard is forward-only by the verbatim-history rule: released
 * sections stay exactly as shipped, so the v0.60.0 shape violation is
 * convicted by the dated forward erratum under `[Unreleased]` — which the
 * quote pin below checks — never by a retro rewrite. The bucket's mere
 * presence above the newest release heading is the shared-096 law: post-
 * tag src/ work needs a place to accumulate or the next release fold has
 * nothing to hang off.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Docs;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Locks the `[Unreleased]` section of CHANGELOG.md to the one-form house
 * shape and pins the shared-044 forward erratum beside it.
 */
#[CoversNothing]
final class ChangelogShapeTest extends TestCase
{
    /** The literal bucket heading AGENTS.md's forward-only law requires. */
    private const UNRELEASED_HEADING = '## [Unreleased]';

    /** The five category labels AGENTS.md settles as the house entry form. */
    private const LABELS = ['Added', 'Changed', 'Fixed', 'Tests', 'Docs'];

    public function test_unreleased_bucket_sits_above_the_newest_release_heading(): void
    {
        $lines = self::changelogLines();
        $unreleasedAt = self::indexOf($lines, self::UNRELEASED_HEADING);
        if ($unreleasedAt === null) {
            self::fail(
                'CHANGELOG.md must carry the literal `' . self::UNRELEASED_HEADING
                . '` heading: post-tag src/ work needs the bucket (shared-096).'
            );
        }

        $newestReleaseAt = null;
        foreach ($lines as $index => $line) {
            if (preg_match('/^## \[\d+\.\d+\.\d+\]/', $line) === 1) {
                $newestReleaseAt = $index;
                break;
            }
        }
        if ($newestReleaseAt === null) {
            self::fail(
                'CHANGELOG.md must carry at least one `## [x.y.z]` release heading — '
                . 'the [Unreleased] bucket has no newest release to sit above; refusing vacuous green.'
            );
        }

        $this->assertLessThan(
            $newestReleaseAt,
            $unreleasedAt,
            'The [Unreleased] bucket must sit above the newest release heading, not below the history.'
        );
    }

    public function test_unreleased_entries_take_the_one_form_house_shape(): void
    {
        $body = self::unreleasedBody();
        $paragraphs = preg_split('/\n[ \t]*\n/', trim($body));
        if ($paragraphs === false) {
            self::fail('preg_split over the [Unreleased] body must succeed.');
        }

        $violations = [];
        $entryCount = 0;
        foreach ($paragraphs as $paragraph) {
            $paragraphLines = array_values(array_filter(
                explode("\n", $paragraph),
                static fn (string $line): bool => trim($line) !== ''
            ));
            if ($paragraphLines === []) {
                continue;
            }
            $entryCount++;

            $lead = $paragraphLines[0];
            $leadLabelled = preg_match(
                '/^(' . implode('|', self::LABELS) . '): /',
                $lead
            ) === 1;
            if (!$leadLabelled) {
                $violations[] = 'entry lead-in must open with one of '
                    . implode('/', self::LABELS) . ': — found: ' . $lead;
            }

            foreach ($paragraphLines as $line) {
                if (preg_match('/^([-*] |#{2,} )/', $line) === 1) {
                    $violations[] = 'bulleted or sub-headed line (flat paragraphs only): ' . $line;
                }
                if (preg_match('/^Also this cut:/i', $line) === 1) {
                    $violations[] = 'stray "Also this cut:" lead-in (phlix-shared-041): ' . $line;
                }
            }
        }

        if ($entryCount === 0) {
            self::fail('the [Unreleased] body exposes zero entries — refusing vacuous green.');
        }
        $this->assertSame(
            [],
            $violations,
            'every [Unreleased] entry must take the one-form house shape (AGENTS.md forward-only rule).'
        );
    }

    /**
     * shared-044's two halves must both be on the forward record: the
     * erratum names the finding, and it restamps the garbled plate-wave
     * owner order correctly. Whitespace is collapsed first so the pins
     * are hard-wrap independent (the released garbled spelling stays in
     * the body quoting the damage — the restamp must still match).
     */
    public function test_forward_erratum_names_shared044_and_restamps_the_owner_quote(): void
    {
        $body = self::normalizeSpaces(self::unreleasedBody());

        $this->assertStringContainsString(
            'shared-044',
            $body,
            'the [Unreleased] section must carry the dated forward erratum naming shared-044.'
        );
        $this->assertStringContainsString(
            '"go ahead do all the owner plate items"',
            $body,
            'the forward erratum must restamp the 2026-12-11 plate-wave owner order correctly.'
        );
    }

    /**
     * @return list<string>
     */
    private static function changelogLines(): array
    {
        $changelogPath = dirname(__DIR__, 2) . '/CHANGELOG.md';
        if (!is_file($changelogPath)) {
            self::fail('CHANGELOG.md must exist at the package root.');
        }
        return explode("\n", (string) file_get_contents($changelogPath));
    }

    /**
     * @param list<string> $lines
     */
    private static function indexOf(array $lines, string $needle): ?int
    {
        foreach ($lines as $index => $line) {
            if ($line === $needle) {
                return $index;
            }
        }
        return null;
    }

    /**
     * The [Unreleased] body: every line between the bucket heading and
     * the next `## ` heading. Fails loud when the bucket is missing or
     * empty — the shape guard never runs vacuous.
     */
    private static function unreleasedBody(): string
    {
        $lines = self::changelogLines();
        $start = self::indexOf($lines, self::UNRELEASED_HEADING);
        if ($start === null) {
            self::fail(
                'CHANGELOG.md must carry the `## [Unreleased]` heading before the shape guard can run.'
            );
        }

        $body = [];
        $total = count($lines);
        for ($index = $start + 1; $index < $total; $index++) {
            if (preg_match('/^## /', $lines[$index]) === 1) {
                break;
            }
            $body[] = $lines[$index];
        }

        $text = implode("\n", $body);
        if (trim($text) === '') {
            self::fail(
                'the [Unreleased] body is empty — refusing vacuous green; '
                . 'land forward entries or retire the heading.'
            );
        }
        return $text;
    }

    /**
     * Collapse all whitespace runs (including hard-wrap newlines) to
     * single spaces so the quote pins below are wrap independent.
     */
    private static function normalizeSpaces(string $text): string
    {
        $collapsed = preg_replace('/\s+/', ' ', $text);
        if ($collapsed === null) {
            self::fail('Whitespace collapse over the [Unreleased] body must succeed.');
        }
        return $collapsed;
    }
}
