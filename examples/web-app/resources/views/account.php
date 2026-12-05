<?php

/** The account: the e-mail address, and a new API token, shown once, after it is made. */

/** @var Closure(mixed): string $e */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var Raphp\Examples\WebApp\User $user */
/** @var Raphp\View\Html $csrf */
/** @var ?string $token */
/** @var string $apiPath */
$layout('layouts/site', ['title' => 'Account']);
?>
<p><?= $e($user->email) ?></p>
<?php if ($token !== null): ?>
<p>Your new API token (shown once): <code class="token"><?= $e($token) ?></code></p>
<pre>curl -H "Authorization: Bearer <?= $e($token) ?>" <?= $e($apiPath) ?></pre>
<?php endif ?>
<form method="post" action="/account/token"><?= $csrf ?><button>Make an API token</button></form>
