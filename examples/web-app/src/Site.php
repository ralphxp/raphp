<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Psr\Log\LoggerInterface;
use Raphp\Auth\ApiTokens;
use Raphp\Auth\Authenticator;
use Raphp\Auth\PasswordHasher;
use Raphp\Http\CsrfProtection;
use Raphp\Http\FormReader;
use Raphp\Http\RequestTracing;
use Raphp\Http\Router;
use Raphp\Http\Routes;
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
use Raphp\View\Html;
use Raphp\View\Views;

/**
 * The site's routes: sign-up, login and logout, notes (a form with validation and CSRF), signed share links, an API
 * with bearer tokens, and a trace for every request. The pages are views (`resources/views/`). Users and notes live in
 * memory, so a restart forgets them.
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
        private Views $views,
        LoggerInterface $logger,
    ) {
        $this->auth = new Authenticator($users, $passwords);
        $this->forms = new FormReader(maxBytes: 64 * 1024, maxFiles: 0);
        $this->tracer = new Tracer($logger);
    }

    /** Adds the middleware and the routes (from `routes/web.php`). */
    public function routes(Routes $routes): void
    {
        $routes->middleware(new RequestTracing($this->tracer));   // first: every log line of a request has its id
        $routes->middleware(new Sessions());
        $routes->middleware(new CsrfProtection(
            forms: $this->forms,
            // a program with a token and no cookie cannot be made to send a request by another site
            exempt: static fn(Request $request): bool => $request->hasHeader('authorization') && !$request->hasHeader('cookie'),
        ));

        $routes->get('/', $this->home(...), name: 'home');
        $routes->get('/signup', fn(Request $request): Response => $this->signupPage($request), name: 'signup');
        $routes->post('/signup', $this->signup(...));
        $routes->get('/login', fn(Request $request): Response => $this->loginPage($request), name: 'login');
        $routes->post('/login', $this->login(...));
        $routes->post('/logout', $this->logout(...), name: 'logout');
        $routes->get('/notes', $this->auth->protect(fn(Request $request): Response => $this->notesPage($request), loginPath: '/login'), name: 'notes');
        $routes->post('/notes', $this->auth->protect($this->addNote(...)));
        $routes->get('/shared/{id}', $this->signer->protect($this->shared(...)), name: 'shared');
        $routes->get('/account', $this->auth->protect(fn(Request $request): Response => $this->accountPage($request), loginPath: '/login'), name: 'account');
        $routes->post('/account/token', $this->auth->protect($this->newToken(...)));
        $routes->group(prefix: '/api', name: 'api.', routes: function (Routes $api): void {
            $api->get('/notes', $this->auth->protect($this->apiNotes(...)), name: 'notes');
        });
    }

    private function home(Request $request): Response
    {
        return $this->page($request, 'home', ['flash' => self::flash($request), 'notesPath' => $this->urls->path('notes'), 'logoutPath' => $this->urls->path('logout')]);
    }

    /** @param array<array-key, mixed> $old what was typed, shown again */
    private function signupPage(Request $request, ?ValidationResult $result = null, array $old = []): Response
    {
        return $this->page($request, 'signup', ['result' => $result, 'name' => self::text($old['name'] ?? null), 'email' => self::text($old['email'] ?? null)], $result === null ? 200 : 422);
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
        return $this->page($request, 'login', ['next' => $request->getQueryParameter('next') ?? '/notes', 'error' => $error], $status);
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
        $notes = [];
        foreach ($this->notes->of($user->id) as $id => $text) {
            $notes[] = ['text' => $text, 'link' => $this->urls->signed('shared', ['id' => $id], seconds: 3600)];
        }

        return $this->page($request, 'notes', ['flash' => self::flash($request), 'notes' => $notes, 'error' => $result?->error('text')], $status);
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

        return $text === null ? $this->page($request, 'gone', status: 404) : $this->page($request, 'shared', ['text' => $text]);
    }

    private function accountPage(Request $request, ?string $token = null): Response
    {
        return $this->page($request, 'account', ['token' => $token, 'apiPath' => $this->urls->path('api.notes')]);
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

    /**
     * A page: the view, given what every page has (who is logged in, the CSRF field for its forms, no message unless
     * `$data` gives one) and `$data`.
     *
     * @param array<string, mixed> $data
     */
    private function page(Request $request, string $view, array $data = [], int $status = 200): Response
    {
        return $this->views->response($view, [
            'user' => $this->user($request),
            'flash' => null,
            'csrf' => new Html(CsrfProtection::field($request)),
            ...$data,
        ], $status);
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
