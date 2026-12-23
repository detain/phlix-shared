<?php

/**
 * phpcs-tests.xml Self-Pin Test.
 *
 * shared-079 / DX-008: the `tests/` ruleset carries its own measurement in
 * its `<description>` prose — the totals line "A TOTAL OF 0 ERRORS AND 266
 * WARNINGS WERE FOUND IN 19 FILES", the per-file attribution quoted with it,
 * and the number of sniff exclusions the file grants. The DRIFT RITUAL at the
 * end of that prose has always said every step that adds test lines rotates
 * the figure, but nothing machine-checked the rotation: finding
 * phlix-shared-018 recorded one silent drift and the pin has been re-derived
 * by hand twice since. A figure nobody measures is not a tripwire, so this
 * test runs the gate exactly the way the ritual says to run it
 * (`phpcs --standard=phpcs-tests.xml --report=summary` from the repo root)
 * and refuses a prose number the live run does not print.
 *
 * It refuses an unearned exclusion in the same breath: every `<exclude>`
 * element in the ruleset must be enumerated as a numbered entry in the
 * description, and the count spelled out there must equal the number of
 * elements. A third exclusion added without its write-up reddens the suite.
 *
 * The warning figure also lives as a copy outside the ruleset — the comment
 * over the tests/ step in `.github/workflows/ci.yml`, which is where
 * phlix-shared-018's silent drift was measured twice before anyone noticed.
 * Those copies are read and compared with the live run too, so the pin cannot
 * rotate in one surface and stay stale in another.
 *
 * A failure here is a documentation bug with one honest fix: re-measure and
 * correct the figure in the same commit. Never "fix" it by adding an
 * exclusion — that is the ceiling-silence law stated in the ruleset itself.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Shared\Tests\Docs;

use DOMAttr;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use const PHP_BINARY;

/**
 * Tripwire for the phpcs-tests.xml self-pin and its exclusion census.
 */
#[CoversNothing]
final class PhpcsTestsSelfPinTest extends TestCase
{
    /** The ruleset whose prose this test guards. */
    private const RULESET = __DIR__ . '/../../phpcs-tests.xml';

    /**
     * The sentence introducing the CURRENT pin. Everything above it is the
     * historical record (the 360-errors-in-44-files measurement taken at
     * master 1880888 chose the two exclusions; it is quoted, not pinned), so
     * the pin is read from this marker down and never from the first totals
     * line in the file.
     */
    private const PIN_MARKER = 'The gate now reports:';

    /**
     * Words the prose may use to state the exclusion count, so the claim is
     * compared with the ruleset rather than admired.
     */
    private const NUMERALS = [
        'zero' => 0,
        'one' => 1,
        'two' => 2,
        'three' => 3,
        'four' => 4,
        'five' => 5,
        'six' => 6,
        'seven' => 7,
        'eight' => 8,
        'nine' => 9,
        'ten' => 10,
        'eleven' => 11,
        'twelve' => 12,
        'thirteen' => 13,
        'fourteen' => 14,
        'fifteen' => 15,
        'sixteen' => 16,
        'seventeen' => 17,
        'eighteen' => 18,
        'nineteen' => 19,
        'twenty' => 20,
    ];

    /** Memoised `--report=summary` output of the gate; the corpus is one run. */
    private static ?string $summary = null;

    /**
     * The pinned totals line must be what the gate prints today.
     */
    public function test_pinned_totals_line_matches_a_live_phpcs_run(): void
    {
        $pinned = $this->pinnedTotals();
        $live = $this->liveTotals();

        $this->assertSame(
            $live,
            $pinned,
            'phpcs-tests.xml self-pin drifted from the live gate. The prose claims '
            . self::render($pinned) . '; `phpcs --standard=phpcs-tests.xml --report=summary` '
            . 'measures ' . self::render($live) . '. Rotate the figure in the same commit '
            . '(DRIFT RITUAL, phpcs-tests.xml) — never add an exclusion to make it agree.',
        );
    }

