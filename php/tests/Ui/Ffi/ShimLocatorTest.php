<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Ffi;

use PHPUnit\Framework\TestCase;
use Raphp\Core\Logging\Logger;
use Raphp\Core\Logging\MemoryHandler;
use Raphp\Runtime\Libc\LibcException;
use Raphp\Runtime\Libc\MemoryFile;
use Raphp\Tests\Support\ShimFixture;
use Raphp\Ui\Ffi\Loader;
use Raphp\Ui\Ffi\ShimLoadException;
use Raphp\Ui\Ffi\ShimLocator;

/**
 * Finding the shim of a packed application (plan P6.5): embedded and loaded from memory, or next to the package
 * only when it is the same shim, with the real release shim.
 */
final class ShimLocatorTest extends TestCase
{
    private const string RELEASE = __DIR__ . '/../../../../shim/target/release/libraphp.so';

    private string $package = '';

    private string $beside = '';

    private MemoryHandler $logs;

    protected function setUp(): void
    {
        if (!is_file(self::RELEASE)) {
            self::markTestSkipped('the release shim does not exist: run make shim');
        }
        $root = sys_get_temp_dir() . '/raphp-locator-' . bin2hex(random_bytes(4));
        $this->package = "{$root}/package";
        $this->beside = "{$root}/beside";
        mkdir("{$this->package}/shim/lib", 0o755, true);
        mkdir($this->beside);
        $this->logs = new MemoryHandler();
    }

    protected function tearDown(): void
    {
        if ($this->package !== '') {
            exec('rm -rf ' . escapeshellarg(dirname($this->package)));
        }
    }

    public function testAnEmbeddedShimIsLoadedFromMemoryAndWorks(): void
    {
        $this->embed();
        $locator = $this->locator();

        $library = $locator->load($this->package, $this->beside, ShimFixture::HEADER);
        $shim = $library->start();
        try {
            $shim->send([['op' => 'window.create', 'id' => 1, 'width' => 10, 'height' => 10]]);
            $shim->advance(0);
            $widgets = $shim->diagnostics()['windows'] ?? null;
        } finally {
            $shim->close();
        }

        self::assertSame('memory', $locator->source());
        self::assertIsArray($widgets);
        self::assertArrayHasKey('1', $widgets, 'the shim loaded from memory made a window');
        self::assertFileDoesNotExist("{$this->beside}/libraphp.so", 'nothing was written to a disk');
    }

    public function testADamagedEmbeddedShimIsRefused(): void
    {
        $this->embed();
        file_put_contents("{$this->package}/" . ShimLocator::EMBEDDED . '.sha256', str_repeat('0', 64) . "\n");

        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('expected a refusal: does not match its checksum');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('does not match its checksum', $refusal->getMessage());
        }
    }

    public function testAnUnreadableChecksumIsSaidSoNotCalledDamage(): void
    {
        $this->embed();
        file_put_contents("{$this->package}/" . ShimLocator::EMBEDDED . '.sha256', "not a checksum\n");

        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('expected a refusal');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('or its checksum cannot be read', $refusal->getMessage());
        }
    }

    public function testWithoutMemoryFilesTheSameShimNextToThePackageIsUsed(): void
    {
        $this->embed();
        copy(self::RELEASE, "{$this->beside}/libraphp.so");
        $locator = $this->locator(noMemory: true);

        $locator->load($this->package, $this->beside, ShimFixture::HEADER);

        self::assertSame('beside', $locator->source());
        self::assertTrue($this->logs->hasInfoThatContains('cannot be loaded from memory'));
    }

    public function testWithoutMemoryFilesAnotherShimNextToThePackageIsRefused(): void
    {
        $this->embed();
        file_put_contents("{$this->beside}/libraphp.so", 'not the same shim');

        try {
            $this->locator(noMemory: true)->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('expected a refusal: is not the shim this package was built with');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('is not the shim this package was built with', $refusal->getMessage());
        }
    }

    public function testWithNothingEmbeddedTheShimNextToThePackageIsUsedAsItIs(): void
    {
        copy(self::RELEASE, "{$this->beside}/libraphp.so");
        $locator = $this->locator();

        $locator->load($this->package, $this->beside, ShimFixture::HEADER);

        self::assertSame('beside', $locator->source());
    }

    public function testWithNoShimAnywhereTheErrorSaysWhereItLooked(): void
    {
        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('expected a refusal: the package carries none');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('the package carries none', $refusal->getMessage());
        }
    }

    public function testABundleChecksTheShimBesideItAgainstItsChecksum(): void
    {
        // P8.4: a bundle carries the checksum only; the shim next to it must be the one it was built with.
        file_put_contents("{$this->package}/" . ShimLocator::EMBEDDED . '.sha256', hash_file('sha256', self::RELEASE) . "\n");
        copy(self::RELEASE, "{$this->beside}/libraphp.so");
        $locator = $this->locator();
        $locator->load($this->package, $this->beside, ShimFixture::HEADER);
        self::assertSame('beside', $locator->source());

        file_put_contents("{$this->beside}/libraphp.so", 'another library');
        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('a different shim next to a bundle was loaded');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('is not the shim this package was built with', $refusal->getMessage());
        }
    }

    public function testAShimInAFolderOthersCanWriteToIsRefused(): void
    {
        copy(self::RELEASE, "{$this->beside}/libraphp.so");
        chmod($this->beside, 0o777);
        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('a shim in a folder anyone can write to was loaded');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('can be changed by other users', $refusal->getMessage());
        }

        chmod($this->beside, 0o755);
        chmod("{$this->beside}/libraphp.so", 0o666);
        try {
            $this->locator()->load($this->package, $this->beside, ShimFixture::HEADER);
            self::fail('a shim anyone can write to was loaded');
        } catch (ShimLoadException $refusal) {
            self::assertStringContainsString('(the shim) can be changed by other users', $refusal->getMessage());
        }
    }

    private function embed(): void
    {
        $target = "{$this->package}/" . ShimLocator::EMBEDDED;
        copy(self::RELEASE, $target);
        file_put_contents("{$target}.sha256", hash_file('sha256', $target) . "\n");
    }

    private function locator(bool $noMemory = false): ShimLocator
    {
        $logger = new Logger('test', [$this->logs]);
        $memory = $noMemory ? static function (): MemoryFile {
            throw new LibcException('no memory files here (a test)');
        } : null;

        return new ShimLocator(new Loader($logger), $logger, $memory);
    }
}
