<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Closure;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Raphp\Core\App;
use Raphp\Core\Kernel;
use Raphp\Http\Client\Request;
use Raphp\Http\Client\Response;
use Raphp\Http\ClientLimits;
use Raphp\Http\HttpClient;
use Raphp\Supervisor\Supervisor;
use Throwable;

/**
 * `raphp self-check`: the program uses its own site over loopback, as a browser (keeping the session cookie, posting the
 * forms' CSRF tokens) and a script (a bearer token) would, and reports what it saw.
 */
final class SelfCheck
{
    private readonly HttpClient $client;

    /** @var array<string, array{ok: bool, detail: string}> */
    private array $checks = [];

    /** The browser's session cookie value, or null when it has none. */
    private ?string $session = null;

    /**
     * The `self-check` command: serves on a free port, waits for the password workers, uses the site, prints the
     * report as JSON and exits 0 if every check passed, 1 if not.
     *
     * @param list<string> $arguments none
     */
    public static function command(App $app, array $arguments): int
    {
        if ($arguments !== []) {
            fwrite(STDERR, "usage: raphp self-check\n");

            return 2;
        }

        return $app->serve('127.0.0.1:0', static function (string $address, Kernel $kernel, ContainerInterface $container): void {
            $supervisor = $container->get(Supervisor::class);
            $logger = $container->get(LoggerInterface::class);
            if (!$supervisor instanceof Supervisor || !$logger instanceof LoggerInterface) {
                throw new \LogicException('the container holds the supervisor and the logger');
            }
            fwrite(STDOUT, "listening on http://{$address}\n");
            $supervisor->awaitReady('passwords');
            $report = (new self("http://{$address}"))->run();
            fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            $logger->info('self-check ' . ($report['passed'] ? 'passed' : 'FAILED'));
            $kernel->stop($report['passed'] ? 0 : Kernel::EXIT_ERROR);
        });
    }

    public function __construct(private readonly string $base)
    {
        $this->client = new HttpClient(new ClientLimits(redirects: 0));
    }

    /** @return array{passed: bool, checks: array<string, array{ok: bool, detail: string}>} */
    public function run(): array
    {
        $email = 'ada-' . bin2hex(random_bytes(3)) . '@example.org';
        $password = 'correct horse battery';
        $shareLink = '';
        $token = '';

        $this->check('home page, with a request id', function (): array {
            [$r, $body] = $this->get('/');
            $id = (string) $r->getHeader('x-request-id');

            return [$r->getStatus() === 200 && str_contains($body, 'Sign up') && preg_match('/\A[0-9a-f]{32}\z/', $id) === 1, "{$r->getStatus()}, x-request-id {$id}"];
        });
        $this->check('a form without its CSRF token is refused', function () use ($email, $password): array {
            [$r, $body] = $this->post('/signup', ['name' => 'Ada', 'email' => $email, 'password' => $password], csrf: false);

            return [$r->getStatus() === 403 && str_contains($body, 'CSRF check failed'), "{$r->getStatus()}: " . trim($body)];
        });
        $this->check('sign-up with bad values: every error at once', function (): array {
            [$r, $body] = $this->post('/signup', ['name' => '', 'email' => 'not an address', 'password' => 'short']);
            $errors = substr_count($body, 'class="error"');

            return [$r->getStatus() === 422 && $errors === 3 && str_contains($body, 'value="not an address"'), "{$r->getStatus()}, {$errors} errors, the typed value kept"];
        });
        $this->check('sign-up logs in with a new session id', function () use ($email, $password): array {
            $before = $this->session;
            [$r] = $this->post('/signup', ['name' => 'Ada', 'email' => $email, 'password' => $password]);
            $after = $this->sessionId();
            $changed = $before !== null && $after !== null && $after !== $before;

            return [$r->getStatus() === 303 && $r->getHeader('location') === '/notes' && $changed, "{$r->getStatus()} to " . $r->getHeader('location') . ($changed ? ', session id renewed' : ', session id NOT renewed')];
        });
        $this->check('the same e-mail address cannot sign up twice', function () use ($email, $password): array {
            $saved = $this->session;
            $this->session = null;
            [$r, $body] = $this->post('/signup', ['name' => 'Eve', 'email' => strtoupper($email), 'password' => $password]);
            $this->session = $saved;

            return [$r->getStatus() === 422 && str_contains($body, 'already has an account'), (string) $r->getStatus()];
        });
        $this->check('the notes page shows the welcome once', function (): array {
            [, $first] = $this->get('/notes');
            [, $second] = $this->get('/notes');

            return [str_contains($first, 'Welcome, Ada.') && !str_contains($second, 'Welcome, Ada.'), 'a message kept in the session'];
        });
        $this->check('an empty note is refused, a note is added', function (): array {
            [$empty] = $this->post('/notes', ['text' => '   ']);
            [$added] = $this->post('/notes', ['text' => 'Buy <milk> & bread']);
            [, $page] = $this->get('/notes');

            return [$empty->getStatus() === 422 && $added->getStatus() === 303 && str_contains($page, 'Buy &lt;milk&gt; &amp; bread'), "{$empty->getStatus()}, {$added->getStatus()}, the note escaped on the page"];
        });
        $this->check('a signed link works without logging in', function () use (&$shareLink): array {
            [, $page] = $this->get('/notes');
            if (preg_match('#class="share" href="([^"]+)"#', $page, $match) !== 1) {
                return [false, 'no share link'];
            }
            $shareLink = html_entity_decode($match[1]);
            [$r, $body] = $this->get($shareLink, cookie: false);

            return [$r->getStatus() === 200 && str_contains($body, 'Buy &lt;milk&gt; &amp; bread'), "{$r->getStatus()} for " . strtok($shareLink, '?')];
        });
        $this->check('a changed signed link is refused', function () use (&$shareLink): array {
            [$r, $body] = $this->get((string) preg_replace('#/shared/\d+#', '/shared/2', $shareLink), cookie: false);

            return [$r->getStatus() === 403 && str_contains($body, 'changed'), "{$r->getStatus()}: " . trim($body)];
        });
        $this->check('logged out, the notes page sends to the login page', function (): array {
            [$out] = $this->post('/logout', []);
            [$r] = $this->get('/notes');

            return [$out->getStatus() === 303 && $this->session === null && $r->getStatus() === 303 && $r->getHeader('location') === '/login?next=%2Fnotes', "{$r->getStatus()} to " . $r->getHeader('location')];
        });
        $this->check('a wrong password is refused', function () use ($email): array {
            $this->get('/login');
            [$r, $body] = $this->post('/login', ['email' => $email, 'password' => 'wrong password', 'next' => '/notes']);

            return [$r->getStatus() === 401 && str_contains($body, 'Wrong e-mail address or password.'), (string) $r->getStatus()];
        });
        $this->check('login goes back to the page asked for, never to another site', function () use ($email, $password): array {
            [$evil] = $this->post('/login', ['email' => $email, 'password' => $password, 'next' => '//evil.example/']);
            [$r] = $this->post('/login', ['email' => $email, 'password' => $password, 'next' => '/notes']);

            return [$evil->getHeader('location') === '/notes' && $r->getHeader('location') === '/notes', 'next=//evil.example/ went to ' . $evil->getHeader('location')];
        });
        $this->check('an API token is made and shown once', function () use (&$token): array {
            [$r, $body] = $this->post('/account/token', []);
            $token = preg_match('#<code class="token">(rpt_[A-Za-z0-9_-]{43})</code>#', $body, $match) === 1 ? $match[1] : '';

            return [$r->getStatus() === 200 && $token !== '' && str_contains((string) $r->getHeader('cache-control'), 'no-store'), ($token === '' ? 'no token' : 'rpt_...') . ', cache-control: ' . $r->getHeader('cache-control')];
        });
        $this->check('the API answers with the token, not without', function () use (&$token): array {
            [$with, $body] = $this->get('/api/notes', cookie: false, headers: ['authorization' => "Bearer {$token}"]);
            [$without] = $this->get('/api/notes', cookie: false);
            [$wrong] = $this->get('/api/notes', cookie: false, headers: ['authorization' => 'Bearer rpt_wrong']);
            $data = json_decode($body, true);
            $first = is_array($data) && is_array($data['notes'] ?? null) ? ($data['notes'][0] ?? null) : null;
            $text = is_array($first) ? ($first['text'] ?? null) : null;

            return [$with->getStatus() === 200 && $text === 'Buy <milk> & bread' && $without->getStatus() === 401 && $wrong->getStatus() === 401,
                "{$with->getStatus()}, {$without->getStatus()} without, {$wrong->getStatus()} with a wrong token"];
        });

        $this->check('the handler sees the request id it answers with', function () use (&$token): array {
            [$r, $body] = $this->get('/api/notes', cookie: false, headers: ['authorization' => "Bearer {$token}"]);
            $data = json_decode($body, true);
            $seen = is_array($data) ? ($data['request'] ?? null) : null;

            return [is_string($seen) && $seen === $r->getHeader('x-request-id'), 'request ' . (is_string($seen) ? $seen : 'missing')];
        });

        $passed = array_filter($this->checks, static fn(array $check): bool => !$check['ok']) === [];

        return ['passed' => $passed, 'checks' => $this->checks];
    }