    /**
     * The attribution quoted beside the totals ("104 ServerSettingsSchemaTest,
     * …, 59 spread over the remaining 14 files") must match the same live
     * report, file by file. A named fixture that stops being long-lined, gets
     * renamed, or changes count silently makes the prose a lie about the
     * corpus, which is the drift DX-008 was filed for.
     */
    public function test_pinned_per_file_attributions_match_the_live_report(): void
    {
        $prose = $this->pinnedProse();
        $matched = preg_match('/dominate\s+\(([^)]*)\)/', $prose, $parts);
        if ($matched !== 1) {
            self::fail(
                'the self-pin prose must carry its per-file attribution in the "(N File, …)" '
                . 'parenthetical after "dominate"; this test cannot check a figure it cannot find.',
            );
        }

        $claims = (string) preg_replace('/\s+/', ' ', $parts[1]);
        $live = $this->liveWarningsByFile();
        $named = [];
        $remainder = null;

        foreach (explode(',', $claims) as $chunk) {
            $claim = trim($chunk);

            if (preg_match('/^(\d+) spread over the remaining (\d+) files$/', $claim, $bits) === 1) {
                $remainder = ['warnings' => (int) $bits[1], 'files' => (int) $bits[2]];
                continue;
            }

            if (preg_match('/^(\d+) ([A-Za-z0-9_]+)$/', $claim, $bits) === 1) {
                $name = $bits[2];
                $this->assertArrayHasKey(
                    $name,
                    $live,
                    'phpcs-tests.xml attributes warnings to ' . $name . ', which the live summary '
                    . 'report does not list at all — the file was renamed, or its long lines were '
                    . 'fixed. Rotate the prose in the same commit.',
                );

                $named[$name] = true;

                $this->assertSame(
                    $live[$name],
                    (int) $bits[1],
                    'phpcs-tests.xml pins ' . $name . ' at ' . $bits[1] . ' warnings; the live '
                    . 'run measures ' . $live[$name] . '.',
                );
                continue;
            }

            self::fail('Unparseable attribution claim in the phpcs-tests.xml self-pin: "' . $claim . '".');
        }

        if ($remainder === null) {
            self::fail(
                'the self-pin prose must close its attribution with the "N spread over the '
                . 'remaining M files" tail; without it the long-line corpus is only half pinned.',
            );
        }

        $rest = array_diff_key($live, $named);

        $this->assertSame(
            count($rest),
            $remainder['files'],
            'the self-pin tail claims ' . $remainder['files'] . ' files beyond the named fixtures; '
            . 'the live report lists ' . count($rest) . ' — the named set and the corpus moved apart.',
        );

        $this->assertSame(
            array_sum($rest),
            $remainder['warnings'],
            'the self-pin tail claims ' . $remainder['warnings'] . ' warnings spread over the '
            . 'unnamed files; the live report sums ' . array_sum($rest) . '.',
        );
    }

    /**
     * The ruleset may exclude exactly what its description enumerates, and
     * counts the prose states in words. This is the half of the pin that
     * protects the ceiling: an exclusion added quietly would shrink the
     * measured corpus the totals line above is supposed to describe.
     */
    public function test_exclusion_census_in_the_prose_matches_the_ruleset_elements(): void
    {
        $granted = $this->exclusionNames();

        $this->assertNotEmpty(
            $granted,
            'phpcs-tests.xml grants no <exclude> element any more, so its description census is '
            . 'stale — either restore the exclusions or restate the prose without them.',
        );

        $described = $this->numberedExclusions();

        $this->assertSame(
            $granted,
            $described,
            'phpcs-tests.xml grants ' . count($granted) . ' sniff exclusion(s) ['
            . implode(', ', $granted) . '] but enumerates ' . count($described) . ' in its '
            . 'description [' . implode(', ', $described) . ']. Every exclusion needs its own '
            . 'numbered write-up: a count, a classification of what the violations are, and the '
            . 'reason PSR-12 does not require the sniff of test code.',
        );

        $claimed = $this->spelledOutExclusionCount();

        $this->assertSame(
            count($granted),
            $claimed,
            'phpcs-tests.xml says "' . $claimed . ' sniff exclusions" in prose but carries '
            . count($granted) . ' <exclude> element(s).',
        );
    }

