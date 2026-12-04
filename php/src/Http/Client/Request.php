<?php

declare(strict_types=1);

namespace Raphp\Http\Client;

use InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Raphp\Http\Server\Message;
use Raphp\Http\Uri;
use Raphp\Stream\ReadableStream;

/**
 * A request for {@see \Raphp\Http\HttpClient} (plan P10.9; Amp's `Request` before, with the same names): a URL, a
 * method, headers and a body. A string body is sent with its length; a stream is sent in chunks as it is read.
 *
 * ```php
 * $request = new Request('https://example.org/items', 'POST', json_encode($item));
 * $request->setHeader('content-type', 'application/json');
 * ```
 */
final class Request extends Message
{
    private Uri $uri;

    private string $method;

    /**
     * @throws InvalidArgumentException when the URL is not an absolute http:// or https:// one, or the method not a token
     */
    public function __construct(string|UriInterface $uri, string $method = 'GET', private ReadableStream|string $body = '')
    {
        $this->setUri($uri);
        $this->setMethod($method);
    }

    public function getUri(): Uri
    {
        return $this->uri;
    }

    /** @throws InvalidArgumentException when the URL is not an absolute http:// or https:// one */
    public function setUri(string|UriInterface $uri): void
    {
        try {
            $parsed = $uri instanceof Uri ? $uri : Uri::parse((string) $uri);
        } catch (InvalidArgumentException $error) {
            throw new InvalidArgumentException('"' . (string) $uri . '" is not a valid URL: ' . $error->getMessage(), 0, $error);
        }
        if (!in_array($parsed->getScheme(), ['http', 'https'], true) || $parsed->getHost() === '') {
            throw new InvalidArgumentException('"' . (string) $uri . '" is not an http:// or https:// URL with a host');
        }
        $this->uri = $parsed->withFragment('');
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    /** @throws InvalidArgumentException when it is not an HTTP token */
    public function setMethod(string $method): void
    {
        if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $method) !== 1) {
            throw new InvalidArgumentException("\"{$method}\" is not an HTTP method");
        }
        $this->method = $method;
    }

    public function getBody(): ReadableStream|string
    {
        return $this->body;
    }

    public function setBody(ReadableStream|string $body): void
    {
        $this->body = $body;
    }
}
