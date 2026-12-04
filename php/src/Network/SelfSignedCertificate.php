<?php

declare(strict_types=1);

namespace Raphp\Network;

use InvalidArgumentException;
use Raphp\Error\Text;
use Raphp\Socket\Certificate;

/**
 * Makes a self-signed certificate for local use (plan P8.1): development, tests, a service on a private network. No
 * `openssl` command is needed (a minimal system or the CentOS 7 container may lack one): ext-openssl, which the
 * standalone PHP carries, does it.
 *
 * ```php
 * $certificate = SelfSignedCertificate::create('/run/myapp/tls');
 * $server->expose('127.0.0.1:8443', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
 * $client = new HttpClient(tls: Tls::client($certificate->getCertFile()));   // trusts exactly this certificate
 * ```
 *
 * The key is ECDSA P-256; the certificate is an end-entity one (not a CA) for TLS servers, valid from now for `$days`,
 * with each name as a subject alternative name (an IP address as an IP entry). A browser will warn about it, as it
 * should; a Raphp client trusts it only when given it as its CA file.
 */
final class SelfSignedCertificate
{
    private function __construct() {}

    /**
     * Writes `certificate.pem` and `key.pem` (mode 0600) into `$directory`, which must exist, replacing any there.
     *
     * @param non-empty-list<string> $names host names (`localhost`, `app.internal`, `*.app.internal`) and IP addresses
     * @param int $days 1 to 825
     *
     * @throws InvalidArgumentException when a name is not a host name or an IP address, or `$days` is out of range
     * @throws NetworkException when the directory cannot be written, or OpenSSL fails
     */
    public static function create(string $directory, array $names = ['localhost', '127.0.0.1', '::1'], int $days = 30): Certificate
    {
        // 825 days: the longest validity TLS clients accept for a server certificate.
        if ($days < 1 || $days > 825) {
            throw new InvalidArgumentException("a certificate's validity is 1 to 825 days, not {$days}");
        }
        $alternatives = array_map(self::alternativeName(...), $names);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new NetworkException('cannot write a certificate into "' . Text::truncate($directory, 200) . '": not a writable directory');
        }

        // OpenSSL takes the extensions only from a configuration file; ours is the whole configuration, so the
        // system's (absent from the standalone PHP's view) is never read.
        $config = $directory . '/.openssl-' . bin2hex(random_bytes(6)) . '.cnf';
        $certificateFile = $directory . '/certificate.pem';
        $keyFile = $directory . '/key.pem';
        try {
            self::write($config, implode("\n", [
                '[req]',
                'distinguished_name = dn',
                '[dn]',
                '[server]',
                'subjectAltName = ' . implode(',', $alternatives),
                'basicConstraints = critical,CA:FALSE',
                'keyUsage = critical,digitalSignature',
                'extendedKeyUsage = serverAuth',
                'subjectKeyIdentifier = hash',
                '',
            ]));
            $options = [
                'config' => $config,
                'digest_alg' => 'sha256',
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
                'x509_extensions' => 'server',
            ];
            $key = openssl_pkey_new($options);
            if (!$key instanceof \OpenSSLAsymmetricKey) {
                throw self::failed('make a key');
            }
            $signer = $key;   // openssl_csr_new() takes the key by reference
            $request = openssl_csr_new(['commonName' => substr($names[0], 0, 64)], $signer, $options);
            if ($request === false || $request === true) {
                throw self::failed('make a signing request');
            }
            $certificate = openssl_csr_sign($request, null, $key, $days, $options, random_int(1, PHP_INT_MAX));
            if ($certificate === false || !openssl_x509_export($certificate, $certificatePem) || !is_string($certificatePem)) {
                throw self::failed('sign the certificate');
            }
            if (!openssl_pkey_export($key, $keyPem, null, $options) || !is_string($keyPem)) {
                throw self::failed('export the key');
            }
            self::write($keyFile, $keyPem);
            self::write($certificateFile, $certificatePem);
        } finally {
            @unlink($config);
        }

        return new Certificate($certificateFile, $keyFile);
    }

    /**
     * A name as OpenSSL's configuration takes it. Strict, since it is written into that configuration: a comma or a
     * line break would add entries of the caller's choosing.
     *
     * @throws InvalidArgumentException
     */
    private static function alternativeName(string $name): string
    {
        if (filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return 'IP:' . $name;
        }
        if (strlen($name) <= 253 && preg_match('/\A(\*\.)?[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\z/', $name) === 1) {
            return 'DNS:' . $name;
        }

        throw new InvalidArgumentException('"' . Text::truncate(addcslashes($name, "\0..\37\177\""), 100) . '" is neither a host name nor an IP address');
    }

    /**
     * Writes a new file under the umask 077, then renames it into place: the key is never readable by others, not
     * even for a moment, and a file already there (with whatever mode it had) is replaced, not rewritten.
     *
     * @throws NetworkException
     */
    private static function write(string $file, string $content): void
    {
        $temporary = $file . '.' . bin2hex(random_bytes(6));
        $mask = umask(0o077);
        try {
            $written = @file_put_contents($temporary, $content, LOCK_EX);
        } finally {
            umask($mask);
        }
        if ($written !== strlen($content) || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new NetworkException('cannot write "' . Text::truncate($file, 200) . '"');
        }
    }

    private static function failed(string $what): NetworkException
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return new NetworkException("OpenSSL could not {$what}" . ($errors === [] ? '' : ': ' . Text::truncate(implode('; ', $errors), 300)));
    }
}
