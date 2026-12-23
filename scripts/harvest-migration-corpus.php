<?php

/**
 * harvest-migration-corpus.php — regenerate the M-31 migration-checksum corpus.
 *
 * ## The defect this file closes (finding shared-094)
 *
 * `tests/Database/__fixtures__/MigrationChecksumCorpus.php` is generated data, and its
 * header named the generator that produced it: `/tmp/opencode/shrecap-1216/harvest-m31.php`
 * plus a gate log beside it. Both lived in a scratch directory belonging to a lane that
 * had already finished. So the fixture advertised a reproduction path that did not exist,
 * and `MigrationCorpusEqualityTest` could tell you the corpus had drifted while nothing
 * in the repo could refresh it — the committed hashes were an article of faith, not a
 * checked claim. This script is that generator, committed.
 *
 * ## What it does
 *
 *  1. Locates both consumer checkouts with the same reachability discipline the test
 *     uses: an explicit `PHLIX_SERVER_REPO` / `PHLIX_HUB_REPO` pointer, else a sibling
 *     of this package, else it FAILS LOUD. A missing consumer is never silently
 *     skipped — a corpus harvested from one repo is not the corpus the test pins.
 *  2. Calls each consumer's OWN `MigrationRunner::checksum()`. phlix-server's is a
 *     private static and is reached by reflection; phlix-hub's is public. The fixture's
 *     entire value is that it records what the CONSUMERS compute, so the harvest must
 *     not substitute this package's kernel for theirs and grade its own homework.
 *  3. Recomputes every file with `Phlix\Shared\Database\MigrationChecksum` and aborts,
 *     writing nothing, if any single file diverges. That equality is the claim the
 *     fixture certifies; a harvest that tolerated a divergence would commit a lie.
 *  4. Emits the fixture with rows sorted by (repo, relpath) strcmp, so re-harvesting an
 *     unchanged estate is byte-identical rather than a diff of shuffling.
 *
 * ## Deliberately absent: a generation timestamp
 *
 * The header stamps the two consumer TIPS (content-addressed provenance — the thing that
 * actually determines the hashes) and the lineage, but no wall-clock date. A date would
 * change the file on every run even when every hash is identical, which turns
 * `--check` into a recurring false alarm and a re-harvest diff into noise. The commit
 * that carries a refreshed fixture already records when it happened.
 *
 * ## Usage
 *
 *     php scripts/harvest-migration-corpus.php           # rewrite the fixture
 *     php scripts/harvest-migration-corpus.php --check   # exit 1 if the data needs it
 *
 * Both arms exit non-zero on any problem and print `harvest-migration-corpus: <why>` to
 * stderr. There is no mode that writes a fixture containing an unverified row.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

/**
 * Fixture location, relative to this package's root.
 */
const HARVEST_FIXTURE = 'tests/Database/__fixtures__/MigrationChecksumCorpus.php';

/**
 * The two consumers, as the harvest needs to know them: the class owning `checksum()`,
 * where that class lives in the checkout, the env pointer that may name the checkout,
 * and whether the method is private (server) or public (hub).
 *
 * @var array<string, array{class: string, source: string, env: string, private: bool}>
 */
const HARVEST_CONSUMERS = [
    'phlix-server' => [
        'class' => 'Phlix\Common\Database\MigrationRunner',
        'source' => 'src/Common/Database/MigrationRunner.php',
        'env' => 'PHLIX_SERVER_REPO',
        'private' => true,
    ],
    'phlix-hub' => [
        'class' => 'Phlix\Hub\Common\Database\MigrationRunner',
        'source' => 'src/Common/Database/MigrationRunner.php',
        'env' => 'PHLIX_HUB_REPO',
        'private' => false,
    ],
];

/**
 * Historical provenance carried forward on every harvest, so a refresh cannot launder
 * the lineage out of the file it regenerates.
 */
const HARVEST_LINEAGE = [
    'Lineage: v0.57 leg 0.12 (M-31) design pre-proof harness, first harvested 2026-11-19,',
    'refreshed 2026-12-10 (L-shared-harvest-1210) and 2026-12-16 (lane shrecap-1216).',
    'Those runs cited an ephemeral /tmp generator; the generator is this file.',
];

