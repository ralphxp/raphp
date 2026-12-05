<?php

declare(strict_types=1);

namespace Raphp\Tests\Http;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Raphp\Http\Form;
use Raphp\Http\FormReader;
use Raphp\Http\Server\HttpErrorException;
use Raphp\Http\Server\Request;
use Raphp\Http\Uri;
use Raphp\Stream\ReadableIterableStream;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\TestClient;

/**
 * Reading forms (plan P9.3): urlencoded and multipart bodies, files written to disk as they arrive, what browsers
 * really send (an empty file input, a whole path as file name), every refusal with its status, no file left behind,
 * and an upload never held in memory.
 */
final class FormReaderTest extends AsyncTestCase
{
    private string $uploads;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uploads = sys_get_temp_dir() . '/raphp-form-test-' . bin2hex(random_bytes(4));
        mkdir($this->uploads);
        $this->uploads = (string) realpath($this->uploads); // the temporary folder is reached through a link on macOS
    }

    protected function tearDown(): void
    {
        $left = glob("{$this->uploads}/*");
        foreach ($left === false ? [] : $left as $file) {
            unlink($file);
        }
        rmdir($this->uploads);
        parent::tearDown();
    }

    public function testAnUrlEncodedForm(): void
    {
        $form = $this->reader()->read($this->request('application/x-www-form-urlencoded; charset=UTF-8', 'title=Hello+world&tags=a&tags=b%26c&flag&&empty=&price=%E2%82%AC5'));

        self::assertSame('Hello world', $form->value('title'));
        self::assertSame(['a', 'b&c'], $form->values('tags'));
        self::assertSame('', $form->value('flag'), 'a name without = is a field with an empty value');
        self::assertSame('', $form->value('empty'));
        self::assertSame('€5', $form->value('price'));
        self::assertNull($form->value('missing'));
        self::assertSame([], $form->values('missing'));
        self::assertTrue($form->has('flag'));
        self::assertFalse($form->has('missing'));
        self::assertSame(['title', 'tags', 'flag', 'empty', 'price'], array_keys($form->fields()));
        self::assertSame([], $this->reader()->read($this->request('application/x-www-form-urlencoded', ''))->fields());
    }

    public function testNamesWithBracketsBecomeNestedArrays(): void
    {
        $form = new Form([
            'name' => ['first', 'last'],
            'tags[]' => ['a', 'b'],
            'address[city]' => ['Lagos'],
            'address[lines][]' => ['1 Marina', 'Floor 2'],
            'matrix[][]' => ['x'],
            'odd[' => ['kept whole'],
            'deep[a][b][c][d][e][f][g][h][i]' => ['too deep: kept whole'],
        ]);

        self::assertSame([
            'name' => 'last',
            'tags' => ['a', 'b'],
            'address' => ['city' => 'Lagos', 'lines' => ['1 Marina', 'Floor 2']],
            'matrix' => [['x']],
            'odd[' => 'kept whole',
            'deep[a][b][c][d][e][f][g][h][i]' => 'too deep: kept whole',
        ], $form->toArray());
    }

    public function testAMultipartFormWithFiles(): void
    {
        $body = $this->multipart([
            ['name="title"', 'Holiday'],
            ['name="photo"; filename="beach.jpg"', "\xFF\xD8 binary \r\n-- with CRLF and dashes", 'image/jpeg'],
            ['name="photo"; filename="C:\\Users\\ada\\sea.png"', 'png bytes', 'image/png'],
            ['name="notes"; filename=""', '', 'application/octet-stream'],
            ['name="quoted %22name%22"', 'escaped'],
            ['name="doc"; filename="fallback.txt"; filename*=UTF-8\'\'r%C3%A9sum%C3%A9.txt', 'cv'],
            ['name="tags[]"', 'a'],
            ['name="tags[]"', 'b'],
            ['name="none"; filename="empty.txt"', ''],
        ]);

        $form = $this->reader()->read($this->request('multipart/form-data; boundary="XyZ"', $body));

        self::assertSame('Holiday', $form->value('title'));
        self::assertSame('escaped', $form->value('quoted "name"'));
        self::assertSame(['title' => 'Holiday', 'quoted "name"' => 'escaped', 'tags' => ['a', 'b']], $form->toArray());

        $photos = $form->files('photo');
        self::assertCount(2, $photos);
        self::assertSame(['photo', 'beach.jpg', 'image/jpeg', strlen("\xFF\xD8 binary \r\n-- with CRLF and dashes")], [$photos[0]->field(), $photos[0]->clientName(), $photos[0]->clientType(), $photos[0]->size()]);
        self::assertSame("\xFF\xD8 binary \r\n-- with CRLF and dashes", file_get_contents($photos[0]->path()));
        self::assertSame('sea.png', $photos[1]->clientName(), 'only the name, never the folder');
        self::assertSame(realpath($this->uploads), realpath(dirname($photos[1]->path())), 'in the uploads folder');
        $doc = $form->file('doc');
        self::assertNotNull($doc);
        self::assertSame('résumé.txt', $doc->clientName(), 'filename* wins');
        self::assertSame('application/octet-stream', $doc->clientType(), 'no type sent');
        self::assertNull($form->file('notes'), 'a file input left empty is no file');
        self::assertFalse($form->has('notes'));
        $none = $form->file('none');
        self::assertNotNull($none, 'an empty file that has a name is a file');
        self::assertSame([0, 0], [$none->size(), filesize($none->path())]);
    }

    public function testTheSameFormArrivingOneByteAtATime(): void
    {
        $body = $this->multipart([
            ['name="a"', 'first'],
            ['name="f"; filename="x.bin"', str_repeat("\r\n--Xy", 50) . 'end'],
            ['name="b"', ''],
        ]);

        $form = $this->reader()->read($this->request('multipart/form-data; boundary=XyZ', str_split($body)));

        self::assertSame(['a' => ['first'], 'b' => ['']], $form->fields());
        self::assertSame(str_repeat("\r\n--Xy", 50) . 'end', file_get_contents((string) $form->file('f')?->path()));
    }

    public function testATemporaryFileIsDeletedWithItsFormUnlessMoved(): void
    {
        $form = $this->reader()->read($this->request('multipart/form-data; boundary=XyZ', $this->multipart([
            ['name="a"; filename="a.txt"', 'kept'],
            ['name="b"; filename="b.txt"', 'dropped'],
        ])));
        $kept = "{$this->uploads}/kept.txt";
        $form->file('a')?->moveTo($kept);
        $dropped = (string) $form->file('b')?->path();
        self::assertFileExists($dropped);

        unset($form);

        self::assertFileDoesNotExist($dropped);
        self::assertSame('kept', file_get_contents($kept));
    }

    public function testWhatIsNotAFormIsRefusedWith415(): void
    {
        foreach (['application/json', '', 'text/plain', 'multipart/mixed; boundary=a'] as $type) {
            self::assertSame([415, 'not a form: send application/x-www-form-urlencoded or multipart/form-data'], $this->refusal($this->reader(), $type, 'a=b'), $type);
        }
    }

    public function testAMalformedMultipartFormIsRefusedWith400(): void
    {
        $part = "--XyZ\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nvalue\r\n";
        foreach ([
            ['multipart/form-data', $part . "--XyZ--\r\n", 'a multipart form needs a boundary'],
            ['multipart/form-data; boundary=', $part . "--XyZ--\r\n", 'a multipart form needs a boundary'],
            ['multipart/form-data; boundary=XyZ', 'no boundary at all', 'malformed multipart form: no first boundary'],
            ['multipart/form-data; boundary=XyZ', $part . '--XyZ', 'malformed multipart form: it ends without its closing boundary'],
            ['multipart/form-data; boundary=XyZ', $part, 'malformed multipart form: it ends inside a part'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nvalue", 'malformed multipart form: it ends inside a part'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\nContent-Disposition: form-data; name=\"a\"\r\n", 'malformed multipart form: a part has no end to its headers'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\nContent-Disposition: form-data\r\n\r\nv\r\n--XyZ--", 'malformed multipart form: a part has no form-data name'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\nContent-Disposition: attachment; name=\"a\"\r\n\r\nv\r\n--XyZ--", 'malformed multipart form: a part has no form-data name'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\n\r\nv\r\n--XyZ--", 'malformed multipart form: a part has no form-data name'],
            ['multipart/form-data; boundary=XyZ', "--XyZxContent-Disposition: form-data; name=\"a\"\r\n\r\nv\r\n--XyZ--", 'malformed multipart form: no line break after a boundary'],
            ['multipart/form-data; boundary=XyZ', "--XyZ\r\nX-Long: " . str_repeat('h', 9000) . "\r\n\r\nv\r\n--XyZ--", 'malformed multipart form: a part has no end to its headers'],
            ['multipart/form-data; boundary=XyZ', str_repeat('p', 9000) . "\r\n" . $part . '--XyZ--', 'malformed multipart form: no first boundary'],
        ] as [$type, $body, $message]) {
            self::assertSame([400, $message], $this->refusal($this->reader(), $type, $body), $message);
        }

        $preamble = $this->reader()->read($this->request('multipart/form-data; boundary=XyZ', "a short preamble\r\n" . $part . "--XyZ--\r\nepilogue"));
        self::assertSame('value', $preamble->value('a'), 'a short preamble and an epilogue are allowed');
        $padded = $this->reader()->read($this->request('multipart/form-data; boundary=XyZ', "--XyZ \t\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\nv\r\n--XyZ--"));
        self::assertSame('v', $padded->value('a'), 'spaces after a boundary are allowed');
    }

    public function testEveryLimitIsRefusedWith413AndLeavesNoFileBehind(): void
    {
        $file = static fn(string $name, int $bytes): array => ["name=\"{$name}\"; filename=\"{$name}.bin\"", str_repeat('x', $bytes)];
        foreach ([
            [new FormReader(maxTextBytes: 10), 'application/x-www-form-urlencoded', 'a=12345678', null],
            [new FormReader(maxTextBytes: 10), 'application/x-www-form-urlencoded', 'a=123456789', 'the form is over 10 bytes'],
            [new FormReader(maxFields: 2), 'application/x-www-form-urlencoded', 'a=1&b=2&&', null],
            [new FormReader(maxFields: 2), 'application/x-www-form-urlencoded', 'a=1&b=2&c', 'the form has more than 2 fields'],
            [$this->reader(maxBytes: 300), 'multipart', [$file('f', 100)], null],
            [$this->reader(maxBytes: 300), 'multipart', [$file('f', 300)], 'the form is over 300 bytes'],
            [$this->reader(maxFileBytes: 100), 'multipart', [$file('f', 100), $file('g', 100)], null],
            [$this->reader(maxFileBytes: 100), 'multipart', [$file('f', 100), $file('g', 101)], 'the file "g.bin" is over 100 bytes'],
            [$this->reader(maxFiles: 1), 'multipart', [$file('f', 1), ['name="g"; filename=""', '']], null],
            [$this->reader(maxFiles: 1), 'multipart', [$file('f', 1), $file('g', 1)], 'the form has more than 1 files'],
            [$this->reader(maxFiles: 0), 'multipart', [$file('f', 1)], 'the form has more than 0 files'],
            [$this->reader(maxFields: 2), 'multipart', [['name="a"', '1'], $file('f', 1)], null],
            [$this->reader(maxFields: 2), 'multipart', [['name="a"', '1'], $file('f', 1), ['name="b"', '2']], 'the form has more than 2 fields'],
            [$this->reader(maxTextBytes: 10), 'multipart', [['name="ab"', '12345678'], $file('f', 50)], null],
            [$this->reader(maxTextBytes: 10), 'multipart', [['name="ab"', '1234'], ['name="cd"', '12345']], "the form's text is over 10 bytes"],
        ] as $i => [$reader, $type, $body, $message]) {
            if ($type === 'multipart') {
                [$type, $body] = ['multipart/form-data; boundary=XyZ', $this->multipart($body)];
            }
            if ($message === null) {
                $form = $reader->read($this->request($type, $body));
                self::assertInstanceOf(Form::class, $form, "#{$i} is within the limits");
                unset($form);
            } else {
                self::assertSame([413, $message], $this->refusal($reader, $type, $body), "#{$i}");
            }
            self::assertSame([], glob("{$this->uploads}/*"), "#{$i} left a file behind");
        }
    }

    public function testAFolderThatCannotBeWrittenAndLimitsBelowOneAreRefused(): void
    {
        foreach ([
            static fn() => new FormReader(maxBytes: 0),
            static fn() => new FormReader(maxTextBytes: 0),
            static fn() => new FormReader(maxFields: 0),
            static fn() => new FormReader(maxFileBytes: 0),
            static fn() => new FormReader(maxFiles: -1),
            fn() => new FormReader(uploadDirectory: "{$this->uploads}/missing"),
        ] as $i => $make) {
            try {
                $make();
                self::fail("accepted #{$i}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('FormReader: ', $error->getMessage());
            }
        }
    }

    #[Group('slow')]
    public function testAnUploadIsNeverHeldInMemory(): void
    {
        $chunk = str_repeat('u', 65_536);
        $stream = static function (int $chunks) use ($chunk): \Generator {
            yield "--XyZ\r\nContent-Disposition: form-data; name=\"f\"; filename=\"big.bin\"\r\n\r\n";
            for ($i = 0; $i < $chunks; ++$i) {
                yield $chunk;
            }
            yield "\r\n--XyZ--\r\n";
        };
        $reader = $this->reader(maxBytes: 64 * 1024 * 1024, maxFileBytes: 40 * 1024 * 1024);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $form = $reader->read($this->request('multipart/form-data; boundary=XyZ', $stream(512))); // 32 MiB
        $peak = memory_get_peak_usage() - $before;
        self::assertSame(32 * 1024 * 1024, $form->file('f')?->size());
        self::assertLessThan(2 * 1024 * 1024, $peak, '32 MiB written to disk, not held');
        unset($form);

        // the refusal's own classes, loaded once first: without opcache (CI) loading them took 0.8 MB inside the
        // measurement (F119)
        $this->refusal($this->reader(maxFileBytes: 1), 'multipart/form-data; boundary=XyZ', $stream(1));
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $sent = 0;
        $counting = (static function () use ($stream, &$sent): \Generator {
            foreach ($stream(1024) as $piece) { // 64 MiB offered
                $sent += strlen($piece);
                yield $piece;
            }
        })();
        self::assertSame(413, $this->refusal($reader, 'multipart/form-data; boundary=XyZ', $counting)[0]);
        self::assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertLessThan(41 * 1024 * 1024, $sent, 'refused as soon as it passed 40 MiB, not after reading it all');
        self::assertSame([], glob("{$this->uploads}/*"));
    }

    private function reader(int $maxBytes = 16 * 1024 * 1024, int $maxTextBytes = 1024 * 1024, int $maxFields = 1000, int $maxFiles = 10, int $maxFileBytes = 8 * 1024 * 1024): FormReader
    {
        return new FormReader($maxBytes, $maxTextBytes, $maxFields, $maxFiles, $maxFileBytes, $this->uploads);
    }

    /** @param list<array{0: string, 1: string, 2?: string}> $parts content-disposition parameters, content, type */
    private function multipart(array $parts): string
    {
        $body = '';
        foreach ($parts as $part) {
            $body .= "--XyZ\r\nContent-Disposition: form-data; {$part[0]}\r\n" . (isset($part[2]) ? "Content-Type: {$part[2]}\r\n" : '') . "\r\n{$part[1]}\r\n";
        }

        return $body . "--XyZ--\r\n";
    }

    /**
     * @param string|iterable<string> $body
     *
     * @return array{int, string|null}
     */
    private function refusal(FormReader $reader, string $type, string|iterable $body): array
    {
        try {
            $reader->read($this->request($type, $body));
        } catch (HttpErrorException $error) {
            return [$error->getStatus(), $error->getReason()];
        }

        return [200, null];
    }

    /** @param string|iterable<string> $body a string, or pieces that arrive one by one */
    private function request(string $type, string|iterable $body): Request
    {
        $headers = $type === '' ? [] : ['content-type' => $type];

        return new Request(TestClient::make(), 'POST', Uri::parse('http://example.org/form'), $headers, is_string($body) ? $body : new ReadableIterableStream($body));
    }
}
