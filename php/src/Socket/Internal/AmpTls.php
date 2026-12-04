<?php

declare(strict_types=1);

namespace Raphp\Socket\Internal;

use Raphp\Socket\Certificate;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\ServerTlsContext;
use Raphp\Socket\TlsVersion;

/**
 * Raphp's TLS contexts as Amp's, for the Amp packages that still make their own sockets: the HTTP server until P10.4,
 * the WebSocket client until P10.7, the HTTP client until P10.9.
 *
 * @internal
 */
final class AmpTls
{
    public static function client(ClientTlsContext $tls): \Amp\Socket\ClientTlsContext
    {
        $amp = (new \Amp\Socket\ClientTlsContext($tls->getPeerName()))
            ->withCaFile($tls->getCaFile())
            ->withCaPath($tls->getCaPath())
            ->withMinimumVersion($tls->getMinimumVersion() === TlsVersion::V1_3 ? \Amp\Socket\ClientTlsContext::TLSv1_3 : \Amp\Socket\ClientTlsContext::TLSv1_2)
            ->withApplicationLayerProtocols($tls->getApplicationLayerProtocols())
            ->withCertificate($tls->getCertificate() === null ? null : self::certificate($tls->getCertificate()));

        return $tls->hasPeerVerification() ? $amp : $amp->withoutPeerVerification();
    }

    public static function server(ServerTlsContext $tls): \Amp\Socket\ServerTlsContext
    {
        $default = $tls->getDefaultCertificate();

        return (new \Amp\Socket\ServerTlsContext())
            ->withDefaultCertificate($default === null ? null : self::certificate($default))
            ->withCertificates(array_map(self::certificate(...), $tls->getCertificates()))
            ->withMinimumVersion($tls->getMinimumVersion() === TlsVersion::V1_3 ? \Amp\Socket\ServerTlsContext::TLSv1_3 : \Amp\Socket\ServerTlsContext::TLSv1_2)
            ->withApplicationLayerProtocols($tls->getApplicationLayerProtocols());
    }

    private static function certificate(Certificate $certificate): \Amp\Socket\Certificate
    {
        return new \Amp\Socket\Certificate($certificate->getCertFile(), $certificate->getKeyFile(), $certificate->getPassphrase());
    }
}
