<?php

/** The home page, from HomeController: given $name, the application's name. */

/** @var Closure(mixed): string $e */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var string $name */
$layout('layouts/app', ['title' => $name]);
?>
    <h1><?= $e($name) ?></h1>
    <p>Edit <code>routes/web.php</code> to begin, and <code>resources/views/home.php</code> to change this page.</p>