/**
 * Report a fatal problem and stop without writing anything.
 *
 * @param string $message What went wrong, in one sentence.
 */
function harvestAbort(string $message): void
{
    fwrite(STDERR, 'harvest-migration-corpus: ' . $message . "\n");
    exit(1);
}

/**
 * Resolve a consumer checkout the way the test resolves one, or fail loudly.
 *
 * @param string $repo    Checkout directory name, used for the sibling fallback.
 * @param string $envName Name of the env pointer that may override the fallback.
 *
 * @return string Absolute path to the consumer's package root.
 */
function resolveRepoRoot(string $repo, string $envName): string
{
    $env = getenv($envName);

    if ($env !== false && $env !== '') {
        $path = rtrim($env, '/');

        if (!is_dir($path . '/migrations')) {
            harvestAbort(sprintf(
                '%s points at "%s", but "%s/migrations" is not a directory — fix the pointer or unset it.',
                $envName,
                $env,
                $path
            ));
        }

        return $path;
    }

    $sibling = dirname(__DIR__, 2) . '/' . $repo;

    if (!is_dir($sibling . '/migrations')) {
        harvestAbort(sprintf(
            'no %s checkout reachable: %s/migrations does not exist. Place the repo beside %s '
            . 'or point %s at it.',
            $repo,
            $sibling,
            dirname(__DIR__, 2),
            $envName
        ));
    }

    return $sibling;
}

/**
 * The consumer tip the fixture stamps, or an honest marker when git cannot answer.
 *
 * @param string $root Absolute path to the consumer's package root.
 *
 * @return string A 40-hex sha, or a short reason it is unavailable.
 */
function gitTip(string $root): string
{
    if (!is_dir($root . '/.git')) {
        return 'unknown (not a git checkout)';
    }

    if (!function_exists('exec')) {
        return 'unknown (exec disabled)';
    }

    /** @var list<string> $out */
    $out = [];
    exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD 2>/dev/null', $out, $rc);

    $sha = trim($out[0] ?? '');

    return $rc === 0 && preg_match('/^[0-9a-f]{40}$/', $sha) === 1 ? $sha : 'unknown (git rev-parse failed)';
}

/**
 * Load a consumer's own normalizer and hand it back as a callable.
 *
 * The class file is required by path rather than through any autoloader on purpose: the
 * harvest must run the code in the sibling CHECKOUT. A consumer's `vendor/` copy could
 * shadow it — and could even carry a stale copy of this very package, which would make
 * the consumer-vs-kernel comparison circular.
 *
 * @param string                                       $root Absolute path to the checkout.
 * @param array{class: string, source: string, env: string, private: bool} $spec Consumer spec.
 *
 * @return callable(string): string The consumer's own checksum of a migration's bytes.
 */
function consumerChecksumFn(string $root, array $spec): callable
{
    $file = $root . '/' . $spec['source'];

    if (!is_file($file)) {
        harvestAbort(sprintf('expected %s at %s.', $spec['class'], $file));
    }

    require_once $file;

    if (!class_exists($spec['class'], false)) {
        harvestAbort(sprintf('%s did not declare %s.', $file, $spec['class']));
    }

    try {
        $method = new ReflectionMethod($spec['class'], 'checksum');
    } catch (ReflectionException $e) {
        harvestAbort(sprintf('%s has no checksum() method: %s', $spec['class'], $e->getMessage()));
    }

    if (!$method->isStatic()) {
        harvestAbort(sprintf('%s::checksum() is not static, so the harvest cannot call it.', $spec['class']));
    }

    // No-op since PHP 8.1, kept because it states the intent: server's is private.
    $method->setAccessible(true);

    return static fn (string $sql): string => $method->invoke(null, $sql);
}

/**
 * Harvest one consumer's whole migration corpus.
 *
 * @param string              $repo     Repo name, as stamped in each row.
 * @param string              $root     Absolute path to the checkout.
 * @param callable(string): string $consumerChecksum The consumer's own normalizer.
 *
 * @return array{rows: list<array{repo: string, relpath: string, raw_md5: string, consumer_checksum: string}>, diverged: list<string>}
 */
