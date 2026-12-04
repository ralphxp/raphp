<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Psr\Log\LoggerInterface;
use Raphp\Auth\ApiTokens;
use Raphp\Auth\Authenticator;
use Raphp\Auth\PasswordHasher;
use Raphp\Http\CsrfProtection;
use Raphp\Http\FormReader;
use Raphp\Http\HttpServer;
use Raphp\Http\RequestTracing;
use Raphp\Http\Router;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Http\Session;
use Raphp\Http\Sessions;
use Raphp\Http\UrlGenerator;
use Raphp\Http\UrlSigner;
use Raphp\Tracing\Tracer;
use Raphp\Validation\Field;
use Raphp\Validation\ValidationResult;
use Raphp\Validation\Validator;

/**
 * The site's routes: sign-up, login and logout, notes (a form with validation and CSRF), signed share links, an API
 * with bearer tokens, and a trace for every request. Users and notes live in memory, so a restart forgets them.
 */
final readonly class Site
{
    private Authenticator $auth;

    private FormReader $forms;

    private Tracer $tracer;

    /** @param UrlGenerator $urls from `$server->urls(signer: $signer)`: it knows the routes added later */
    public function __construct(
        private Users $users,
        private Notes $notes,
        private PasswordHasher $passwords,
        private UrlSigner $signer,
        private UrlGenerator $urls,
        LoggerInterface $logger,
    ) {
        $this->auth = new Authenticator($users, $passwords);
        $this->forms = new FormReader(maxBytes: 64 * 1024, maxFiles: 0);
        $this->tracer = new Tracer($logger);
    }

    /** Adds the middleware and the routes to the server. */
    public function routes(HttpServer $server): void
    {
        $server->addMiddleware(new RequestTracing($this->tracer));   // first: every log line of a request has its id
        $server->addMiddleware(new Sessions());
        $server->addMiddleware(new CsrfProtection(
            forms: $this->forms,
            // a program with a token and no cookie cannot be made to send a request by another site
            exempt: static fn(Request $request): bool => $request->hasHeader('authorization') && !$request->hasHeader('cookie'),
        ));

        $server->route('GET', '/', $this->home(...), name: 'home');
        $server->route('GET', '/signup', fn(Request $request): Response => $this->signupPage($request), name: 'signup');
        $server->route('POST', '/signup', $this->signup(...));
        $server->route('GET', '/login', fn(Request $request): Response => $this->loginPage($request), name: 'login');
        $server->route('POST', '/login', $this->login(...));
        $server->route('POST', '/logout', $this->logout(...), name: 'logout');
        $server->route('GET', '/notes', $this->auth->protect(fn(Request $request): Response => $this->notesPage($request), loginPath: '/login'), name: 'notes');
        $server->route('POST', '/notes', $this->auth->protect($this->addNote(...)));
        $server->route('GET', '/shared/{id}', $this->signer->protect($this->shared(...)), name: 'shared');
        $server->route('GET', '/account', $this->auth->protect(fn(Request $request): Response => $this->accountPage($request), loginPath: '/login'), name: 'account');
        $server->route('POST', '/account/token', $this->auth->protect($this->newToken(...)));
        $server->route('GET', '/api/notes', $this->auth->protect($this->apiNotes(...)), name: 'api.notes');
    }

    private function home(Request $request): Response
    {
        $user = $this->user($request);
        $body = $user === null
            ? '<p>Sign up, then write notes and share them with a link that expires.</p>'
            : '<p>Welcome back. <a href="' . Page::e($this->urls->path('notes')) . '">Your notes</a>.</p>'
                . Page::form($request, $this->urls->path('logout'), '', 'Log out');

        return Page::html('Notes', $body, $user, self::flash($request));
    }

    /** @param array<array-key, mixed> $old what was typed, shown again */
    private function signupPage(Request $request, ?ValidationResult $result = null, array $old = []): Response
    {
        $fields = Page::input('name', 'Name', value: self::text($old['name'] ?? null), result: $result)
            . Page::input('email', 'E-mail address', 'email', self::text($old['email'] ?? null), $result)
            . Page::input('password', 'Password (8 characters or more)', 'password', result: $result);

        return Page::html('Sign up', Page::form($request, '/signup', $fields, 'Sign up'), null, status: $result === null ? 200 : 422);
    }

    private function signup(Request $request): Response
    {
        $input = $this->forms->read($request)->toArray();
        $result = (new Validator([
            'name' => Field::string()->required()->trim()->length(1, 60),
            'email' => Field::string()->required()->trim()->email()
                ->check(fn(mixed $email): ?string => $this->users->findByLogin(self::text($email)) === null ? null : 'already has an account: log in instead'),
            'password' => Field::string()->required()->length(8, 200),
        ]))->validate($input);
        if (!$result->valid()) {
            return $this->signupPage($request, $result, $input);
        }
        $values = $result->values();
        $hash = $this->tracer->span('password.hash', fn(): string => $this->passwords->hash(self::text($values['password'] ?? null)));
        $user = $this->users->add(self::text($values['name'] ?? null), self::text($values['email'] ?? null), $hash);
        $this->auth->login($request, $user);
        Session::of($request)->set('flash', "Welcome, {$user->name}.");

        return self::redirect($this->urls->path('notes'));
    }

    private function loginPage(Request $request, ?string $error = null, int $status = 200): Response
    {
        $next = $request->getQueryParameter('next') ?? '/notes';
        $fields = '<input type="hidden" name="next" value="' . Page::e($next) . '">'
            . Page::input('email', 'E-mail address', 'email')
            . Page::input('password', 'Password', 'password')
            . ($error === null ? '' : '<p class="error">' . Page::e($error) . '</p>');

        return Page::html('Log in', Page::form($request, '/login', $fields, 'Log in'), null, status: $status);
    }

    private function login(Request $request): Response
    {
        $form = $this->forms->read($request);
        $result = $this->auth->attempt($request, trim((string) $form->value('email')), (string) $form->value('password'));
        if ($result->throttled()) {
            $response = $this->loginPage($request, 'Too many failed logins. Try again in ' . (int) ceil($result->retryAfter / 60) . ' minutes.', 429);
            $response->setHeader('retry-after', (string) $result->retryAfter);

            return $response;
        }
        if (!$result->succeeded) {
            return $this->loginPage($request, 'Wrong e-mail address or password.', 401);
        }

        return self::redirect(Authenticator::localPath($form->value('next'), $this->urls->path('notes')));
    }

    private function logout(Request $request): Response
    {
        $this->auth->logout($request);

        return self::redirect($this->urls->path('home'));
    }

    private function notesPage(Request $request, ?ValidationResult $result = null, int $status = 200): Response
    {
        $user = $this->user($request);
        assert($user !== null);
        $items = '';
        foreach ($this->notes->of($user->id) as $id => $text) {
            $link = $this->urls->signed('shared', ['id' => $id], seconds: 3600);
            $items .= '<li>' . Page::e($text) . ' <a class="share" href="' . Page::e($link) . '">share (1 hour)</a></li>';
        }
        $body = Page::form($request, '/notes', '<label>New note<textarea name="text" rows="3"></textarea></label>'
            . ($result?->error('text') === null ? '' : '<p class="error">' . Page::e($result->error('text')) . '</p>'), 'Add')
            . ($items === '' ? '<p>No notes yet.</p>' : "<ul>{$items}</ul>");

        return Page::html('Your notes', $body, $user, self::flash($request), $status);
    }

    private function addNote(Request $request): Response
    {
        $result = (new Validator(['text' => Field::string()->required()->trim()->length(1, 500)]))->validate($this->forms->read($request)->toArray());
        if (!$result->valid()) {
            return $this->notesPage($request, $result, 422);
        }
        $user = $this->user($request);
        assert($user !== null);
        $this->notes->add($user->id, self::text($result->values()['text'] ?? null));
        Session::of($request)->set('flash', 'Note added.');

        return self::redirect($this->urls->path('notes'));
    }

    private function shared(Request $request): Response
    {
        $text = $this->notes->text((int) Router::parameters($request)['id']);

        return $text === null
            ? Page::html('Gone', '<p>This note no longer exists.</p>', null, status: 404)
            : Page::html('A shared note', '<blockquote>' . Page::e($text) . '</blockquote>', $this->user($request));
    }

    private function accountPage(Request $request, ?string $token = null): Response
    {
        $user = $this->user($request);
        assert($user !== null);
        $body = '<p>' . Page::e($user->email) . '</p>'
            . ($token === null ? '' : '<p>Your new API token (shown once): <code class="token">' . Page::e($token) . '</code></p>'
                . '<pre>curl -H "Authorization: Bearer ' . Page::e($token) . '" ' . Page::e($this->urls->path('api.notes')) . '</pre>')
            . Page::form($request, '/account/token', '', 'Make an API token');

        return Page::html('Account', $body, $user);
    }

    private function newToken(Request $request): Response
    {
        $user = $this->user($request);
        assert($user !== null);
        $token = ApiTokens::create();
        $user->tokenHashes[] = ApiTokens::hash($token);   // only the hash is kept

        $response = $this->accountPage($request, $token);
        $response->setHeader('cache-control', 'no-store');

        return $response;
    }

    private function apiNotes(Request $request): Response
    {
        $user = $this->user($request);
        assert($user !== null);
        $notes = [];
        foreach ($this->notes->of($user->id) as $id => $text) {
            $notes[] = ['id' => $id, 'text' => $text];
        }

        return new Response(200, ['content-type' => 'application/json'], json_encode(['notes' => $notes, 'request' => RequestTracing::id()], JSON_THROW_ON_ERROR) . "\n");
    }

    private function user(Request $request): ?User
    {
        $user = $this->auth->user($request);

        return $user instanceof User ? $user : null;
    }

    /** The message left by the previous request, shown once. */
    private static function flash(Request $request): ?string
    {
        $session = Session::of($request);
        $flash = $session->get('flash');
        if ($flash === null) {
            return null;
        }
        $session->remove('flash');

        return is_string($flash) ? $flash : null;
    }

    /** A validated value, which is text; '' for anything else. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function redirect(string $location): Response
    {
        return new Response(303, ['location' => $location]);
    }
}
