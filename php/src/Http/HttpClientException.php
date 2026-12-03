<?php

declare(strict_types=1);

namespace Raphp\Http;

use Raphp\Error\RaphpException;

/**
 * A request sent by {@see HttpClient} got no response: the connection failed or broke, a timeout passed, the response
 * could not be read, or there were too many redirects. The message names the method and the URL; Amp's error is the
 * previous exception. A response with an error status (4xx, 5xx) is a response, not this exception.
 */
final class HttpClientException extends RaphpException {}
