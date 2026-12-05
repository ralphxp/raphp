<?php

declare(strict_types=1);

namespace Raphp\Tests\Core\App;

use PHPUnit\Framework\TestCase;
use Raphp\Core\App\DotEnv;
use Raphp\Core\Config\InvalidConfigException;

/** The strict `.env` reader (D99, P11.1). */
final class DotEnvTest extends TestCase
{
    public function testWhatAFileMayHold(): void
    {
        $file = <<<'ENV'
            # a comment
            APP_NAME=shop

            APP_URL = http://127.0.0.1:8080   # after a space, a comment
            HASH=abc#def
            EMPTY=
            SINGLE='$HOME is not expanded \n stays # too'
            DOUBLE="line\nnext \"quoted\" back\\slash \$ \x"   # comment
            _UNDER_9=1
            SPACES=two words
            ENV;

        self::assertSame([
            'APP_NAME' => 'shop',
            'APP_URL' => 'http://127.0.0.1:8080',
            'HASH' => 'abc#def',
            'EMPTY' => '',
            'SINGLE' => '$HOME is not expanded \n stays # too',
            'DOUBLE' => "line\nnext \"quoted\" back\\slash \\\$ \\x",
            '_UNDER_9' => '1',
            'SPACES' => 'two words',
        ], DotEnv::parse($file));
    }

    public function testLineEndsOfEverySystemAndAByteOrderMark(): void
    {
        self::assertSame(['A' => '1', 'B' => '2', 'C' => '3'], DotEnv::parse("\u{FEFF}A=1\r\nB=2\rC=3\n"));
    }

    public function testEveryProblemIsListedWithItsLineAndNeverAValue(): void
    {
        $file = "OK=1\nexport SECRET=hunter2\n9KEY=x\nNOEQUALS\nQUOTE=\"open\nAFTER='x' y\nOK=again\nTAB=\"a\tb\"";
        try {
            DotEnv::parse($file, 'app/.env');
            self::fail('a broken file was read');
        } catch (InvalidConfigException $error) {
            self::assertSame([
                'line 2: `export` is not part of a .env file; write KEY=value',
                'line 3: not KEY=value (a key is a letter or _, then letters, digits and _)',
                'line 4: not KEY=value (a key is a letter or _, then letters, digits and _)',
                'line 5: the value of QUOTE is not understood (an unclosed quote, or something after the closing one)',
                'line 6: the value of AFTER is not understood (an unclosed quote, or something after the closing one)',
                'line 7: OK is given twice',
            ], $error->problems());
            self::assertStringContainsString('app/.env', $error->getMessage());
            self::assertStringNotContainsString('hunter2', $error->getMessage(), 'a value may be a secret');
        }
    }

    public function testAnAbsentFileIsNoValuesAndAPresentOneIsRead(): void
    {
        $dir = sys_get_temp_dir() . '/raphp-dotenv-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            self::assertSame([], DotEnv::load("{$dir}/.env"));
            file_put_contents("{$dir}/.env", "KEY='value'\n");
            self::assertSame(['KEY' => 'value'], DotEnv::load("{$dir}/.env"));
        } finally {
            @unlink("{$dir}/.env");
            rmdir($dir);
        }
    }
}
