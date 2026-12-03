# Tier 3 library: TLS, DNS, compression, crypto, paths and URLs

Plan P8.1. What each piece guarantees, its limits, and where it differs from the Amp library under it. The HTTP server and client are in `http.md`, WebSocket in `websocket.md`.

## TLS (`Raphp\Network\Tls`, `SelfSignedCertificate`)

The contexts are Amp's own (`ServerTlsContext`, `ClientTlsContext`, O13); `Tls` builds them with checks and defaults.

```php
$certificate = SelfSignedCertificate::create('/run/myapp/tls');                    // or a real one
$server->expose('127.0.0.1:8443', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));

$client = new HttpClient();                                                          // public sites: the system's CAs
$private = new HttpClient(tls: Tls::client('/etc/myapp/ca.pem'));                    // a private CA, or the self-signed certificate
$socket = (new AmpNetwork())->connect('tcp://db.internal:5433', tls: Tls::client($caFile));
```

| Where | How |
|---|---|
| `HttpServer::expose($address, $tls)` | HTTPS on that address, and `wss://` for its WebSocket endpoints |
| `HttpClient(limits, $tls)`, `WebSocketConnector(limits, timeout, $tls)` | the authorities trusted for `https://` and `wss://`; the system's when null |
| `Network::connect($uri, timeout, cancellation, $tls)` | a TLS connection, handshake done and peer verified when it returns |
| `Network::listen($uri, backlog, $tls)` | each accepted socket is ready for TLS: call its `setupTls()` (with a timeout) before reading, as Amp has it |

- **Checked when made:** `Tls::server()` reads the certificate and key, parses both and checks that the key belongs to the certificate; a missing file, a file that is not PEM, a wrong passphrase or a key of another certificate is a `NetworkException` that names the file, at start, not at the first handshake. `Tls::client($caFile)` checks the CA file can be read. OpenSSL's error queue is emptied, so an old error cannot appear in a later message.
- **Verification is always on:** the peer's certificate against the CA file, and its name against the host connected to (an IP address against the certificate's IP entries). `Network::connect` takes the name from a `tcp://` address unless the context names one; a `unix://` address needs the context to name it.
- **TLS 1.2 at least**, both ways (Amp's default, kept).
- **The system's authorities (F86):** the standalone PHP's OpenSSL looks only in `/etc/ssl/cert.pem`, which CentOS and Debian do not have, so a public HTTPS site would fail to verify from the binary. `Tls::systemCaFile()` takes `SSL_CERT_FILE` when it names a readable file, otherwise the first readable bundle of `Tls::CA_BUNDLES` (the list Go uses: Debian, Fedora/RHEL, openSUSE, OpenELEC, CentOS 7, Alpine). None found: OpenSSL's default applies.
- **The handshake is bounded:** `Network::connect`'s timeout covers resolving, connecting and the handshake. Amp's own `connectTls()` gives the handshake no limit, so a peer that accepts and stays silent would hold the caller for ever. Measured: a silent peer and a 0.3 s timeout fail after 0.3 s with "the TLS handshake took longer than 0.3 s".
- **`SelfSignedCertificate::create($directory, $names, $days)`:** ECDSA P-256, an end-entity certificate for TLS servers (`CA:FALSE`, `serverAuth`), each name a subject alternative name (`localhost`, `*.app.internal`, an IPv4 or IPv6 address as an IP entry); 1 to 825 days (30 by default). Writes `certificate.pem` and `key.pem` with mode 0600, each written in full under a 077 umask and renamed into place. Names are checked strictly before they reach OpenSSL's configuration (a comma or a line break would add entries). Needs no `openssl` command: ext-openssl does it, so it works in the CentOS 7 container.

## DNS (`Raphp\Network\Dns`, `Network::resolve()`)

Names are resolved by amphp/dns without blocking: the hosts file first, then UDP (TCP for long answers) to the nameservers of `/etc/resolv.conf`, answers cached for their TTL. `Network::resolve($name, $timeout, $cancellation)` returns the IPv4 and IPv6 addresses (an IP address is returned as it is); a name with no address, a name that is not valid, or no answer within the timeout is a `NetworkException` naming the name (`no answer within 0.2 s`); cancelling throws Amp's `CancelledException`.

- **No blocking fallback (F87):** Amp's resolver, when `resolv.conf` is missing or names no nameserver, marks its configuration as failed and from then on resolves every name through PHP's blocking `gethostbynamel()`, for the life of the process, without the hosts file. That happens in a container without a network (CentOS 7 with `--network=none` has no `resolv.conf`) and on minimal images. Raphp's resolver does what glibc does instead: it asks `127.0.0.1:53` and still reads the hosts file. A usable `resolv.conf` is taken as it is.
- **Installed once per event loop** by the classes that connect (`AmpNetwork`, `HttpClient`, `WebSocketConnector`) as Amp's resolver (`Amp\Dns\dnsResolver()`), so every Amp connection uses it. A resolver of your own set afterwards with `Amp\Dns\dnsResolver($yours)` stays.
- Measured with a nameserver of the test's own that answers after 300 ms: the loop's longest pause between 1 ms ticks stayed under 50 ms, for `resolve()` and for a `connect()` by name.

## Compression (`Raphp\Stream\CompressingStream`, `DecompressingStream`)

Readable streams over ext-zlib, in three formats (`CompressionFormat::Gzip`, `Zlib` for HTTP `deflate`, `Raw`).

```php
pipe(new CompressingStream($file), $socket);                                   // gzip, level 6
$body = new DecompressingStream($request->getBody(), maxBytes: 64 * 1024 * 1024);
```

- **Compressing:** memory stays at one source chunk and zlib's state. By default zlib decides when to emit (best ratio); `flushEachChunk: true` emits each chunk as soon as it is read, for a live feed. Level -1 (zlib's 6) to 9.
- **Decompressing, safe for data from anyone:**
  - **bounded memory:** input goes to zlib 1 KiB at a time, so one read gives about 1 MiB at most (measured: 1,032 KiB). Amp's `DecompressingReadableStream` inflates a whole source chunk at once: 65 KB of gzip became one 64 MiB read and 129 MiB of memory (F88);
  - **a limit on the total**, required: past `maxBytes` of output the read fails ("the data is larger than N bytes once decompressed"); nothing beyond the limit is handed out (by more than one read);
  - **whole, single streams only:** data cut short, corrupt data, or anything after the end marker is an error. Amp's stream returns what it got and reports a clean end (measured: half a gzip file gave 51,871 of 120,000 bytes, no error: F88). Concatenated gzip members (`cat a.gz b.gz`) count as data after the end.
  - Every failure is a `CompressionException` (an Amp `StreamException`) and closes the stream and its source.
