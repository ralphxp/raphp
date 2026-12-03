<?php

declare(strict_types=1);

namespace Raphp\Examples\DocsSite;

use Raphp\Filesystem\Filesystem;
use Raphp\Supervisor\Supervisor;
use RuntimeException;

/**
 * Writes the whole site into a folder, as static files any web server (or a browser, from the disk) can show: every
 * page from the worker, the search index, the assets, and an `index.html` that sends you to the first page.
 */
final readonly class Exporter
{
    /** @param array<string, array{body: string, type: string}> $assets */
    public function __construct(private Supervisor $supervisor, private Filesystem $files, private array $assets) {}

    /**
     * @return int how many pages were written
     *
     * @throws RuntimeException when a folder cannot be made
     */
    public function export(string $folder): int
    {
        /** @var list<string> $addresses */
        $addresses = $this->supervisor->call(DocsService::WORKER, 'docs.addresses');
        foreach ($addresses as $address) {
            $page = $this->supervisor->call(DocsService::WORKER, 'docs.page', ['address' => $address]);
            $this->write($folder, $address, is_string($page) ? $page : '');
        }
        $index = $this->supervisor->call(DocsService::WORKER, 'docs.index');
        $this->write($folder, 'search-index.js', Site::indexScript($index));
        foreach ($this->assets as $name => $asset) {
            $this->write($folder, "assets/{$name}", $asset['body']);
        }
        $home = $addresses[0] ?? '';
        $this->write($folder, 'index.html', "<!doctype html>\n<meta charset=\"utf-8\">\n<meta http-equiv=\"refresh\" content=\"0; url={$home}\">\n<title>Raphp</title>\n<a href=\"{$home}\">Raphp documentation</a>\n");

        return count($addresses);
    }

    private function write(string $folder, string $path, string $contents): void
    {
        $directory = dirname("{$folder}/{$path}");
        if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new RuntimeException("{$directory} cannot be made");
        }
        $this->files->write("{$folder}/{$path}", $contents);
    }
}
