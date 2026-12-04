<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** What a finished TLS handshake agreed on. */
final readonly class TlsInfo
{
    public function __construct(
        private string $version,
        private string $cipherName,
        private int $cipherBits,
        private ?string $applicationLayerProtocol,
    ) {}

    /** @param array<string, mixed> $crypto the `crypto` part of `stream_get_meta_data()` */
    public static function fromMeta(array $crypto): self
    {
        $alpn = $crypto['alpn_protocol'] ?? null;

        return new self(
            is_string($crypto['protocol'] ?? null) ? $crypto['protocol'] : '',
            is_string($crypto['cipher_name'] ?? null) ? $crypto['cipher_name'] : '',
            is_int($crypto['cipher_bits'] ?? null) ? $crypto['cipher_bits'] : 0,
            is_string($alpn) && $alpn !== '' ? $alpn : null,
        );
    }

    /** `TLSv1.3`, `TLSv1.2` */
    public function getVersion(): string
    {
        return $this->version;
    }

    public function getCipherName(): string
    {
        return $this->cipherName;
    }

    public function getCipherBits(): int
    {
        return $this->cipherBits;
    }

    /** The protocol agreed by ALPN (`h2`, `http/1.1`), or null when none was. */
    public function getApplicationLayerProtocol(): ?string
    {
        return $this->applicationLayerProtocol;
    }
}
