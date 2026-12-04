<?php

declare(strict_types=1);

namespace Raphp\Network;

use Raphp\Error\Text;
use Raphp\Socket\Certificate;
use Raphp\Socket\ClientTlsContext;
use Raphp\Socket\ServerTlsContext;

/**
 * TLS settings for Raphp's servers and clients (plan P8.1), as Amp's own contexts (O13): `ServerTlsContext` for
 * {@see \Raphp\Http\HttpServer::expose()} and {@see Network::listen()}, `ClientTlsContext` for the HTTP client, the
 * WebSocket connector and {@see Network::connect()}. What these add over building Amp's contexts by hand:
 *
 * - a certificate and key are checked when the context is made (readable, parsed, belonging together), so a wrong path
 *   fails at start with a message that names the file, not later at the first handshake;
 * - a client trusts the system's certificate authorities wherever this Linux keeps them: the standalone PHP's OpenSSL
 *   looks only in `/etc/ssl/cert.pem`, which CentOS and Debian do not have (F86), so the bundle is looked for in the
 *   places the distributions use ({@see self::CA_BUNDLES}).
 *
 * TLS 1.2 is the oldest version accepted, both ways (Amp's default, kept). Peer and name verification stay on: a
 * client that must trust a private or self-signed certificate passes that certificate (or its authority) as the CA file.
 */
final class Tls
{
    /**
     * Where Linux distributions keep the bundle of trusted authorities, in the order tried (the list of Go's
     * `crypto/x509`). `SSL_CERT_FILE`, when set, comes first.
     */
    public const array CA_BUNDLES = [
        '/etc/ssl/certs/ca-certificates.crt',                  // Debian, Ubuntu, Arch, Gentoo
        '/etc/pki/tls/certs/ca-bundle.crt',                    // Fedora, RHEL, CentOS
        '/etc/ssl/ca-bundle.pem',                              // openSUSE
        '/etc/pki/tls/cacert.pem',                             // OpenELEC
        '/etc/pki/ca-trust/extracted/pem/tls-ca-bundle.pem',   // CentOS and RHEL 7
        '/etc/ssl/cert.pem',                                   // Alpine
    ];

    private function __construct() {}

    /**
     * A server's TLS: one certificate (with its chain, if any, after it in the same file) and its private key.
     *
     * @param string $certificateFile PEM; may hold the key too, when `$keyFile` is null
     *
     * @throws NetworkException when a file cannot be read, is not PEM, or the key does not belong to the certificate
     */
    public static function server(string $certificateFile, ?string $keyFile = null, ?string $passphrase = null): ServerTlsContext
    {
        $keyFile ??= $certificateFile;
        $certificate = @openssl_x509_read(self::read($certificateFile, 'certificate'));
        if ($certificate === false) {
            throw new NetworkException('the TLS certificate ' . self::shown($certificateFile) . ' is not a PEM certificate' . self::opensslErrors());
        }
        $key = @openssl_pkey_get_private(self::read($keyFile, 'key'), $passphrase);
        if ($key === false) {
            throw new NetworkException('the TLS key ' . self::shown($keyFile) . ' is not a PEM private key, or the passphrase is wrong' . self::opensslErrors());
        }
        if (!openssl_x509_check_private_key($certificate, $key)) {
            throw new NetworkException('the TLS key ' . self::shown($keyFile) . ' does not belong to the certificate ' . self::shown($certificateFile) . self::opensslErrors());
        }

        return (new ServerTlsContext())->withDefaultCertificate(new Certificate($certificateFile, $keyFile, $passphrase));
    }

    /**
     * A client's TLS: the peer's certificate and name are verified against `$caFile` when given (a private authority,
     * or a self-signed certificate itself), otherwise against the system's authorities ({@see self::systemCaFile()}).
     * The name checked is the host of the address connected to.
     *
     * @throws NetworkException when `$caFile` cannot be read
     */
    public static function client(?string $caFile = null): ClientTlsContext
    {
        if ($caFile !== null) {
            self::read($caFile, 'CA file');
        }

        return (new ClientTlsContext(''))->withCaFile($caFile ?? self::systemCaFile());
    }

    /**
     * The bundle of the system's trusted authorities: `SSL_CERT_FILE` when it names a readable file, otherwise the first
     * readable one of {@see self::CA_BUNDLES}. Null when there is none: OpenSSL's own default applies, and a public
     * server's certificate will probably fail to verify.
     */
    public static function systemCaFile(): ?string
    {
        $fromEnvironment = getenv('SSL_CERT_FILE');
        $candidates = is_string($fromEnvironment) && $fromEnvironment !== '' ? [$fromEnvironment, ...self::CA_BUNDLES] : self::CA_BUNDLES;
        foreach ($candidates as $file) {
            if (is_file($file) && is_readable($file)) {
                return $file;
            }
        }

        return null;
    }

    /** @throws NetworkException */
    private static function read(string $file, string $what): string
    {
        $content = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
        if ($content === false || $content === '') {
            throw new NetworkException("the TLS {$what} " . self::shown($file) . ' cannot be read (missing, empty or not readable)');
        }

        return $content;
    }

    /** What OpenSSL said, drained from its error queue (which would otherwise leak into a later, unrelated message). */
    private static function opensslErrors(): string
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors === [] ? '' : ' (' . Text::truncate(implode('; ', $errors), 300) . ')';
    }

    private static function shown(string $file): string
    {
        return '"' . Text::truncate(addcslashes($file, "\0..\37\177\""), 200) . '"';
    }
}