- Measured (P8.1): 64 MiB through both, compressed (to 32.3 MiB) and decompressed in one pass: **peak memory growth 0.73 MiB**, 1.46 s (the test allows 4 MiB). A "bomb" of 65,250 bytes (64 MiB of zeros) against a 16 MiB limit: refused after 15.1 MiB handed out, largest read 1,032 KiB, peak growth 2.14 MiB.

## Crypto (`Raphp\Crypto\Crypto`)

Static helpers over ext-sodium, one safe choice each. Every key is 32 bytes (`Crypto::newKey()` or `deriveKey()`); another length is an `InvalidArgumentException`.

| Helper | What |
|---|---|
| `randomBytes($n)`, `randomToken($bytes = 32)` | the system's CSPRNG; a token is URL-safe base64 without padding (43 characters for 32 bytes), at least 16 bytes |
| `hash($data, $length = 32)` | BLAKE2b, raw bytes, 16 to 64 bytes. Not for passwords: `password_hash()` is |
| `mac($key, $data)`, `verifyMac($key, $data, $mac)` | keyed BLAKE2b, 32 bytes; checked in constant time |
| `equals($known, $given)` | constant-time comparison |
| `seal($key, $plaintext, $context)`, `open($key, $sealed, $context)` | XChaCha20-Poly1305 with a random 24-byte nonce; 41 bytes added (a version byte, the nonce, the tag). The context is authenticated, not stored: data sealed for `"session"` does not open as `"invite"`. Anything wrong (another key or context, a changed or missing byte, not sealed data) is one `CryptoException`, "the sealed data cannot be opened" |
| `deriveKey($key, $purpose)` | keyed BLAKE2b of the purpose: one configured key, separate keys per use |

## Paths (`Raphp\Filesystem\Path`) and URLs (`Raphp\Http\Url`)

- `Path::normalize`, `join`, `isAbsolute`, `relative`: POSIX, pure string work (nothing looked up on disk; `..` resolved by the text, links not followed). A later absolute part of `join` does not restart from the root.
- **`Path::within($root, $untrusted)`** for a path from outside (a URL, an archive entry, a message): joined to the root and kept inside it; `..` that leaves the root and a NUL byte are refused (`InvalidArgumentException`); a leading `/` is relative to the root. Lexical: a symbolic link inside the root can still lead out, so check the `realpath()` too where links matter.
- `Url::resolve($base, $reference)` (RFC 3986 section 5), `Url::withQuery($url, $parameters)` (replaces each named parameter, null removes it, RFC 3986 escaping), `Url::origin($url)` (as a browser sends `Origin`; null for `file:`), over league/uri. An invalid URL is an `InvalidArgumentException`.
