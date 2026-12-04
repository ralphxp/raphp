<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** An IPv4 or IPv6 address and a port. Its string form is `192.0.2.1:80` or `[2001:db8::1]:80`. */
final readonly class InternetAddress implements SocketAddress
{
    /** @throws \InvalidArgumentException when the address is not an IP address or the port is out of range */
    public function __construct(private string $address, private int $port)
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new \InvalidArgumentException("not an IP address: {$address}");
        }
        if ($port < 0 || $port > 65535) {
            throw new \InvalidArgumentException("a port is 0 to 65535, not {$port}");
        }
    }

    /**
     * Reads `192.0.2.1:80`, `[2001:db8::1]:80`, or `2001:db8::1:80` as PHP's socket functions write it.
     *
     * @throws \InvalidArgumentException when it is none of these
     */
    public static function fromString(string $address): self
    {
        $colon = strrpos($address, ':');
        if ($colon === false || !ctype_digit(substr($address, $colon + 1))) {
            throw new \InvalidArgumentException("not an address and port: {$address}");
        }

        return new self(trim(substr($address, 0, $colon), '[]'), (int) substr($address, $colon + 1));
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function isIpv6(): bool
    {
        return str_contains($this->address, ':');
    }

    public function toString(): string
    {
        return ($this->isIpv6() ? "[{$this->address}]" : $this->address) . ':' . $this->port;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
