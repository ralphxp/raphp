<?php

declare(strict_types=1);

namespace Raphp\Socket;

/** A TLS handshake failed: the other side's certificate was refused, or it does not speak TLS as asked. */
final class TlsException extends SocketException {}
