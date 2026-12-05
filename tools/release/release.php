<?php

/**
 * Prepares the files of a release (plan P8.6, docs/RELEASING.md). It checks, builds, sums and signs; it never tags,
 * commits, pushes or uploads: those steps are yours.
 *
 *   php tools/release/release.php --version=0.1.0 [--out=DIR] [--key=FILE] [--shim=FILE] [--app=DIR]... [--allow-dirty]
 *
 * --version      the version, without "v" (semantic versioning: 0.1.0, 1.2.3-rc.1)
 * --out          where to write (default dist/release); the files go in DIR/raphp-<version>/, which must not exist
 * --key          an SSH private key (ed25519) to sign SHA256SUMS with; without it the sums are written unsigned
 * --shim         the shim to ship (default: the glibc 2.17 build of `make shim-portable`); --shim=none ships none
 * --app          an application folder to ship as a single executable (repeatable), built by build/raphp-build.sh
 * --allow-dirty  go on with uncommitted changes (for a rehearsal: the source archive is still the last commit)
 * --root         the repository (default: this one; for the tests)
 *
 * The checks: the version is semantic; CHANGELOG.md has a "## [<version>] - YYYY-MM-DD" section under
 * "## [Unreleased]"; the working tree is clean; the tag v<version> does not exist yet.
 *
 * Exit codes: 0 done, 1 a check or a step failed, 2 wrong arguments.
 */

declare(strict_types=1);

const SIGNING_NAMESPACE = 'raphp-release';
const SEMVER = '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*))?\z/';
const NULL_DEVICE = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

function fail(string $message, int $code = 1): never
{
    fwrite(STDERR, "release: {$message}\n");

    exit($code);
}

function say(string $message): void
{
    fwrite(STDOUT, $message . "\n");
}

/**
 * Runs a command (an argument list, no shell) and returns its standard output; fails on a non-zero exit.
 *
 * @param list<string> $command
 */
function run(array $command, ?string $cwd = null, ?string $stdin = null, bool $quiet = false): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        fail('cannot start ' . $command[0]);
    }
    fwrite($pipes[0], $stdin ?? '');
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code !== 0) {
        fail(implode(' ', $command) . " failed ({$code})" . ($quiet ? '' : ': ' . trim($err . "\n" . $out)));
    }

    return $out;
}

/** @param list<string> $command */
function succeeds(array $command, string $cwd): bool
{
    $process = proc_open($command, [0 => ['file', NULL_DEVICE, 'r'], 1 => ['file', NULL_DEVICE, 'w'], 2 => ['file', NULL_DEVICE, 'w']], $pipes, $cwd);

    return is_resource($process) && proc_close($process) === 0;
}

// ---- arguments

$version = null;
$out = null;
$key = null;
$shim = null;
$apps = [];
$allowDirty = false;
$root = dirname(__DIR__, 2);
foreach (array_slice($argv ?? [], 1) as $argument) {
    match (true) {
        str_starts_with($argument, '--version=') => $version = substr($argument, 10),
        str_starts_with($argument, '--out=') => $out = substr($argument, 6),
        str_starts_with($argument, '--key=') => $key = substr($argument, 6),
        str_starts_with($argument, '--shim=') => $shim = substr($argument, 7),
        str_starts_with($argument, '--app=') => $apps[] = substr($argument, 6),
        str_starts_with($argument, '--root=') => $root = substr($argument, 7),
        $argument === '--allow-dirty' => $allowDirty = true,
        default => fail("unknown argument {$argument}; see the comment at the top of this script", 2),
    };
}
if ($version === null) {
    fail('--version is required, for example --version=0.1.0', 2);
}
$real = realpath($root);
$root = $real !== false ? $real : fail("no folder {$root}", 2);
$out ??= $root . '/dist/release';

// ---- checks

if (preg_match(SEMVER, $version) !== 1) {
    fail("\"{$version}\" is not a semantic version (MAJOR.MINOR.PATCH, a pre-release after \"-\"; no \"v\")", 2);
}

$changelog = @file_get_contents($root . '/CHANGELOG.md');
if ($changelog === false) {
    fail('no CHANGELOG.md');
}
$heading = '/^## \[' . preg_quote($version, '/') . '\] - (\d{4}-\d{2}-\d{2})$/m';
if (preg_match($heading, $changelog, $match, PREG_OFFSET_CAPTURE) !== 1) {
    fail("CHANGELOG.md has no \"## [{$version}] - YYYY-MM-DD\" section: rename \"## [Unreleased]\" and add a new empty one above it");
}
$date = DateTimeImmutable::createFromFormat('!Y-m-d', $match[1][0]);
if ($date === false || $date->format('Y-m-d') !== $match[1][0]) {
    fail("CHANGELOG.md: {$match[1][0]} is not a date");
}
$unreleased = strpos($changelog, "\n## [Unreleased]");
if ($unreleased === false || $unreleased > $match[0][1]) {
    fail('CHANGELOG.md: keep an "## [Unreleased]" section above the release');
}

