<?php

/**
 * The layout of the pages: a view asks for it with `$layout('layouts/app', ['title' => ...])` and is printed where
 * `$yield('content')` is. Print text with `$e()`, which escapes it; see docs/guide/views.md.
 */

/** @var Closure(mixed): string $e */
/** @var Closure(string, string=): Raphp\View\Html $yield */
/** @var string $title */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title) ?></title>
</head>
<body>
<?= $yield('content') ?>
</body>
</html>