function harvestRepo(string $repo, string $root, callable $consumerChecksum): array
{
    $files = glob($root . '/migrations/*.sql');

    if ($files === false || $files === []) {
        harvestAbort(sprintf('%s: no migrations/*.sql found in %s.', $repo, $root . '/migrations'));
    }

    sort($files, SORT_STRING);

    $rows = [];
    $diverged = [];

    foreach ($files as $file) {
        $bytes = file_get_contents($file);

        if (!is_string($bytes)) {
            harvestAbort(sprintf('%s: cannot read %s.', $repo, $file));
        }

        $relpath = basename($file);

        if (preg_match('/^[A-Za-z0-9._-]+$/', $relpath) !== 1) {
            harvestAbort(sprintf('%s: refusing to emit %s — unexpected filename characters.', $repo, $relpath));
        }

        $consumer = $consumerChecksum($bytes);
        $shared = \Phlix\Shared\Database\MigrationChecksum::checksum($bytes);

        if ($consumer !== $shared) {
            $diverged[] = sprintf('%s/%s consumer=%s shared=%s', $repo, $relpath, $consumer, $shared);
        }

        $rows[] = [
            'repo' => $repo,
            'relpath' => $relpath,
            'raw_md5' => md5($bytes),
            'consumer_checksum' => $consumer,
        ];
    }

    return ['rows' => $rows, 'diverged' => $diverged];
}

/**
 * The docblock the generated fixture carries, naming this script as its generator.
 *
 * @param int                                              $count Total rows harvested.
 * @param array<string, int>                               $byRepo Rows per repo, for the census line.
 * @param array<string, string>                            $tips   Consumer tips at harvest time.
 *
 * @return list<string> Header lines, without the leading `<?php` or the trailing body.
 */
function renderHeader(int $count, array $byRepo, array $tips): array
{
    $census = [];
    foreach ($byRepo as $repo => $n) {
        $census[] = $n . ' ' . $repo;
    }

    $tipLine = [];
    foreach ($tips as $repo => $sha) {
        $tipLine[] = $repo . ' ' . $sha;
    }

    return array_merge([
        '/**',
        ' * Migration checksum corpus fixture — GENERATED data, do not hand-edit.',
        ' *',
        ' * Produced by scripts/harvest-migration-corpus.php in this repository; refresh it',
        ' * by running that script, never by editing this file (finding shared-094: earlier',
        ' * headers cited an ephemeral /tmp generator, which made the re-harvest loop',
        ' * unreproducible from the repo).',
        ' *',
        ' * Every consumer migration file, hashed by the CONSUMER\'s own',
        ' * MigrationRunner::checksum (server via reflection on the private static; hub',
        ' * public) at the generation tips recorded below. consumer_checksum',
        ' * === shared MigrationChecksum::checksum(bytes) was asserted for ALL ' . $count,
        ' * files at harvest time; the harvest writes nothing if any file diverges.',
        ' *',
    ], array_map(static fn (string $line): string => ' * ' . $line, HARVEST_LINEAGE), [
        ' *',
        ' * Generation tips: ' . implode(" /\n * ", $tipLine) . '.',
        ' * Rows ordered by (repo, relpath) strcmp; relpath is basename under',
        ' * <repo>/migrations/. Census: ' . implode(', ', $census) . '.',
        ' *',
        ' * @copyright 2026 Joe Huss <detain@interserver.net>',
        ' * @license   MIT',
        ' */',
    ]);
}

/**
 * Render the whole fixture file.
 *
 * @param list<array{repo: string, relpath: string, raw_md5: string, consumer_checksum: string}> $rows
 * @param array<string, string> $tips
 */
function renderFixture(array $rows, array $tips): string
{
    $byRepo = [];
    foreach ($rows as $row) {
        $byRepo[$row['repo']] = ($byRepo[$row['repo']] ?? 0) + 1;
    }

    ksort($byRepo, SORT_STRING);

    $out = "<?php\n\n";
    foreach (renderHeader(count($rows), $byRepo, $tips) as $line) {
        $out .= $line . "\n";
    }

    $out .= "\ndeclare(strict_types=1);\n\nreturn [\n";

    foreach ($rows as $row) {
        $out .= "    [\n";
        $out .= "        'repo' => '" . $row['repo'] . "',\n";
        $out .= "        'relpath' => '" . $row['relpath'] . "',\n";
        $out .= "        'raw_md5' => '" . $row['raw_md5'] . "',\n";
        $out .= "        'consumer_checksum' => '" . $row['consumer_checksum'] . "',\n";
        $out .= "    ],\n";
    }

    return $out . "];\n";
}

