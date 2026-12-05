<?php

declare(strict_types=1);

namespace Raphp\Runtime\Libc;

use FFI;
use FFI\Exception as FfiException;
use Revolt\EventLoop;

/**
 * Asks the kernel to send this process a signal when its parent dies, with `prctl(PR_SET_PDEATHSIG)`
 * (FRAMEWORK 5.6). It works even when the parent is killed with SIGKILL and runs no cleanup.
 *
 * This lives in the runtime's own libc namespace and does not use the UI package, so a headless
 * worker never loads the shim. It needs ext-ffi and a loadable `libc.so.6` (a glibc system).
 *
 * macOS has no such request (plan P10.13): the worker watches its parent with `kqueue` (`EVFILT_PROC`, `NOTE_EXIT`)
 * on its event loop and sends itself the signal when the parent ends; without `kqueue` it looks at its parent pid
 * once a second. Both watchers are unreferenced, so they never keep the loop alive. On Windows it does nothing: the
 * master puts each worker in a job object that ends it with the master (`Process\Internal\WindowsJob`).
 */
final class ParentDeathSignal
{
    private const int PR_SET_PDEATHSIG = 1;

    private ?FFI $libc = null;

    /**
     * @param int $signal the signal to receive when the parent dies; SIGTERM unless told otherwise
     *
     * @throws LibcException when FFI or libc is not available, or the call fails
     */
    public function arm(int $signal = 15): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            self::watchParent(posix_getppid(), $signal);

            return;
        }
        $libc = $this->libc();

        if ($libc->prctl(self::PR_SET_PDEATHSIG, $signal, 0, 0, 0) !== 0) {
            throw new LibcException('prctl(PR_SET_PDEATHSIG) failed');
        }
    }

    /**
     * @throws LibcException
     */
    private function libc(): FFI
    {
        if ($this->libc !== null) {
            return $this->libc;
        }

        if (!extension_loaded('ffi')) {
            throw new LibcException('ext-ffi is required to arm the parent-death signal');
        }

        try {
            $this->libc = FFI::cdef('int prctl(int option, unsigned long arg2, unsigned long arg3, unsigned long arg4, unsigned long arg5);', 'libc.so.6');
        } catch (FfiException $exception) {
            throw new LibcException('libc.so.6 could not be loaded: ' . $exception->getMessage(), 0, $exception);
        }

        return $this->libc;
    }

    private static function watchParent(int $parent, int $signal): void
    {
        $end = static function () use ($signal): void {
            posix_kill(\Raphp\Process\Internal\Pid::current(), $signal);
        };
        if ($parent <= 1) {
            $end(); // already an orphan

            return;
        }
        try {
            $c = FFI::cdef(<<<'C'
                struct kevent { uintptr_t ident; int16_t filter; uint16_t flags; uint32_t fflags; intptr_t data; void *udata; };
                int kqueue(void);
                int kevent(int kq, const struct kevent *changes, int nchanges, struct kevent *events, int nevents, const void *timeout);
                int close(int fd);
                C);
            $kq = $c->kqueue();
            if (!is_int($kq) || $kq < 0) {
                throw new LibcException('kqueue failed');
            }
            $event = $c->new('struct kevent');
            $event->ident = $parent;
            $event->filter = -5;          // EVFILT_PROC
            $event->flags = 0x0001 | 0x0010; // EV_ADD | EV_ONESHOT
            $event->fflags = 0x80000000;  // NOTE_EXIT
            if ($c->kevent($kq, FFI::addr($event), 1, null, 0, null) !== 0) {
                $c->close($kq);
                $end(); // the parent is gone already (ESRCH)

                return;
            }
            $stream = @fopen("php://fd/{$kq}", 'r');
            $c->close($kq); // php://fd keeps a duplicate
            if ($stream === false) {
                throw new LibcException('the kqueue cannot be watched');
            }
            // the callback holds the stream (and the library), so they live as long as the watch
            EventLoop::unreference(EventLoop::onReadable($stream, static function (string $id) use ($end, $stream, $c): void {
                EventLoop::cancel($id);
                fclose($stream);
                unset($c);
                $end();
            }));
        } catch (FfiException|LibcException) {
            // without kqueue: look once a second
            EventLoop::unreference(EventLoop::repeat(1.0, static function (string $id) use ($parent, $end): void {
                if (posix_getppid() !== $parent) {
                    EventLoop::cancel($id);
                    $end();
                }
            }));
        }
    }
}
