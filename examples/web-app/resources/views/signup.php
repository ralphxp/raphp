<?php

/** The sign-up form: shown again with the errors and what was typed (but not the password) when it is wrong. */

use Raphp\Validation\ValidationResult;

/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var Closure(string, array<string, mixed>=): Raphp\View\Html $partial */
/** @var Raphp\View\Html $csrf */
/** @var ?ValidationResult $result */
/** @var string $name */
/** @var string $email */
$layout('layouts/site', ['title' => 'Sign up']);
?>
<form method="post" action="/signup"><?= $csrf ?>
<?= $partial('partials/input', ['name' => 'name', 'label' => 'Name', 'value' => $name, 'error' => $result?->error('name')]) ?>
<?= $partial('partials/input', ['name' => 'email', 'label' => 'E-mail address', 'type' => 'email', 'value' => $email, 'error' => $result?->error('email')]) ?>
<?= $partial('partials/input', ['name' => 'password', 'label' => 'Password (8 characters or more)', 'type' => 'password', 'error' => $result?->error('password')]) ?>
<button>Sign up</button></form>
