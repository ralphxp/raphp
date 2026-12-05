<?php

declare(strict_types=1);

namespace Raphp\Tests\Tools;

use PHPUnit\Framework\TestCase;
use Raphp\Tests\Support\ChildProcess;
use Raphp\Tests\Support\ChildResult;
use Raphp\Tests\Support\Command;

/**
 * `tools/release/release.php` (plan P8.6) on a small throwaway git repository: what it writes, that users can check
 * it with the commands of docs/RELEASING.md, and every check that refuses.
 */
final class ReleaseScriptTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../tools/release/release.php';

    private string $dir;

    private string $repo;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/raphp-release-' . bin2hex(random_bytes(6));
        $this->repo = $this->dir . '/repo';
        mkdir($this->repo, 0o700, true);
        $this->git('init', '-q');
        file_put_contents($this->repo . '/README.md', "hello\n");
        file_put_contents($this->repo . '/shim.so', "not really a shim\n");
        $this->changelog("## [Unreleased]\n\n## [0.1.0] - 2026-12-03\n\n### Added\n- Everything.\n");
        $this->git('add', '-A');
        $this->commit();
        $this->sh(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', 'test', '-f', $this->dir . '/key']);
    }

    protected function tearDown(): void
    {
        $this->sh(['rm', '-rf', $this->dir]);
    }

    public function testASignedReleaseChecksWithSha256sumAndSshKeygen(): void
    {
        $result = $this->release('--version=0.1.0', '--key=' . $this->dir . '/key', '--shim=' . $this->repo . '/shim.so');

        self::assertSame(0, $result->exitCode, $result->stderr . $result->stdout);
        $out = $this->dir . '/out/raphp-0.1.0';
        $listed = scandir($out);
        self::assertIsArray($listed);
        $files = array_values(array_diff($listed, ['.', '..']));
        self::assertSame(['SHA256SUMS', 'SHA256SUMS.sig', 'libraphp-0.1.0-x86_64-linux-gnu.so', 'raphp-0.1.0.tar.gz'], $files);
        self::assertSame(
            hash_file('sha256', "{$out}/libraphp-0.1.0-x86_64-linux-gnu.so") . "  libraphp-0.1.0-x86_64-linux-gnu.so\n" . hash_file('sha256', "{$out}/raphp-0.1.0.tar.gz") . "  raphp-0.1.0.tar.gz\n",
            file_get_contents("{$out}/SHA256SUMS"),
        );
        self::assertStringContainsString('raphp-0.1.0/README.md', $this->sh(['tar', 'tzf', "{$out}/raphp-0.1.0.tar.gz"])[1]);
        self::assertStringContainsString('Nothing was tagged, pushed or uploaded', $result->stdout);
        self::assertSame('', $this->sh(['git', '-C', $this->repo, 'tag'])[1], 'the script never tags');

        // the users' checks, as docs/RELEASING.md gives them
        self::assertSame(0, $this->sh(['sha256sum', '--check', 'SHA256SUMS'], $out)[0]);
        $public = explode(' ', trim((string) file_get_contents($this->dir . '/key.pub')));
        file_put_contents($this->dir . '/allowed_signers', "release@raphp namespaces=\"raphp-release\" {$public[0]} {$public[1]}\n");
        $verify = ['ssh-keygen', '-Y', 'verify', '-f', $this->dir . '/allowed_signers', '-I', 'release@raphp', '-n', 'raphp-release', '-s', "{$out}/SHA256SUMS.sig"];
        self::assertSame(0, $this->sh($verify, null, (string) file_get_contents("{$out}/SHA256SUMS"))[0]);

        // a changed file fails the sums; changed sums fail the signature
        file_put_contents("{$out}/libraphp-0.1.0-x86_64-linux-gnu.so", 'x', FILE_APPEND);
        self::assertNotSame(0, $this->sh(['sha256sum', '--check', 'SHA256SUMS'], $out)[0]);
        self::assertNotSame(0, $this->sh($verify, null, (string) file_get_contents("{$out}/SHA256SUMS") . "0  extra\n")[0]);
    }

    public function testWithoutAKeyTheSumsAreUnsigned(): void
    {
        $result = $this->release('--version=0.1.0', '--shim=none');

        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertFileExists($this->dir . '/out/raphp-0.1.0/SHA256SUMS');
        self::assertFileDoesNotExist($this->dir . '/out/raphp-0.1.0/SHA256SUMS.sig');
        self::assertStringContainsString('signature   none', $result->stdout);
    }

    public function testAVersionMustBeSemantic(): void
    {
        foreach (['v0.1.0', '0.1', '01.0.0', '0.1.0-', '0.1.0+build'] as $version) {
            $result = $this->release('--version=' . $version, '--shim=none');
            self::assertSame(2, $result->exitCode, $version);
            self::assertStringContainsString('not a semantic version', $result->stderr, $version);
        }
        $this->changelog("## [Unreleased]\n\n## [1.0.0-rc.1] - 2026-12-03\n");
        $this->commit();
        self::assertSame(0, $this->release('--version=1.0.0-rc.1', '--shim=none')->exitCode);
    }

    public function testTheChangelogMustHaveTheReleaseUnderUnreleased(): void
    {
        $this->expectRefusal('no "## [0.2.0] - YYYY-MM-DD" section', '--version=0.2.0');

        $this->changelog("## [0.1.0] - 2026-12-03\n");
        $this->commit();
        $this->expectRefusal('keep an "## [Unreleased]" section above', '--version=0.1.0');

        $this->changelog("## [0.1.0] - 2026-12-03\n\n## [Unreleased]\n");
        $this->commit();
        $this->expectRefusal('keep an "## [Unreleased]" section above', '--version=0.1.0');

        $this->changelog("## [Unreleased]\n\n## [0.1.0] - 2026-13-03\n");
        $this->commit();
        $this->expectRefusal('2026-13-03 is not a date', '--version=0.1.0');
    }

    public function testUncommittedChangesStopItUnlessAllowed(): void
    {
        file_put_contents($this->repo . '/README.md', "changed\n");
        $this->expectRefusal('uncommitted changes', '--version=0.1.0');

        $result = $this->release('--version=0.1.0', '--shim=none', '--allow-dirty');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertStringContainsString('the source archive is the last commit', $result->stdout);
        self::assertStringContainsString("hello\n", str_replace("\r\n", "\n", $this->sh(['tar', 'xzf', $this->dir . '/out/raphp-0.1.0/raphp-0.1.0.tar.gz', '-O', 'raphp-0.1.0/README.md'])[1])); // Windows git: autocrlf
    }

    public function testAnExistingTagOrOutputStopsIt(): void
    {
        $this->git('tag', 'v0.1.0');
        $this->expectRefusal('the tag v0.1.0 exists already', '--version=0.1.0');
        $this->git('tag', '-d', 'v0.1.0');

        mkdir($this->dir . '/out/raphp-0.1.0', 0o700, true);
        $this->expectRefusal('exists already', '--version=0.1.0');
    }

    public function testAMissingShimOrKeyIsRefused(): void
    {
        $this->expectRefusal('no shim at /nowhere/libraphp.so', '--version=0.1.0', '--shim=/nowhere/libraphp.so');
        self::assertSame(2, $this->release('--version=0.1.0', '--shim=none', '--key=' . $this->dir . '/missing')->exitCode);
    }

    public function testAFailedRunLeavesNothingBehind(): void
    {
        $result = $this->release('--version=0.1.0', '--shim=none', '--app=no-such-app');

        self::assertSame(1, $result->exitCode);
        self::assertSame(['.', '..'], scandir($this->dir . '/out'));
    }

    private function expectRefusal(string $message, string ...$arguments): void
    {
        $chosen = array_filter($arguments, static fn(string $argument): bool => str_starts_with($argument, '--shim='));
        $result = $this->release(...[...$arguments, ...($chosen === [] ? ['--shim=none'] : [])]);
        self::assertSame(1, $result->exitCode, $result->stdout);
        self::assertStringContainsString($message, $result->stderr);
    }

    private function release(string ...$arguments): ChildResult
    {
        return (new ChildProcess())->run(self::SCRIPT, ['--root=' . $this->repo, '--out=' . $this->dir . '/out', ...array_values($arguments)], timeout: 60.0);
    }

    private function changelog(string $body): void
    {
        file_put_contents($this->repo . '/CHANGELOG.md', "# Changelog\n\n" . $body);
    }

    private function commit(): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-q', '-m', 'test');
    }

    private function git(string ...$arguments): void
    {
        [$code, , $err] = $this->sh(['git', '-C', $this->repo, ...array_values($arguments)]);
        self::assertSame(0, $code, $err);
    }

    /**
     * @param list<string> $command
     *
     * @return array{int, string, string}
     */
    private function sh(array $command, ?string $cwd = null, string $stdin = ''): array
    {
        return Command::run($command, $cwd, $stdin);
    }
}
