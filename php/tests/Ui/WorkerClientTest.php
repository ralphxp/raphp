<?php

declare(strict_types=1);

namespace Raphp\Tests\Ui;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Raphp\Process\ChannelFactory;
use Raphp\Process\ProcessSpawner;
use Raphp\Process\SelfCommand;
use Raphp\Supervisor\Supervisor;
use Raphp\Supervisor\WorkerDefinition;
use Raphp\Tests\Support\AsyncTestCase;
use Raphp\Tests\Support\WorkerFixture;
use Raphp\Ui\WorkerClient;

/** The worker client (plan P4.6) against a real worker process. */
#[Group('slow')]
final class WorkerClientTest extends AsyncTestCase
{
    public function testACallReturnsTheResultAndHandsEachProgressReportsFieldsOver(): void
    {
        $supervisor = new Supervisor(new ProcessSpawner(new ChannelFactory(), new NullLogger()), new NullLogger());
        $supervisor->register(new WorkerDefinition('main', (new SelfCommand())->resolve(WorkerFixture::script('worker.php'))));
        $supervisor->start();
        try {
            $client = new WorkerClient($supervisor, 'main');
            $supervisor->awaitReady('main');
            $reports = [];

            $result = $client->call('count', ['steps' => 3, 'pause' => 0.001], onProgress: static function (array $fields) use (&$reports): void {
                $reports[] = $fields;
            });
            $silent = $client->call('count', ['steps' => 2, 'pause' => 0.001]);

            self::assertSame(3, $result);
            self::assertSame(2, $silent, 'no progress callback is fine');
            self::assertSame([['done' => 1, 'total' => 3], ['done' => 2, 'total' => 3], ['done' => 3, 'total' => 3]], $reports);
            self::assertSame('main', $client->worker());

            $this->expectException(InvalidArgumentException::class);
            new WorkerClient($supervisor, 'nobody')->call('count');
        } finally {
            $supervisor->stop();
        }
    }
}
