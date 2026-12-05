<?php

/** The user's notes, each with a link to share it, and the form to add one. */

/** @var Closure(mixed): string $e */
/** @var Closure(string): string $url */
/** @var Closure(string, array<string, mixed>=): void $layout */
/** @var Raphp\View\Html $csrf */
/** @var list<array{text: string, link: string}> $notes */
/** @var ?string $error */
$layout('layouts/site', ['title' => 'Your notes']);
?>
<form method="post" action="/notes"><?= $csrf ?>
<label>New note<textarea name="text" rows="3"></textarea></label>
<?php if ($error !== null): ?>
<p class="error"><?= $e($error) ?></p>
<?php endif ?>
<button>Add</button></form>
<?php if ($notes === []): ?>
<p>No notes yet.</p>
<?php else: ?>
<ul>
<?php foreach ($notes as $note): ?>
<li><?= $e($note['text']) ?> <a class="share" href="<?= $url($note['link']) ?>">share (1 hour)</a></li>
<?php endforeach ?>
</ul>
<?php endif ?>
