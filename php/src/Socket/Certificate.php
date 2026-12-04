<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** A certificate and its private key, as PEM files (both in one file when no key file is given). */
final readonly class Certificate
{
    private string $keyFile;

    public function __construct(private string $certFile, ?string $keyFile = null, private ?string $passphrase = null)
    {
        $this->keyFile = $keyFile ?? $certFile;
    }

    public function getCertFile(): string
    {
        return $this->certFile;
    }

    public function getKeyFile(): string
    {
        return $this->keyFile;
    }

    public function getPassphrase(): ?string
    {
        return $this->passphrase;
    }

    /** @return array<string, string> the stream context options for this certificate */
    public function toStreamOptions(): array
    {
        $options = ['local_cert' => $this->certFile, 'local_pk' => $this->keyFile];
        if ($this->passphrase !== null) {
            $options['passphrase'] = $this->passphrase;
        }

        return $options;
    }
}
