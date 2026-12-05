<?php

/**
 * The layout of every page: the menu (which depends on who is logged in), the message left by the last request, and
 * the page, printed where `$yield('content')` is.
 */

use Raphp\Examples\WebApp\User;

/** @var Closure(mixed): string $e */
/** @var Closure(string): string $url */
/** @var Closure(string, string=): Raphp\View\Html $yield */
/** @var string $title */
/** @var ?User $user */
/** @var ?string $flash */
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<title><?= $e($title) ?> · web-app</title>
<style>body{font:16px/1.5 system-ui,sans-serif;max-width:40rem;margin:2rem auto;padding:0 1rem}
nav{display:flex;gap:1rem;margin-bottom:2rem}nav span{margin-left:auto;color:#555}.flash{background:#e6f4ea;padding:.5rem}
.error{color:#b00020}input,textarea{display:block;width:100%;margin:.25rem 0 1rem}</style></head>
<body><nav><a href="/">Home</a>
<?php if ($user === null): ?>
<a href="/signup">Sign up</a> <a href="/login">Log in</a>
<?php else: ?>
<a href="/notes">Notes</a> <a href="/account">Account</a> <span><?= $e($user->name) ?></span>
<?php endif ?>
</nav>
<h1><?= $e($title) ?></h1>
<?php if ($flash !== null): ?>
<p class="flash"><?= $e($flash) ?></p>
<?php endif ?>
<?= $yield('content') ?>
</body></html>
