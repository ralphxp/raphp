# `Raphp\Dns`

Generated from the code; do not edit by hand ([index](README.md)).

## ConfigLoader

`interface Raphp\Dns\ConfigLoader`

Finds the DNS configuration: the system's, or one given.

### ConfigLoader::load()

```php
abstract public function load(): Raphp\Dns\DnsConfig
```

## DnsConfig

`final readonly class Raphp\Dns\DnsConfig`

Where and how to resolve: the nameservers (`ip:port`, `[ipv6]:port`), the hosts file's names, the search domains
for short names, and the time and attempts allowed per nameserver (as `resolv.conf` has them).

### DnsConfig::__construct()

```php
public function __construct(
    public array $nameservers,
    public array $hosts = [],
    public array $search = [],
    public float $timeout = 3.0,
    public int $attempts = 2,
    public int $ndots = 1,
)
```

- `@param` list<string> $nameservers
- `@param` array<string, list<string>> $hosts lowercase name => its addresses, in the file's order
- `@param` list<string> $search
- `@param` float $timeout seconds to wait for one nameserver's answer
- `@param` int $attempts rounds over all the nameservers
- `@param` int $ndots a name with fewer dots tries the search domains first

## DnsException

`class Raphp\Dns\DnsException` extends `Amp\Dns\DnsException`

A name could not be resolved: it is not a valid name, has no address, or the nameservers failed. Extends Amp's, so
Amp's clients, which resolve through Raphp's resolver until they are replaced (plan P10.3c), handle it as theirs.

## DnsTimeoutException

`final class Raphp\Dns\DnsTimeoutException` extends `Raphp\Dns\DnsException`

No nameserver answered within the configured time and attempts.

## HostsFile

`final class Raphp\Dns\HostsFile`

The hosts file: `/etc/hosts`, or `%SystemRoot%\System32\drivers\etc\hosts` on Windows.

### HostsFile::path()

```php
public static function path(): string
```

### HostsFile::load()

```php
public static function load(?string $path = NULL): array
```

Reads a hosts file; a missing or unreadable one has no names.

- `@return` array<string, list<string>> lowercase name => its addresses, in the file's order

### HostsFile::parse()

```php
public static function parse(string $content): array
```

- `@return` array<string, list<string>>

## Record

`final readonly class Raphp\Dns\Record`

An address a name resolves to, and how many seconds it may be kept.

### Record::__construct()

```php
public function __construct(public string $value, public Raphp\Dns\RecordType $type, public int $ttl)
```

## RecordType

`enum Raphp\Dns\RecordType`: `int`

The address record types the resolver asks for.

Cases:

- `A = 1`
- `AAAA = 28`

### RecordType::of()

```php
public static function of(string $ip): Raphp\Dns\RecordType
```

## ResolvConfLoader

`final readonly class Raphp\Dns\ResolvConfLoader` implements `Raphp\Dns\ConfigLoader`

The system configuration on Linux, macOS and the BSDs: `resolv.conf` (`nameserver`, `search` or `domain`, and the
`timeout:`, `attempts:` and `ndots:` options) and the hosts file. With no usable `resolv.conf` it asks 127.0.0.1:53,
as the C library does, and never falls back to a blocking lookup (F87).

Constants:

- `FALLBACK = '127.0.0.1:53'`

### ResolvConfLoader::__construct()

```php
public function __construct(private string $path = '/etc/resolv.conf', private ?string $hostsPath = NULL)
```

### ResolvConfLoader::load()

```php
public function load(): Raphp\Dns\DnsConfig
```

### ResolvConfLoader::parse()

```php
public static function parse(string $content, array $hosts = []): Raphp\Dns\DnsConfig
```

- `@param` array<string, list<string>> $hosts

## Resolver

`final class Raphp\Dns\Resolver`

Resolves names to addresses without ever blocking the event loop: the hosts file first, then the nameservers over
UDP (TCP when an answer is cut short), each asked in turn, for the configured time and attempts. Answers are kept for
their TTL (at most a day), a name that does not exist for 10 seconds; callers asking the same question at once share
one lookup. An IP address is its own answer.

Constants:

- `NEGATIVE_TTL = 10`: How long a name that does not exist is remembered.

### Resolver::__construct()

```php
public function __construct(private readonly Raphp\Dns\ConfigLoader $loader = new \Raphp\Dns\SystemConfigLoader())
```

### Resolver::resolve()

```php
public function resolve(
    string $name,
    ?Raphp\Dns\RecordType $type = NULL,
    ?Raphp\Async\Cancellation $cancellation = NULL,
): array
```

The name's addresses: IPv4 first, then IPv6 (or only the type asked for).

- `@return` non-empty-list<Record>
- `@throws` DnsException when the name is not valid, has no address, or no nameserver answered
- `@throws` CancelledException when the cancellation is requested first

### Resolver::reset()

```php
public function reset(): void
```

Forgets every answer kept, and reads the configuration again at the next lookup.

## StaticConfigLoader

`final readonly class Raphp\Dns\StaticConfigLoader` implements `Raphp\Dns\ConfigLoader`

A configuration given, not read from the system: for tests, or a server that names its own nameservers.

### StaticConfigLoader::__construct()

```php
public function __construct(private Raphp\Dns\DnsConfig $config)
```

### StaticConfigLoader::load()

```php
public function load(): Raphp\Dns\DnsConfig
```

## SystemConfigLoader

`final readonly class Raphp\Dns\SystemConfigLoader` implements `Raphp\Dns\ConfigLoader`

The configuration of the system PHP runs on: `WindowsConfigLoader` on Windows, `ResolvConfLoader` elsewhere.

### SystemConfigLoader::load()

```php
public function load(): Raphp\Dns\DnsConfig
```

## WindowsConfigLoader

`final readonly class Raphp\Dns\WindowsConfigLoader` implements `Raphp\Dns\ConfigLoader`

The system configuration on Windows: the nameservers of the network adapters, as PowerShell reports them, and the
hosts file. The query runs once, the first time a name is resolved (see `self::powershell()` on blocking).

### WindowsConfigLoader::__construct()

```php
public function __construct(?Closure $query = NULL, private ?string $hostsPath = NULL)
```

- `@param` ?Closure(): string $query gives the nameservers, one address per line (the default asks PowerShell)

### WindowsConfigLoader::load()

```php
public function load(): Raphp\Dns\DnsConfig
```

### WindowsConfigLoader::parse()

```php
public static function parse(string $output, array $hosts = []): Raphp\Dns\DnsConfig
```

- `@param` array<string, list<string>> $hosts
