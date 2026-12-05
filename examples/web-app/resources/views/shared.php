<?php

/** A note opened through a signed link. */

/** @var Closure(mixed): string $e */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var string $text */
$layout('layouts/site', ['title' => 'A shared note']);
?>
<blockquote><?= $e($text) ?></blockquote>
