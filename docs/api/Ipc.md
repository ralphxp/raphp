# `Raphp\Ipc`

Generated from the code; do not edit by hand ([index](README.md)).

## Protocol

`final class Raphp\Ipc\Protocol`

Facts about the IPC protocol that both ends must agree on (FRAMEWORK 6.5).

Constants:

- `VERSION = 1`: The protocol version sent in `hello`. Breaking changes to the wire format bump it, and two ends with different versions refuse each other.