    private function sessionId(): ?string
    {
        return $this->session;
    }

    /** @param Closure(): array{bool, string} $test */
    private function check(string $name, Closure $test): void
    {
        try {
            [$ok, $detail] = $test();
        } catch (Throwable $error) {
            [$ok, $detail] = [false, $error::class . ': ' . $error->getMessage()];
        }
        $this->checks[$name] = ['ok' => $ok, 'detail' => $detail];
    }

    /**
     * @param array<non-empty-string, string> $headers
     *
     * @return array{Response, string}
     */
    private function get(string $path, bool $cookie = true, array $headers = []): array
    {
        $request = new Request($this->base . $path);
        foreach ($headers as $name => $value) {
            $request->setHeader($name, $value);
        }

        return $this->send($request, $cookie);
    }

    /**
     * Posts a form as a browser would: from this site, with the session's CSRF token from a page loaded just before.
     *
     * @param array<string, string> $fields
     *
     * @return array{Response, string}
     */
    private function post(string $path, array $fields, bool $csrf = true): array
    {
        if ($csrf) {
            [, $page] = $this->get('/login');   // any page with a form gives this session's token
            if (preg_match('/name="_csrf" value="([^"]+)"/', $page, $match) === 1) {
                $fields['_csrf'] = $match[1];
            }
        }
        $request = new Request($this->base . $path, 'POST', http_build_query($fields));
        $request->setHeader('content-type', 'application/x-www-form-urlencoded');
        $request->setHeader('origin', $this->base);

        return $this->send($request, true);
    }

    /** @return array{Response, string} */
    private function send(Request $request, bool $cookie): array
    {
        if ($cookie && $this->session !== null) {
            $request->setHeader('cookie', "session={$this->session}");
        }
        $response = $this->client->request($request);
        $body = $response->getBody()->buffer();
        if ($cookie) {
            foreach ($response->getHeaderArray('set-cookie') as $line) {
                if (preg_match('/\Asession=([^;]*)/', $line, $match) === 1) {
                    $this->session = $match[1] === '' || str_contains(strtolower($line), 'expires=thu, 01 jan 1970') ? null : $match[1];
                }
            }
        }

        return [$response, $body];
    }
}
