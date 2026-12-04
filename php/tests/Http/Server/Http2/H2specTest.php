<?php

declare(strict_types=1);

namespace Raphp\Tests\Http\Server\Http2;

use PHPUnit\Framework\Attributes\Group;
use Psr\Log\NullLogger;
use Raphp\Http\Server\ClosureRequestHandler;
use Raphp\Http\Server\Response;
use Raphp\Http\Server\Server;
use Raphp\Network\SelfSignedCertificate;
use Raphp\Network\Tls;
use Raphp\Process\CommandException;
use Raphp\Process\ProcessRunner;
use Raphp\Tests\Support\AsyncTestCase;

/**
 * h2spec (plan P10.6d), the HTTP/2 conformance suite, against Raphp's server over TLS: all of it must pass. Needs
 * `h2spec` in PATH or `~/.local/bin` (it is a test tool, not a dependency); skipped without it.
 *
 * In the clear, one case is answered differently on purpose: an invalid preface there gets HTTP/1.1's 400, as the
 * server cannot know the client meant HTTP/2; over TLS, ALPN said so, and it gets GOAWAY.
 */
#[Group('slow')]
final class H2specTest extends AsyncTestCase
{
    public function testEveryCaseOfH2specPassesOverTls(): void
    {
        $h2spec = null;
        foreach ([...explode(PATH_SEPARATOR, (string) getenv('PATH')), getenv('HOME') . '/.local/bin'] as $dir) {
            if ($dir !== '' && is_executable("{$dir}/h2spec")) {
                $h2spec = "{$dir}/h2spec";
            }
        }
        if ($h2spec === null) {
            self::markTestSkipped('h2spec is not installed');
        }
        $directory = sys_get_temp_dir() . '/raphp-h2spec-' . bin2hex(random_bytes(4));
        mkdir($directory);
        $server = new Server(new NullLogger());
        try {
            $certificate = SelfSignedCertificate::create($directory);
            $server->expose('tcp://127.0.0.1:0', Tls::server($certificate->getCertFile(), $certificate->getKeyFile()));
            $server->start(new ClosureRequestHandler(static fn(): Response => new Response(200, ['content-type' => 'text/plain'], 'hello')));
            $port = (string) $server->getAddresses()[0];
            $port = substr($port, (int) strrpos($port, ':') + 1);

            try {
                $result = (new ProcessRunner())->run([$h2spec, '-h', '127.0.0.1', '-p', $port, '-t', '-k', '-o', '2'], timeout: 120.0);
            } catch (CommandException $error) {
                self::fail($error->getMessage());
            }

            self::assertMatchesRegularExpression('/(\d+) tests, \1 passed, 0 skipped, 0 failed/', $result->stdout, $result->stdout);
        } finally {
            $server->stop(0.2);
            $files = glob("{$directory}/*");
            array_map('unlink', $files === false ? [] : $files);
            rmdir($directory);
        }
    }
}
