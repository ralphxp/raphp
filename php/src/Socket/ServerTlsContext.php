<?php

declare(strict_types=1);

namespace Raphp\Socket;

/**
 * How a server speaks TLS: its certificate (one per name, chosen by SNI, with a default), the oldest version it
 * accepts, and the protocols it agrees to by ALPN. Every `with...()` returns a changed copy.
 */
final class ServerTlsContext
{
    private ?Certificate $defaultCertificate = null;

    /** @var array<string, Certificate> by the name a client asks for */
    private array $certificates = [];

    private TlsVersion $minimumVersion = TlsVersion::V1_2;

    /** @var list<string> */
    private array $protocols = [];

    public function withDefaultCertificate(Certificate $certificate): self
    {
        $clone = clone $this;
        $clone->defaultCertificate = $certificate;

        return $clone;
    }

    public function getDefaultCertificate(): ?Certificate
    {
        return $this->defaultCertificate;
    }

    /** @param array<string, Certificate> $certificates by the name (SNI) a client asks for */
    public function withCertificates(array $certificates): self
    {
        $clone = clone $this;
        $clone->certificates = $certificates;

        return $clone;
    }

    /** @return array<string, Certificate> */
    public function getCertificates(): array
    {
        return $this->certificates;
    }

    public function withMinimumVersion(TlsVersion $version): self
    {
        $clone = clone $this;
        $clone->minimumVersion = $version;

        return $clone;
    }

    public function getMinimumVersion(): TlsVersion
    {
        return $this->minimumVersion;
    }

    /** @param list<string> $protocols agreed to by ALPN, in the server's order of preference */
    public function withApplicationLayerProtocols(array $protocols): self
    {
        $clone = clone $this;
        $clone->protocols = $protocols;

        return $clone;
    }

    /** @return list<string> */
    public function getApplicationLayerProtocols(): array
    {
        return $this->protocols;
    }

    /** @return array<string, mixed> the `ssl` stream context options */
    public function toStreamOptions(): array
    {
        $options = [
            'crypto_method' => $this->minimumVersion->methods(true),
            'honor_cipher_order' => true,
            'disable_compression' => true,
            'verify_peer' => false,
            'SNI_enabled' => true,
        ];
        if ($this->defaultCertificate !== null) {
            $options = [...$options, ...$this->defaultCertificate->toStreamOptions()];
        }
        if ($this->certificates !== []) {
            $options['SNI_server_certs'] = array_map(static fn(Certificate $certificate): array => $certificate->toStreamOptions(), $this->certificates);
        }
        if ($this->protocols !== []) {
            $options['alpn_protocols'] = implode(',', $this->protocols);
        }

        return $options;
    }
}
