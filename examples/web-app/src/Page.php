<?php

declare(strict_types=1);

namespace Raphp\Examples\WebApp;

use Raphp\Http\CsrfProtection;
use Raphp\Http\Server\Request;
use Raphp\Http\Server\Response;
use Raphp\Validation\ValidationResult;

/** HTML for the site's pages: one layout, and the pieces of forms. Everything printed is escaped. */
final class Page
{
    private function __construct() {}

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A page: `$body` is HTML already; the menu depends on who is logged in. */
    public static function html(string $title, string $body, ?User $user, ?string $flash = null, int $status = 200): Response
    {
        $menu = $user === null
            ? '<a href="/signup">Sign up</a> <a href="/login">Log in</a>'
            : '<a href="/notes">Notes</a> <a href="/account">Account</a> <span>' . self::e($user->name) . '</span>';
        $flash = $flash === null ? '' : '<p class="flash">' . self::e($flash) . '</p>';

        return new Response($status, ['content-type' => 'text/html; charset=utf-8'], <<<HTML
            <!doctype html>
            <html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
            <title>{$title} · web-app</title>
            <style>body{font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:2rem auto;padding:0 1rem}
            nav{display:flex;gap:1rem;margin-bottom:2rem}nav span{margin-left:auto;color:#555}.flash{background:#e6f4ea;padding:.5rem}
            .error{color:#b00020}input,textarea{display:block;width:100%;margin:.25rem 0 1rem}</style></head>
            <body><nav><a href="/">Home</a> {$menu}</nav>
            <h1>{$title}</h1>
            {$flash}{$body}
            </body></html>

            HTML);
    }

    /** A form that posts to `$action`, with the CSRF token and a submit button. */
    public static function form(Request $request, string $action, string $fields, string $button): string
    {
        return '<form method="post" action="' . self::e($action) . '">' . CsrfProtection::field($request) . $fields
            . '<button>' . self::e($button) . '</button></form>';
    }

    /** A labelled input, with its value kept and its error shown. */
    public static function input(string $name, string $label, string $type = 'text', string $value = '', ?ValidationResult $result = null): string
    {
        $error = $result?->error($name);

        return '<label>' . self::e($label) . '<input name="' . self::e($name) . '" type="' . self::e($type) . '" value="' . self::e($value) . '"></label>'
            . ($error === null ? '' : '<p class="error">' . self::e($error) . '</p>');
    }
}
