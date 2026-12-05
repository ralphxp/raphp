<?php

declare(strict_types=1);

namespace Raphp\Http\Server;

use Psr\Http\Message\UriInterface;
use Raphp\Http\Cookie\RequestCookie;
use Raphp\Stream\ReadableStream;

/**
 * A request as the server received it: method, URI, protocol, headers, the body as it arrives, and the connection it
 * came on. Attributes carry what middleware learns about the request (the route's parameters, the session, the user)
 * to the handler.
 */
final class Request extends Message
{
    private RequestBody $body;

    /** @var array<string, mixed> */
    private array $attributes = [];

    /** @var array<string, list<string>>|null the query's parameters, parsed once */
    private ?array $query = null;

    /**
     * @param array<string, string|list<string>> $headers
     *
     * @throws \InvalidArgumentException when the method is not a token or a header is not valid
     */
    public function __construct(
        private readonly Client $client,
        private string $method,
        private UriInterface $uri,
        array $headers = [],
        RequestBody|ReadableStream|string $body = '',
        private string $protocol = '1.1',
    ) {
        self::checkMethod($method);
        $this->setHeaders($headers);
        $this->body = $body instanceof RequestBody ? $body : new RequestBody($body);
    }

    public function getClient(): Client
    {
        return $this->client;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function setMethod(string $method): void
    {
        self::checkMethod($method);
        $this->method = $method;
    }

    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    public function setUri(UriInterface $uri): void
    {
        $this->uri = $uri;
        $this->query = null;
    }

    /** `1.0` or `1.1` */
    public function getProtocolVersion(): string
    {
        return $this->protocol;
    }

    public function setProtocolVersion(string $protocol): void
    {
        $this->protocol = $protocol;
    }

    public function getBody(): RequestBody
    {
        return $this->body;
    }

    public function setBody(RequestBody|ReadableStream|string $body): void
    {
        $this->body = $body instanceof RequestBody ? $body : new RequestBody($body);
    }

    /** A query parameter's first value; null when it is missing. */
    public function getQueryParameter(string $name): ?string
    {
        return $this->getQueryParameters()[$name][0] ?? null;
    }

    /** @return list<string> every value of the query parameter, in order */
    public function getQueryParameterArray(string $name): array
    {
        return $this->getQueryParameters()[$name] ?? [];
    }

    /** @return array<string, list<string>> the query's parameters, each with its values in order (`a=1&a=2`) */
    public function getQueryParameters(): array
    {
        if ($this->query !== null) {
            return $this->query;
        }
        $query = [];
        foreach (explode('&', $this->uri->getQuery()) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $query[rawurldecode(str_replace('+', ' ', $name))][] = rawurldecode(str_replace('+', ' ', $value));
        }

        return $this->query = $query;
    }

    /** A cookie as the client sent it (`->getValue()`); null when it is missing. */
    public function getCookie(string $name): ?RequestCookie
    {
        return $this->getCookies()[$name] ?? null;
    }

    /** @return array<string, RequestCookie> the cookies the client sent, the first of each name (malformed ones left out) */
    public function getCookies(): array
    {
        $cookies = [];
        foreach ($this->getHeaderArray('cookie') as $header) {
            foreach (explode(';', $header) as $pair) {
                $pair = trim($pair);
                $equals = strpos($pair, '=');
                if ($equals === false || $equals === 0) {
                    continue;
                }
                $name = substr($pair, 0, $equals);
                $value = trim(substr($pair, $equals + 1));
                if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
                    $value = substr($value, 1, -1);
                }
                if (isset($cookies[$name])) {
                    continue;
                }
                try {
                    $cookies[$name] = new RequestCookie($name, $value);
                } catch (\Raphp\Http\Cookie\InvalidCookieException) {
                    // a malformed cookie is left out, as a browser would; the others still count
                }
            }
        }

        return $cookies;
    }

    public function hasAttribute(string $name): bool
    {
        return array_key_exists($name, $this->attributes);
    }

    /** @throws MissingAttributeError when the attribute was never set */
    public function getAttribute(string $name): mixed
    {
        if (!array_key_exists($name, $this->attributes)) {
            throw new MissingAttributeError("the request has no attribute {$name}");
        }

        return $this->attributes[$name];
    }

    /** @return array<string, mixed> */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function setAttribute(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function removeAttribute(string $name): void
    {
        unset($this->attributes[$name]);
    }

    private static function checkMethod(string $method): void
    {
        if (preg_match('/\A[!#$%&\'*+.^_`|~0-9A-Za-z-]+\z/', $method) !== 1) {
            throw new \InvalidArgumentException('a method is a token of letters, digits and !#$%&\'*+.^_`|~-');
        }
    }
}
