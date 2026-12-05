<?php

declare(strict_types=1);

namespace Raphp\Http;

use Psr\Log\LoggerInterface;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Throwable;

/**
 * An application's error answers (plan P11.4): what a client gets for an exception, an `HttpErrorException`, or a
 * path with no route. Given to {@see HttpServer::useErrorPages()}; an application run by `raphp` has them.
 *
 * - **HTML or JSON, as the request asks.** A client whose `Accept` prefers `application/json` (or a `+json` type) to
 *   `text/html` gets `{"error": {"status": 500, "message": "Internal Server Error", "request_id": "..."}}`. Every
 *   other client gets an HTML page.
 * - **The application's own pages.** `{$directory}/404.php` for a 404, `500.php` for a 500, and so on, when the file is
 *   there; Raphp's plain page otherwise. A page is PHP that prints HTML, given `$status`, `$title` (the status's
 *   reason), `$message`, `$requestId`, `$details` (null unless debug) and `$e` (escapes a string for HTML).
 * - **Details only in debug.** With `$debug` true, the exception's class, message, file, line and trace are added
 *   (`details` in JSON). Never turn it on where clients you do not trust can reach the server.
 */
final readonly class ErrorPages
{
    /**
     * @param string|null $directory the application's pages (`resources/errors`); null for Raphp's only
     * @param bool $debug add the exception's details to the answer
     * @param LoggerInterface|null $logger told when one of the application's pages fails (Raphp's page is sent instead)
     */
    public function __construct(private ?string $directory = null, private bool $debug = false, private ?LoggerInterface $logger = null) {}

    /**
     * The answer for an error status.
     *
     * @param string|null $message what the client is told (an `HttpErrorException`'s reason); the status's reason when null
     * @param Throwable|null $error the exception, shown only in debug
     * @param array<string, string> $headers headers to keep (a 405's `allow`)
     */
    public function render(Request $request, int $status, ?string $message, ?Throwable $error, string $requestId, array $headers = []): Response
    {
        $title = HttpStatus::getReason($status);
        $details = $this->debug && $error !== null ? self::details($error) : null;
        $headers['cache-control'] = 'no-store';
        if (self::wantsJson($request->getHeader('accept') ?? '')) {
            $body = ['status' => $status, 'message' => $message ?? $title, 'request_id' => $requestId];
            if ($details !== null) {
                $body['details'] = $details;
            }

            return new Response($status, ['content-type' => 'application/json', ...$headers], json_encode(['error' => $body], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
        }

        $page = $this->directory === null ? null : "{$this->directory}/{$status}.php";
        $html = $page !== null && is_file($page) ? $this->page($page, $status, $title, $message ?? $title, $requestId, $details) : null;

        return new Response($status, ['content-type' => 'text/html; charset=utf-8', ...$headers], $html ?? self::plain($status, $title, $message ?? $title, $requestId, $details));
    }

    /** Whether an `Accept` header prefers JSON to HTML (by quality, then by order). */
    public static function wantsJson(string $accept): bool
    {
        $json = null;
        $html = null;
        foreach (explode(',', $accept) as $index => $range) {
            $parts = explode(';', $range);
            $type = strtolower(trim($parts[0]));
            $quality = 1.0;
            foreach (\array_slice($parts, 1) as $parameter) {
                [$name, $value] = array_pad(explode('=', $parameter, 2), 2, '');
                if (strtolower(trim($name)) === 'q' && is_numeric(trim($value))) {
                    $quality = (float) trim($value);
                }
            }
            $rank = [$quality, -$index];
            if ($type === 'application/json' || str_ends_with($type, '+json')) {
                $json = $json === null || $rank > $json ? $rank : $json;
            } elseif ($type === 'text/html' || $type === 'application/xhtml+xml') {
                $html = $html === null || $rank > $html ? $rank : $html;
            }
        }

        return $json !== null && $json[0] > 0 && ($html === null || $json > $html);
    }

    /** @return array{class: class-string, message: string, file: string, line: int, trace: list<string>} */
    private static function details(Throwable $error): array
    {
        return [
            'class' => $error::class,
            'message' => $error->getMessage(),
            'file' => $error->getFile(),
            'line' => $error->getLine(),
            'trace' => explode("\n", $error->getTraceAsString()),
        ];
    }

    /**
     * The application's page, or null when it fails (the plain page is sent instead; the failure is not the client's
     * business, and the original error is logged already).
     *
     * @param array{class: class-string, message: string, file: string, line: int, trace: list<string>}|null $details
     */
    private function page(string $file, int $status, string $title, string $message, string $requestId, ?array $details): ?string
    {
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, int $status, string $title, string $message, string $requestId, ?array $details, \Closure $e): void {
                require $__file;
            })($file, $status, $title, $message, $requestId, $details, $e);

            return (string) ob_get_clean();
        } catch (Throwable $failure) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->logger?->error('the error page failed; Raphp\'s page was sent instead', ['page' => $file, 'exception' => $failure]);

            return null;
        }
    }

    /** @param array{class: class-string, message: string, file: string, line: int, trace: list<string>}|null $details */
    private static function plain(int $status, string $title, string $message, string $requestId, ?array $details): string
    {
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $more = $details === null ? '' : '<h2>' . $e($details['class']) . '</h2><p>' . $e($details['message']) . '</p><p>' . $e($details['file']) . ':' . $details['line'] . '</p><pre>' . $e(implode("\n", $details['trace'])) . '</pre>';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'
            . $status . ' ' . $e($title) . '</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:4rem auto;padding:0 1rem;color:#222;background:#fff}'
            . 'small{color:#666}pre{overflow:auto;font-size:13px}@media (prefers-color-scheme:dark){body{color:#ddd;background:#111}small{color:#999}}</style></head><body><h1>'
            . $status . ' ' . $e($title) . '</h1><p>' . $e($message) . '</p><p><small>Request ' . $e($requestId) . '</small></p>' . $more . "</body></html>\n";
    }
}
