<?php

/**
 * The page for a 404 (no route, or `throw new HttpErrorException(404)`). Given: $status, $title, $message, $requestId,
 * $details (null unless app.debug) and $e, which escapes text for HTML. A JSON client gets JSON instead.
 */

declare(strict_types=1);

/** @var Closure(string): string $e */
/** @var string $title */
/** @var string $requestId */
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Not found</title>
</head>
<body>
    <h1>Not found</h1>
    <p>There is no page here. <a href="/">Back to the start</a>.</p>
    <p><small>Request <?= $e($requestId) ?></small></p>
</body>
</html>