    /**
     * The same figure is copied into prose outside the ruleset — the comment
     * over the tests/ step in `.github/workflows/ci.yml`, and the ruleset's
     * own exit-code paragraph. A second copy nothing measures is how
     * phlix-shared-018 happened twice, so every copy is read here and
     * compared with the live run rather than trusted.
     */
    public function test_prose_copies_of_the_warning_figure_match_the_live_run(): void
    {
        $live = $this->liveTotals()['warnings'];

        $surfaces = [
            'the ci.yml tests/ step comment' => dirname(__DIR__, 2) . '/.github/workflows/ci.yml',
            'the phpcs-tests.xml exit-code paragraph' => self::RULESET,
        ];

        foreach ($surfaces as $label => $path) {
            $flat = self::flatten((string) file_get_contents($path));

            // [\s#]* swallows the `#` continuation markers a hard-wrapped YAML
            // comment carries between the figure and the phrase it belongs to.
            $matched = preg_match('/the (\d+)[\s#]*pre-existing LineLength warnings/', $flat, $bits);
            if ($matched !== 1) {
                self::fail(
                    $label . ' must state the pre-existing LineLength warning count in the '
                    . '"the N pre-existing LineLength warnings" form; it does not, so this '
                    . 'tripwire cannot check the copy it exists to check.',
                );
            }

            $this->assertSame(
                $live,
                (int) $bits[1],
                $label . ' says ' . $bits[1] . ' pre-existing LineLength warnings; the live '
                . 'gate measures ' . $live . '. Rotate the copy in the same commit as the '
                . 'self-pin (DRIFT RITUAL, phpcs-tests.xml).',
            );
        }
    }

    /**
     * Every run of whitespace collapsed to one space, so a claim wrapped
     * across source lines is still one claim.
     */
    private static function flatten(string $text): string
    {
        $flat = preg_replace('/\s+/', ' ', $text);

        return $flat === null ? $text : $flat;
    }

    /**
     * The description text of the ruleset, verbatim.
     */
    private function description(): string
    {
        $document = new DOMDocument();
        if (!$document->load(self::RULESET)) {
            self::fail('phpcs-tests.xml must parse as XML for its self-pin to be readable.');
        }

        $node = $document->getElementsByTagName('description')->item(0);
        if ($node === null) {
            self::fail('phpcs-tests.xml must carry a <description> — the self-pin lives there.');
        }

        return $node->textContent;
    }

    /**
     * The description with every run of whitespace collapsed to one space, so
     * a claim wrapped across source lines is still one claim.
     */
    private function flatDescription(): string
    {
        $flat = preg_replace('/\s+/', ' ', $this->description());

        return $flat === null ? $this->description() : $flat;
    }

    /**
     * The flat description from the current-pin marker to its end.
     */
    private function pinnedProse(): string
    {
        $flat = $this->flatDescription();
        $offset = strpos($flat, self::PIN_MARKER);
        if ($offset === false) {
            self::fail(
                'phpcs-tests.xml must introduce its current self-pin with "' . self::PIN_MARKER
                . '" — without that anchor this test cannot tell the pinned figure apart from '
                . 'the historical measurements quoted above it.',
            );
        }

        return substr($flat, $offset);
    }

    /**
     * @return array{errors: int, warnings: int, files: int}
     */
    private function pinnedTotals(): array
    {
        return $this->totals($this->pinnedProse(), 'the self-pin prose');
    }

    /**
     * @return array{errors: int, warnings: int, files: int}
     */
    private function liveTotals(): array
    {
        return $this->totals($this->summary(), 'the live phpcs run');
    }

    /**
     * The "A TOTAL OF …" summary footer, wherever it was found.
     *
     * @param string $haystack where to look for the footer
     * @param string $label    what is being read, for the failure text
     *
     * @return array{errors: int, warnings: int, files: int}
     */
    private function totals(string $haystack, string $label): array
    {
        $matched = preg_match(
            '/A TOTAL OF (\d+) ERRORS AND (\d+) WARNINGS WERE FOUND IN (\d+) FILES/i',
            $haystack,
            $parts,
        );
        if ($matched !== 1) {
            self::fail($label . ' must carry an "A TOTAL OF n ERRORS AND m WARNINGS WERE FOUND IN '
                . 'k FILES" line; it does not, so there is nothing to compare.');
        }

        return [
            'errors' => (int) $parts[1],
            'warnings' => (int) $parts[2],
            'files' => (int) $parts[3],
        ];
    }

    /**
     * Live per-file warning counts from the summary report, keyed by basename
     * without the `.php` extension — the report truncates long paths behind a
     * leading `...`, so the basename is the only stable key, and it is the
     * form the prose uses too.
     *
     * @return array<string, int>
     */
    private function liveWarningsByFile(): array
    {
        $counts = [];

        foreach (explode("\n", $this->summary()) as $line) {
            if (preg_match('/^(\S+\.php)\s+(\d+)\s+(\d+)$/', trim($line), $bits) !== 1) {
                continue;
            }

            $key = basename($bits[1], '.php');
            $counts[$key] = (int) $bits[3];
        }

        $this->assertNotEmpty(
            $counts,
            'the live phpcs summary report listed no per-file rows at all — the gate ran against '
            . 'an empty corpus, which would make every figure above vacuous.',
        );

        return $counts;
    }

