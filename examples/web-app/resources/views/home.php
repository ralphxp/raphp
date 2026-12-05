<?php

/** The home page. */

/** @var Closure(mixed): string $e */
/** @var Closure(string): string $url */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var ?Raphp\Examples\WebApp\User $user */
/** @var Raphp\View\Html $csrf */
/** @var string $notesPath */
/** @var string $logoutPath */
$layout('layouts/site', ['title' => 'Notes']);
?>
<?php if ($user === null): ?>
<p>Sign up, then write notes and share them with a link that expires.</p>
<?php else: ?>
<p>Welcome back. <a href="<?= $url($notesPath) ?>">Your notes</a>.</p>
<form method="post" action="<?= $url($logoutPath) ?>"><?= $csrf ?><button>Log out</button></form>
<?php endif ?>
