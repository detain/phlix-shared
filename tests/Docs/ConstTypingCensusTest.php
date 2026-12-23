<?php

/**
 * Const Typing Census Test.
 *
 * shared-091 (S-shared-051): class-const typing drifted per kit — the
 * finding measured 13 typed files against 23 untyped. CONTRIBUTING.md
 * "Naming and typing laws" now settles it: every class constant
 * declared in src/ carries a PHP 8.3 type. The pre-law inventory is
 * grandfathered by the absolute ceiling below, derived from a measured
 * red at this landing: 103 untyped declarations across 28 files. The
 * ceiling may only move DOWN — type a grandfathered const and lower the
 * pin in the same change. The scanner is token-based, so docblock prose
 * and `use const` imports cannot spoof it, and the fixture test beside
 * the census proves the detector fires on untyped declarations and
 * stays silent on typed, nullable, union and comment-interleaved ones.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Docs;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Ratchet gate for typed class constants in src/ (shared-091).
 */
#[CoversNothing]
final class ConstTypingCensusTest extends TestCase
{
    /**
     * Grandfathered inventory: untyped class-const declarations in src/,
     * measured red 2026-12-23 as 103 declarations across 28 files. A new
     * untyped const pushes the count past this ceiling and reddens the
     * census; converting an old const only lowers the count, and the pin
     * comes down with the fix.
     */
    private const UNTYPED_CONST_CEILING = 103;

    public function test_untyped_class_consts_never_rise_above_the_grandfathered_ceiling(): void
    {
        $violations = self::scanSrc();

        $this->assertLessThanOrEqual(
            self::UNTYPED_CONST_CEILING,
            count($violations),
            'New untyped class const(s) in src/ — CONTRIBUTING.md "Naming and typing laws" '
            . 'requires every class constant to declare a type (shared-091). Offenders: '
            . implode(', ', $violations)
        );
    }

    /**
     * Non-vacuity: the detector must fire on exactly the untyped forms
     * and stay silent on the typed ones, including the shapes a regex
     * census would trip over — a comment between `const` and the name,
     * a nullable type, a union type, and a `use const` import.
     */
    public function test_scanner_flags_untyped_and_ignores_typed_declarations(): void
    {
        $code = <<<'PHP'
<?php

declare(strict_types=1);

use const Vendor\IMPORTED_CONST;

class Kit
{
    public const BARE = 'untyped';
    const string TYPED = 'x';
    private const ?int NULLABLE = null;
    const int|string UNION = 5;
    const
        AFTER_COMMENT = 1;
    public const array LIST = [];
    /** @var docblock text mentioning const SOMETHING must not count. */
    public const AFTER_DOCBLOCK = 2;
}
PHP;

        $names = array_column(self::untypedConstsIn($code), 'name');

        $this->assertSame(['BARE', 'AFTER_COMMENT', 'AFTER_DOCBLOCK'], $names);
    }

    /**
     * Walk every src/ PHP file and collect its untyped class-const
     * declarations. Fails loud on a missing or empty corpus — the
     * census never runs vacuous.
     *
     * @return list<string> one "src/path.php:line NAME" per untyped declaration
     */
    private static function scanSrc(): array
    {
        $prefix = dirname(__DIR__, 2) . '/';
        $root = $prefix . 'src';
        if (!is_dir($root)) {
            self::fail('src/ must exist at the package root for the census to run.');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        $violations = [];
        $scanned = 0;
        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $scanned++;

            $code = file_get_contents($file->getPathname());
            if (!is_string($code)) {
                self::fail('census could not read ' . $file->getPathname());
            }

            $relative = str_replace($prefix, '', $file->getPathname());
            foreach (self::untypedConstsIn($code) as $found) {
                $violations[] = $relative . ':' . $found['line'] . ' ' . $found['name'];
            }
        }

        if ($scanned === 0) {
            self::fail('the census scanned zero src/ PHP files — refusing vacuous green.');
        }

        return $violations;
    }

    /**
     * The untyped class-const declarations in one PHP source: a T_CONST
     * whose first significant token after it is the constant name itself
     * (a lone T_STRING followed by the assignment `=`). Anything between
     * `const` and the name is a type; a `const` preceded by `use` is an
     * import, not a declaration.
     *
     * @return list<array{name: string, line: int}>
     */
    private static function untypedConstsIn(string $code): array
    {
        $tokens = token_get_all($code);
        $total = count($tokens);
        $found = [];

        for ($i = 0; $i < $total; $i++) {
            $token = $tokens[$i];
            if (!is_array($token) || $token[0] !== T_CONST) {
                continue;
            }

            $prevIsUse = false;
            for ($p = $i - 1; $p >= 0; $p--) {
                $prev = $tokens[$p];
                if (is_array($prev) && in_array($prev[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $prevIsUse = is_array($prev) && $prev[0] === T_USE;
                break;
            }
            if ($prevIsUse) {
                continue;
            }

            $significant = [];
            for ($j = $i + 1; $j < $total; $j++) {
                $candidate = $tokens[$j];
                if (is_array($candidate) && in_array($candidate[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($candidate === '=') {
                    break;
                }
                $significant[] = $candidate;
            }

            if (count($significant) !== 1) {
                continue;
            }

            $nameToken = $significant[0];
            if (is_array($nameToken) && $nameToken[0] === T_STRING) {
                $found[] = ['name' => $nameToken[1], 'line' => $nameToken[2]];
            }
        }

        return $found;
    }
}
