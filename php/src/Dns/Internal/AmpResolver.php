<?php

declare(strict_types=1);

namespace Raphp\Dns\Internal;

use Raphp\Async\Internal\AmpBridge;
use Raphp\Dns\DnsException;
use Raphp\Dns\Record;
use Raphp\Dns\RecordType;
use Raphp\Dns\Resolver;

/**
 * Raphp's resolver as Amp's, installed as Amp's global resolver so that Amp's HTTP and WebSocket clients resolve
 * through it until P10.7 and P10.9 replace them. Only address lookups are offered.
 *
 * @internal
 */
final readonly class AmpResolver implements \Amp\Dns\DnsResolver
{
    public function __construct(private Resolver $resolver) {}

    public function resolve(string $name, ?int $typeRestriction = null, ?\Amp\Cancellation $cancellation = null): array
    {
        $type = $typeRestriction === null ? null : (RecordType::tryFrom($typeRestriction) ?? throw new DnsException('only A and AAAA records are resolved'));

        return array_map(self::record(...), $this->resolver->resolve($name, $type, AmpBridge::optional($cancellation)));
    }

    public function query(string $name, int $type, ?\Amp\Cancellation $cancellation = null): array
    {
        return $this->resolve($name, $type, $cancellation);
    }

    private static function record(Record $record): \Amp\Dns\DnsRecord
    {
        return new \Amp\Dns\DnsRecord($record->value, $record->type->value, $record->ttl);
    }
}
