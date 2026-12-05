<?php

declare(strict_types=1);

namespace Raphp\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The build check of plan P10.11: Raphp's own code names no third-party namespace but the PSR interfaces and Revolt's
 * event loop (D93; Amp's bridge went in P10.12). The check reads every `use` and every fully qualified name in php/src.
 */
final class DependencyBoundaryTest extends TestCase
{
    /** The namespaces Raphp's code may name besides its own (FFI is PHP's extension). */
    private const array ALLOWED = ['Raphp', 'Psr', 'Revolt', 'FFI'];

    public function testRaphpNamesNoOtherPackage(): void
    {
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            ++$count;
            foreach (self::outsideNames((string) file_get_contents($file->getPathname())) as $name) {
                $found[] = substr($file->getPathname(), strlen(dirname(__DIR__, 2)) + 1) . ': ' . $name;
            }
        }

        self::assertGreaterThan(300, $count, 'the scan found the sources');
        self::assertSame([], $found);
    }

    public function testTheScanSeesImportsAndFullyQualifiedNames(): void
    {
        $code = <<<'PHP'
            <?php
            namespace Raphp\Example;
            use Monolog\Logger;
            use function GuzzleHttp\json_encode;
            use Psr\Log\LoggerInterface, Symfony\Component\Process;
            use Amp\{Future, Cancellation};
            use Closure;
            use Kelunik\{Retry, Other\Thing};
            use Internal\Thing;
            final class A { use SomeTrait; public function f(): void { $x = new \League\Uri\Uri(); $c = function () use ($x) {}; $y = new Internal\Other(); $z = \strlen('a'); $r = new \Revolt\EventLoop(); } }
            PHP;

        self::assertSame(['Monolog\Logger', 'GuzzleHttp\json_encode', 'Symfony\Component\Process', 'Amp\Future', 'Amp\Cancellation', 'Kelunik\Retry', 'Kelunik\Other\Thing', 'Internal\Thing', 'League\Uri\Uri'], self::outsideNames($code));
    }

    /**
     * The names from outside Raphp that `$code` imports or writes fully qualified. A single-segment name (`use Closure;`,
     * `\strlen()`) is PHP's own; a name relative to the file's namespace is Raphp's. An import is always fully qualified.
     *
     * @return list<string>
     */
    private static function outsideNames(string $code): array
    {
        $tokens = array_values(array_filter(\PhpToken::tokenize($code), static fn(\PhpToken $t): bool => !$t->isIgnorable()));
        $names = [];
        $depth = 0;
        $importing = false;
        $group = null; // the prefix of a group import, `use Vendor\{A, B\C}`
        foreach ($tokens as $i => $token) {
            if ($token->text === '{') {
                ++$depth;
            } elseif ($token->text === '}') {
                --$depth;
                $group = null;
            }
            if ($token->is(T_USE) && $depth === 0) {
                $importing = true;

                continue;
            }
            if ($importing && $token->text === ';') {
                $importing = false;
            }
            $name = null;
            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $name = substr($token->text, 1);
            } elseif ($importing && $token->is([T_NAME_QUALIFIED, T_STRING]) && isset($tokens[$i + 1]) && $tokens[$i + 1]->is(T_NS_SEPARATOR)) {
                $group = $token->text;
            } elseif ($importing && $token->is([T_NAME_QUALIFIED, T_STRING]) && !in_array($token->text, ['function', 'const'], true)) {
                $name = $group === null ? $token->text : $group . '\\' . $token->text;
            }
            if ($name !== null && str_contains($name, '\\') && !in_array(explode('\\', $name)[0], self::ALLOWED, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }
}
