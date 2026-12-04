<?php

declare(strict_types=1);

namespace Raphp\Socket;

/**
 * How a client speaks TLS: the name the server's certificate must carry (sent as SNI too), the authorities it trusts,
 * the oldest version it accepts, and the protocols it offers by ALPN. The peer is verified unless told otherwise.
 * Every `with...()` returns a changed copy.
 */
final class ClientTlsContext
{
    private bool $verifyPeer = true;

    private ?string $caFile = null;

    private ?string $caPath = null;

    private TlsVersion $minimumVersion = TlsVersion::V1_2;

    /** @var list<string> */
    private array $protocols = [];

    private ?Certificate $certificate = null;

    /** @param string $peerName the name to verify; '' to use the host of the address connected to */
    public function __construct(private string $peerName = '') {}

    public function withPeerName(string $peerName): self
    {
        $clone = clone $this;
        $clone->peerName = $peerName;

        return $clone;
    }

    public function getPeerName(): string
    {
        return $this->peerName;
    }

    /** Accepts any certificate. Only for tests and closed networks: anyone in the middle can read everything. */
    public function withoutPeerVerification(): self
    {
        $clone = clone $this;
        $clone->verifyPeer = false;

        return $clone;
    }

    public function hasPeerVerification(): bool
    {
        return $this->verifyPeer;
    }

    public function withCaFile(?string $caFile): self
    {
        $clone = clone $this;
        $clone->caFile = $caFile;

        return $clone;
    }

    public function getCaFile(): ?string
    {
        return $this->caFile;
    }

    public function withCaPath(?string $caPath): self
    {
        $clone = clone $this;
        $clone->caPath = $caPath;

        return $clone;
    }

    public function getCaPath(): ?string
    {
        return $this->caPath;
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

    /** @param list<string> $protocols offered by ALPN, most wanted first (`h2`, `http/1.1`) */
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

    /** A client certificate, for servers that ask for one. */
    public function withCertificate(?Certificate $certificate): self
    {
        $clone = clone $this;
        $clone->certificate = $certificate;

        return $clone;
    }

    public function getCertificate(): ?Certificate
    {
        return $this->certificate;
    }

    /** @return array<string, mixed> the `ssl` stream context options */
    public function toStreamOptions(): array
    {
        $options = [
            'peer_name' => $this->peerName,
            'verify_peer' => $this->verifyPeer,
            'verify_peer_name' => $this->verifyPeer,
            'allow_self_signed' => false,
            'SNI_enabled' => $this->peerName !== '' && filter_var($this->peerName, FILTER_VALIDATE_IP) === false,
            'disable_compression' => true,
            'crypto_method' => $this->minimumVersion->methods(false),
            'capture_peer_cert' => false,
        ];
        if ($this->caFile !== null) {
            $options['cafile'] = $this->caFile;
        }
        if ($this->caPath !== null) {
            $options['capath'] = $this->caPath;
        }
        if ($this->protocols !== []) {
            $options['alpn_protocols'] = implode(',', $this->protocols);
        }

        return $this->certificate === null ? $options : [...$options, ...$this->certificate->toStreamOptions()];
    }
}
