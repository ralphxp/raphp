<?php

/**
 * The page for a 500: a handler or a middleware threw. The exception is in the log, with this request's id. Given:
 * $status, $title, $message, $requestId, $details (the exception's class, message, file, line and trace, only when
 * app.debug is true) and $e, which escapes text for HTML. A JSON client gets JSON instead.
 */

declare(strict_types=1);

/** @var Closure(string): string $e */
/** @var string $requestId */
/** @var array{class: string, message: string, file: string, line: int, trace: list<string>}|null $details */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Something went wrong</title>
</head>
<body>
    <h1>Something went wrong</h1>
    <p>The error is logged. Please try again later.</p>
    <p><small>Request <?= $e($requestId) ?></small></p>
<?php if ($details !== null) { ?>
    <h2><?= $e($details['class']) ?></h2>
    <p><?= $e($details['message']) ?></p>
    <p><?= $e($details['file']) ?>:<?= $details['line'] ?></p>
    <pre><?= $e(implode("\n", $details['trace'])) ?></pre>
<?php } ?>
</body>
</html>
