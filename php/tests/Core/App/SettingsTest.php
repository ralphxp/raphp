<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Raphp\Core\App\Settings;
use Raphp\Core\Config\InvalidConfigException;

/** An application's settings from `config/*.php` (D99, P11.1). */
final class SettingsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/raphp-settings-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $files = glob("{$this->dir}/*");
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function write(string $name, string $php): void
    {
        file_put_contents("{$this->dir}/{$name}", "<?php\n" . $php);
    }

    public function testFilesAreReadByDottedKeysAndTheRealEnvironmentWinsOverDotEnv(): void
    {
        $this->write('app.php', "return ['name' => \$env('APP_NAME', 'default'), 'debug' => \$env('APP_DEBUG', false), 'url' => \$env('APP_URL', 'http://x'), 'nested' => ['deep' => [1, 2]], 'nothing' => \$env('NONE'), 'null' => \$env('MADE_NULL', 'x'), 'yes' => \$env('YES')];");
        $this->write('mail.php', "return ['from' => 'a@example.invalid'];");

        $settings = Settings::load($this->dir, ['APP_NAME' => 'from-process', 'APP_DEBUG' => 'TRUE'], ['APP_NAME' => 'from-dotenv', 'APP_URL' => 'http://from-dotenv', 'MADE_NULL' => 'null', 'YES' => 'False']);

        self::assertSame('from-process', $settings->get('app.name'), 'the real environment wins');
        self::assertTrue($settings->get('app.debug'), 'true, false and null are those values');
        self::assertSame('http://from-dotenv', $settings->get('app.url'));
        self::assertSame([1, 2], $settings->get('app.nested.deep'));
        self::assertSame(2, $settings->get('app.nested.deep.1'));
        self::assertNull($settings->get('app.nothing'));
        self::assertNull($settings->get('app.null', 'kept'));
        self::assertFalse($settings->get('app.yes'));
        self::assertSame('a@example.invalid', $settings->get('mail.from'));
        self::assertSame('fallback', $settings->get('app.missing', 'fallback'));
        self::assertSame('fallback', $settings->get('app.name.deeper', 'fallback'), 'a string has no keys');
        self::assertSame('fallback', $settings->get('other.thing', 'fallback'));
        self::assertTrue($settings->has('app.nothing'), 'a null setting is still there');
        self::assertFalse($settings->has('app.missing'));
        self::assertSame(['app', 'mail'], array_keys($settings->all()));
    }

    public function testAFileSeesOnlyEnvInItsScope(): void
    {
        $this->write('scope.php', "return ['vars' => array_keys(get_defined_vars())];");

        self::assertSame(['__file', 'env'], Settings::load($this->dir)->get('scope.vars'));
    }

    public function testAnAbsentFolderIsNoSettings(): void
    {
        self::assertSame([], Settings::load("{$this->dir}/none")->all());
    }

    public function testFilesThatAreNotSettingsAreRefusedTogether(): void
    {
        $this->write('good.php', "return [];");
        $this->write('bad.php', "return 'text';");
        $this->write('Upper.php', "return [];");
        try {
            Settings::load($this->dir);
            self::fail('accepted');
        } catch (InvalidConfigException $error) {
            self::assertSame(['Upper.php: a settings file is named in lower case (letters, digits, - and _)', 'bad.php returns string, not an array'], $error->problems());
        }
    }
}