    /**
     * The sniff names the ruleset actually excludes, in document order.
     *
     * @return list<string>
     */
    private function exclusionNames(): array
    {
        $document = new DOMDocument();
        if (!$document->load(self::RULESET)) {
            self::fail('phpcs-tests.xml must parse as XML for its exclusion census to be readable.');
        }

        $nodes = (new DOMXPath($document))->query('/ruleset/rule/exclude/@name');
        if ($nodes === false) {
            self::fail('could not evaluate /ruleset/rule/exclude/@name against phpcs-tests.xml.');
        }

        $names = [];
        foreach ($nodes as $node) {
            // DOMNodeList iteration yields DOMNode; the attribute axis needs
            // the DOMAttr narrowing, and DOMAttr::$value is already a string.
            if ($node instanceof DOMAttr) {
                $names[] = $node->value;
            }
        }

        sort($names);

        return $names;
    }

    /**
     * The sniff names enumerated as numbered entries in the description, in
     * document order — the write-ups, not the elements.
     *
     * @return list<string>
     */
    private function numberedExclusions(): array
    {
        $count = preg_match_all(
            '/^\s*(\d+)\.\s+(PSR[0-9]\.[A-Za-z.]+)/m',
            $this->description(),
            $matches,
        );
        if ($count === false || $count === 0) {
            self::fail(
                'the phpcs-tests.xml description enumerates its exclusions as numbered entries '
                . '("1. PSR1.Methods.CamelCapsMethodName — …"); none were found, so the census '
                . 'this test guards has gone missing.',
            );
        }

        $names = $matches[2];
        sort($names);

        return $names;
    }

    /**
     * The exclusion count the prose spells out ("the two sniff exclusions
     * below account for ALL 360 errors").
     */
    private function spelledOutExclusionCount(): int
    {
        $matched = preg_match('/\b(\w+) sniff exclusions?\b/i', $this->flatDescription(), $bits);
        if ($matched !== 1) {
            self::fail(
                'the phpcs-tests.xml description states its exclusion count in words ("the two '
                . 'sniff exclusions"); this test reads that number and cannot proceed without it.',
            );
        }

        $word = strtolower($bits[1]);
        if (!isset(self::NUMERALS[$word])) {
            self::fail('unrecognised numeral "' . $word . '" in the phpcs-tests.xml exclusion census.');
        }

        return self::NUMERALS[$word];
    }

    /**
     * One `phpcs --standard=phpcs-tests.xml --report=summary` run from the
     * repo root — the measurement the DRIFT RITUAL prescribes — memoised for
     * the class, because three assertions read the same corpus.
     */
    private function summary(): string
    {
        if (self::$summary !== null) {
            return self::$summary;
        }

        $root = dirname(__DIR__, 2);
        $binary = $root . '/vendor/bin/phpcs';
        if (!is_executable($binary)) {
            self::fail(
                'the self-pin tripwire re-measures the corpus with the pinned phpcs binary at '
                . 'vendor/bin/phpcs; `composer install` provides it as a dev dependency.',
            );
        }

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $binary, '--standard=phpcs-tests.xml', '--report=summary'],
            $descriptors,
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            self::fail('could not start ' . $binary . ' to re-measure the self-pin.');
        }

        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        // The ruleset sets ignore_warnings_on_exit, so a warnings-only run
        // exits 0 by design. Any other exit is a real error in the corpus or
        // in the ruleset, and its own report is the message worth reading.
        if ($exit !== 0) {
            self::fail(
                'phpcs --standard=phpcs-tests.xml exited ' . $exit . ' while the self-pin was '
                . 'being re-measured:' . PHP_EOL . $stdout . $stderr,
            );
        }

        self::$summary = $stdout . $stderr;

        return self::$summary;
    }

    /**
     * @param array{errors: int, warnings: int, files: int} $totals
     */
    private static function render(array $totals): string
    {
        return $totals['errors'] . ' errors and ' . $totals['warnings'] . ' warnings in '
            . $totals['files'] . ' files';
    }
}