/**
 * Split a committed fixture into its generated body, ignoring the header.
 *
 * `--check` compares bodies, not whole files: the header stamps the tips the harvest ran
 * at, and consumer tips move on every commit to those repos while their migration bytes
 * stay put. Data drift is what requires a conscious re-harvest.
 *
 * @param string $contents Contents of a fixture file.
 *
 * @return string Everything from the `declare` line down.
 */
function fixtureBody(string $contents): string
{
    $at = strpos($contents, "\ndeclare(strict_types=1);\n");

    return $at === false ? $contents : substr($contents, $at + 1);
}

// --------------------------------------------------------------------------- body

$argvCopy = $_SERVER['argv'] ?? [];
$checkMode = in_array('--check', $argvCopy, true);

require_once dirname(__DIR__) . '/src/Database/MigrationChecksum.php';

$rows = [];
$diverged = [];
$tips = [];

foreach (HARVEST_CONSUMERS as $repo => $spec) {
    $root = resolveRepoRoot($repo, $spec['env']);
    $tips[$repo] = gitTip($root);

    $harvest = harvestRepo($repo, $root, consumerChecksumFn($root, $spec));

    foreach ($harvest['rows'] as $row) {
        $rows[] = $row;
    }

    foreach ($harvest['diverged'] as $line) {
        $diverged[] = $line;
    }
}

if ($diverged !== []) {
    harvestAbort(sprintf(
        "the shared kernel diverged from the consumers' own normalizers on %d file(s). "
        . 'This is the exact divergence the fixture exists to catch, so nothing was written:' . "\n  %s",
        count($diverged),
        implode("\n  ", $diverged)
    ));
}

usort($rows, static function (array $a, array $b): int {
    return $a['repo'] === $b['repo']
        ? strcmp($a['relpath'], $b['relpath'])
        : strcmp($a['repo'], $b['repo']);
});

$fixturePath = dirname(__DIR__) . '/' . HARVEST_FIXTURE;
$rendered = renderFixture($rows, $tips);

$counts = [];
foreach ($rows as $row) {
    $counts[$row['repo']] = ($counts[$row['repo']] ?? 0) + 1;
}

$census = [];
foreach ($counts as $repo => $n) {
    $census[] = $repo . '=' . $n;
}

if (!is_file($fixturePath)) {
    if ($checkMode) {
        harvestAbort(sprintf('no fixture at %s — run the harvest without --check.', $fixturePath));
    }

    fwrite(STDOUT, 'harvest-migration-corpus: no committed fixture, writing a fresh one.' . "\n");
} elseif ($checkMode) {
    $committed = file_get_contents($fixturePath);

    if (!is_string($committed)) {
        harvestAbort(sprintf('cannot read %s.', $fixturePath));
    }

    if (fixtureBody($committed) === fixtureBody($rendered)) {
        fwrite(STDOUT, sprintf(
            "harvest-migration-corpus: corpus=%d mismatches=0 in sync — %s; tips: %s\n",
            count($rows),
            implode(', ', $census),
            implode(' / ', array_map(static fn (string $r, string $s): string => $r . ' ' . $s, array_keys($tips), $tips))
        ));
        exit(0);
    }

    harvestAbort(
        'the migration corpus on disk differs from the committed fixture — a conscious '
        . 're-harvest is required: run `php scripts/harvest-migration-corpus.php` and '
        . 'commit the refreshed fixture.'
    );
}

if (file_put_contents($fixturePath, $rendered) === false) {
    harvestAbort(sprintf('cannot write %s.', $fixturePath));
}

fwrite(STDOUT, sprintf(
    "harvest-migration-corpus: corpus=%d mismatches=0 — wrote %s (%s; tips: %s)\n",
    count($rows),
    $fixturePath,
    implode(', ', $census),
    implode(' / ', array_map(static fn (string $r, string $s): string => $r . ' ' . $s, array_keys($tips), $tips))
));
