<?php

declare(strict_types=1);

namespace Raphp\Examples\HttpServer;

use Raphp\Http\HttpStatus;
use Raphp\Http\Router;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;

/**
 * The files of `public/`, read once when the program starts (they are few and small, and inside the binary when it is
 * packed), then answered from memory: no file is read while a request waits. An ETag lets a browser ask again cheaply.
 */
final readonly class StaticFiles
{
    private const array TYPES = [
        'html' => 'text/html; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'svg' => 'image/svg+xml',
        'txt' => 'text/plain; charset=utf-8',
    ];

    /** @param array<string, array{body: string, type: string, etag: string}> $files by name */
    private function __construct(private array $files) {}

    /** Reads every file directly in `$folder` whose type is known. Called before the server starts. */
    public static function load(string $folder): self
    {
        $files = [];
        $names = scandir($folder);
        foreach ($names === false ? [] : $names as $name) {
            $type = self::TYPES[pathinfo($name, PATHINFO_EXTENSION)] ?? null;
            $path = "{$folder}/{$name}";
            if ($type === null || !is_file($path)) {
                continue;
            }
            $body = (string) file_get_contents($path);
            $files[$name] = ['body' => $body, 'type' => $type, 'etag' => '"' . substr(hash('sha256', $body), 0, 16) . '"'];
        }

        return new self($files);
    }

    /** For `/` (the index) and `/static/{name}`. */
    public function serve(Request $request): Response
    {
        $name = Router::parameters($request)['name'] ?? 'index.html';
        $file = $this->files[$name] ?? null;
        if ($file === null) {
            return new Response(HttpStatus::NOT_FOUND, ['content-type' => 'text/plain; charset=utf-8'], "Not found\n");
        }
        $headers = ['content-type' => $file['type'], 'etag' => $file['etag'], 'cache-control' => 'no-cache', 'x-content-type-options' => 'nosniff'];
        if ($request->getHeader('if-none-match') === $file['etag']) {
            return new Response(HttpStatus::NOT_MODIFIED, $headers);
        }

        return new Response(HttpStatus::OK, $headers, $file['body']);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->files);
    }
}
