# Security

## Reporting a flaw

Please do not open a public issue for a security flaw. Report it privately through GitHub: on the repository page,
open **Security**, then **Report a vulnerability** (GitHub's private vulnerability reporting). Only the maintainers
see the report.

Say what is affected (a version or commit), how to reproduce it, and what an attacker gains. A small script or a
request that shows it is the most useful thing you can send.

What happens next:

- You get an answer within 7 days saying whether the report is taken up.
- A fix is prepared in private and released as a patch version, with an advisory that names you unless you would
  rather not be named.
- Please keep the flaw to yourself until the fix is released, or for 90 days, whichever comes first.

## Supported versions

Raphp is in early development (0.x). Only the latest release gets security fixes; there are no back-ports to older
0.x versions.

## What counts

Anything that lets someone cross a boundary Raphp is meant to keep: request smuggling or parser confusion in the
HTTP and WebSocket servers, the HTTP client following something it should not, TLS checks that can be skipped,
session or CSRF weaknesses, authentication and throttling bypasses, the IPC between master and workers trusting what
it should not, and the release signatures (`docs/RELEASING.md`).

Resource limits that can be exceeded (memory, connections, time) count too: the limits are documented, and a way
past them is a flaw.