if (!succeeds(['git', 'rev-parse', '--git-dir'], $root)) {
    fail("{$root} is not a git repository (or git refuses it: see safe.directory)");
}
if (succeeds(['git', 'rev-parse', '-q', '--verify', "refs/tags/v{$version}"], $root)) {
    fail("the tag v{$version} exists already");
}
$dirty = trim(run(['git', 'status', '--porcelain', '--untracked-files=normal'], $root));
if ($dirty !== '') {
    if (!$allowDirty) {
        fail("the working tree has uncommitted changes (commit them first, or --allow-dirty for a rehearsal):\n" . $dirty);
    }
    say('warning: uncommitted changes; the source archive is the last commit, not the working tree');
}
$commit = trim(run(['git', 'rev-parse', 'HEAD'], $root));

if ($key !== null && (!is_file($key) || !is_file($key . '.pub'))) {
    fail("--key: {$key} and {$key}.pub must both exist", 2);
}

$shimPath = match ($shim) {
    'none' => null,
    null => $root . '/shim/target/x86_64-unknown-linux-gnu/release/libraphp.so',
    default => $shim,
};
if ($shimPath !== null && !is_file($shimPath)) {
    fail("no shim at {$shimPath}: run `make shim-portable`, or give --shim=FILE (--shim=none ships none)");
}

$final = rtrim($out, '/') . "/raphp-{$version}";
if (file_exists($final)) {
    fail("{$final} exists already; remove it or choose another --out");
}
// Written beside it and renamed at the end, so a failed run leaves no half-made release behind.
$target = $final . '.partial-' . getmypid();
if (!mkdir($target, 0o755, true)) {
    fail("cannot create {$target}");
}
register_shutdown_function(static function () use ($target): void {
    if (is_dir($target)) {
        exec('rm -rf ' . escapeshellarg($target));
    }
});

// ---- artefacts

$files = [];

$archive = "raphp-{$version}.tar.gz";
run(['git', 'archive', '--format=tar.gz', "--prefix=raphp-{$version}/", '-o', "{$target}/{$archive}", $commit], $root);
$files[] = $archive;
say("source      {$archive} (commit {$commit})");

if ($shimPath !== null) {
    $name = "libraphp-{$version}-x86_64-linux-gnu.so";
    if (!copy($shimPath, "{$target}/{$name}")) {
        fail("cannot copy {$shimPath}");
    }
    $files[] = $name;
    $floor = dirname($shimPath) . '/glibc-floor.txt';
    say("shim        {$name}" . (is_file($floor) ? ' (needs ' . trim((string) file_get_contents($floor)) . ')' : ''));
}

foreach ($apps as $app) {
    $name = basename(rtrim($app, '/'));
    $work = "{$target}/.build-{$name}";
    mkdir($work);
    say("building    {$app} ...");
    run(['bash', $root . '/build/raphp-build.sh', "--app={$app}", '--layout=single', "--out={$work}"], $root);
    $found = glob($work . '/*');
    $built = array_values(array_filter($found === false ? [] : $found, static fn(string $file): bool => is_file($file)));
    if (count($built) !== 1) {
        fail("{$app}: expected one file in {$work}, found " . count($built));
    }
    $shipped = "{$name}-{$version}-x86_64-linux";
    rename($built[0], "{$target}/{$shipped}");
    run(['rm', '-rf', $work]);
    $files[] = $shipped;
    say("application {$shipped}");
}

// ---- sums and signature

sort($files);
$sums = '';
foreach ($files as $file) {
    $sums .= hash_file('sha256', "{$target}/{$file}") . "  {$file}\n";
}
file_put_contents("{$target}/SHA256SUMS", $sums);
run(['sha256sum', '--check', '--quiet', 'SHA256SUMS'], $target);   // the sums check as users will check them
say('sums        SHA256SUMS (' . count($files) . ' files)');

if ($key !== null) {
    run(['ssh-keygen', '-q', '-Y', 'sign', '-f', $key, '-n', SIGNING_NAMESPACE, "{$target}/SHA256SUMS"]);
    // verified at once, the way docs/RELEASING.md tells users to
    $public = explode(' ', trim((string) file_get_contents($key . '.pub')));
    if (count($public) < 2) {
        fail("{$key}.pub is not an SSH public key line (type, key, comment)");
    }
    $signers = tempnam(sys_get_temp_dir(), 'raphp-signers');
    file_put_contents($signers, 'release@raphp namespaces="' . SIGNING_NAMESPACE . '" ' . $public[0] . ' ' . $public[1] . "\n");
    try {
        run(['ssh-keygen', '-Y', 'verify', '-f', $signers, '-I', 'release@raphp', '-n', SIGNING_NAMESPACE, '-s', "{$target}/SHA256SUMS.sig"], stdin: $sums);
    } finally {
        unlink($signers);
    }
    say('signature   SHA256SUMS.sig (verified)');
} else {
    say('signature   none (no --key): the sums are unsigned');
}

if (!rename($target, $final)) {
    fail("cannot rename {$target} to {$final}");
}

say('');
say("Ready in {$final}. Nothing was tagged, pushed or uploaded. Next (docs/RELEASING.md):");
say("  git tag -s v{$version} -m \"Raphp {$version}\" {$commit}");
say("  git push origin v{$version}");
say("  then the GitHub release with the files above, and Packagist");
