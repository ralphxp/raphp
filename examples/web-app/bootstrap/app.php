<?php

/**
 * A small web site on Raphp (plan P9.8), in the application skeleton (P11.1): sign-up and login (passwords hashed in a
 * pool of workers), notes added through a validated form with CSRF protection, a message kept in the session, links
 * signed to expire, an API with bearer tokens, and a trace id on every request and log line.
 *
 *   vendor/bin/raphp serve --app=examples/web-app                       http://127.0.0.1:8080
 *   vendor/bin/raphp serve --app=examples/web-app --listen=HOST:PORT    (port 0 picks a free one)
 *   vendor/bin/raphp self-check --app=examples/web-app                  use the site over loopback, print a JSON report
 *
 * Signed links need a key: APP_KEY (32 bytes, base64url, as `Crypto::newKey()` gives), or one made at start, so
 * links stop working when the program restarts (as do the users and notes, which live in memory).
 */

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Raphp\Auth\SodiumPasswordHasher;
use Raphp\Core\App;
use Raphp\Core\App\AppWorker;
use Raphp\Core\App\Settings;
use Raphp\Core\Config\InvalidConfigException;
use Raphp\Crypto\Crypto;
use Raphp\Examples\WebApp\SelfCheck;
use Raphp\Http\ServerLimits;
use Raphp\Http\UrlSigner;
use Raphp\Rpc\HandlerRegistry;
use Raphp\Supervisor\RestartPolicy;

$app = App::configure(dirname(__DIR__))
    ->withWorkers(new AppWorker('passwords', static function (HandlerRegistry $handlers): void {
        (new SodiumPasswordHasher())->register($handlers);
    }, pool: 2, restart: new RestartPolicy(initialDelay: 0.2)))
    ->withServices([
        ServerLimits::class => new ServerLimits(bodyBytes: 64 * 1024),
        UrlSigner::class => static function (Settings $settings, LoggerInterface $logger): UrlSigner {
            $key = $settings->get('app.key');
            if (!is_string($key) || $key === '') {
                $logger->notice('no APP_KEY: a key was made for this run, so signed links stop working when it ends');

                return new UrlSigner([Crypto::newKey()]);
            }

            return new UrlSigner([sodium_base642bin($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)]);
        },
    ])
    ->withCommand('self-check', 'use the site over loopback, print a JSON report, exit 0 or 1', SelfCheck::command(...))
    ->create();

// A key that is given must be a good one: refused at start, before anything listens.
$key = $app->settings->get('app.key');
if (is_string($key) && $key !== '') {
    try {
        $good = strlen(sodium_base642bin($key, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)) === Crypto::KEY_BYTES;
    } catch (SodiumException) {
        $good = false;
    }
    if (!$good) {
        throw InvalidConfigException::because('APP_KEY', ["it is 32 bytes in base64url: make one with php -r 'echo sodium_bin2base64(random_bytes(32), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);'"]);
    }
}

return $app;
