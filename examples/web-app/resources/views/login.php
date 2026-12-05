<?php

/** The login form; $next is where to go after, $error what went wrong. */

/** @var Closure(mixed): string $e */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var Closure(string, array<string, mixed>=): Raphp\View\Html $partial */
/** @var Raphp\View\Html $csrf */
/** @var string $next */
/** @var ?string $error */
$layout('layouts/site', ['title' => 'Log in']);
?>
<form method="post" action="/login"><?= $csrf ?>
<input type="hidden" name="next" value="<?= $e($next) ?>">
<?= $partial('partials/input', ['name' => 'email', 'label' => 'E-mail address', 'type' => 'email']) ?>
<?= $partial('partials/input', ['name' => 'password', 'label' => 'Password', 'type' => 'password']) ?>
<?php if ($error !== null): ?>
<p class="error"><?= $e($error) ?></p>
<?php endif ?>
<button>Log in</button></form>
