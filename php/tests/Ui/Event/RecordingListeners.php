<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui\Event;

use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;

/** A PSR-14 dispatcher that records every event; it can also fail like a broken listener. */
final class RecordingListeners implements EventDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function __construct(private readonly bool $failing = false) {}

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        if ($this->failing) {
            throw new RuntimeException('the listener is broken');
        }

        return $event;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    public function of(string $class): array
    {
        return array_values(array_filter($this->events, static fn(object $event): bool => $event instanceof $class));
    }
}
