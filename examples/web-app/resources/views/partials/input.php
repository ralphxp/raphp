<?php

/** A labelled input, with its value kept and its error shown: $name, $label, and optionally $type, $value, $error. */

/** @var Closure(mixed): string $e */
/** @var string $name */
/** @var string $label */
$type ??= 'text';
$value ??= '';
$error ??= null;
?>
<label><?= $e($label) ?><input name="<?= $e($name) ?>" type="<?= $e($type) ?>" value="<?= $e($value) ?>"></label>
<?php if ($error !== null): ?>
<p class="error"><?= $e($error) ?></p>
<?php endif ?>
