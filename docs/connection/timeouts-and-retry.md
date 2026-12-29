---
eyebrow: 'Docs · Connection'
lede:    'One timeout knob, one retry knob, and a clear line between recoverable and fatal failures. Wire them deliberately — defaults are conservative, not optimal.'

see_also:
  - { href: './opening-and-closing.md',     meta: '6 min' }
  - { href: './reconnection-and-recovery.md', meta: '7 min' }
  - { href: '../reference/exceptions.md',   meta: '7 min' }
  - { href: '../recipes/disconnection-recovery.md', meta: '6 min' }

prev: { label: 'Opening and closing',     href: './opening-and-closing.md' }
next: { label: 'Reconnection and recovery', href: './reconnection-and-recovery.md' }
---

# Timeouts and retry

The client exposes two configuration values that govern its tolerance
to slow servers and transient failures: **timeout** and
**auto-retry**. Both are set on the builder before `connect()`.

## Timeout

<!-- @method name="ClientBuilder::setTimeout(float \$timeout): self" returns="self" visibility="public" -->

<!-- @params -->
<!-- @param name="$timeout" type="float" required -->
Socket-level read and write timeout, in seconds. Applied to both the
TCP handshake and every subsequent service call. Default: `5.0`.
<!-- @endparam -->
<!-- @endparams -->

TCP reads support fractional seconds. For example, `setTimeout(0.25)` allows 250 ms per read.

The timeout is a **per-syscall** watchdog. It does not bound the total
duration of a service call — a server that streams a 50 MB browse
result in 100 KB chunks, each delivered under the timeout, will keep
the connection alive indefinitely. For end-to-end deadlines, use a
per-request timer in your application code.

<!-- @code-block language="php" label="conservative timeout" -->
```php
$client = ClientBuilder::create()
    ->setTimeout(10.0)
    ->connect('opc.tcp://plc.local:4840');
```
<!-- @endcode-block -->

### Maximum response size

`setMaxMessageSize()` limits the size of a response, in bytes. The
default is 16 MiB; `0` removes the limit. It is announced to the server
and enforced by the client: a larger response closes the connection and
throws a `ProtocolException`. Raise it, together with PHP's
`memory_limit`, if you read very large values.

### Picking a value

- **`5.0` (default)** is appropriate for LAN-attached servers in good
  health. PLC responses normally land in tens of milliseconds.
- **`10.0`–`30.0`** for WAN endpoints, busy servers, or servers running
  on constrained hardware.
- **`> 30.0`** suggests something is wrong with the network path — fix
  the network rather than raise the timeout further.
- **`< 2.0`** is risky. The OPC UA handshake involves a discovery
  round-trip plus the OPN/CreateSession/ActivateSession sequence; sub-
  two-second timeouts will fail spuriously on cold connections.

## Session timeout

<!-- @method name="ClientBuilder::setSessionTimeout(float \$milliseconds): self" returns="self" visibility="public" -->

How long the server keeps the session alive without any request, in
milliseconds. Default: `120000`. The server may revise it:
`$client->getSessionTimeout()` returns the value it granted.

<!-- @code-block language="php" label="session timeout" -->
```php
$client = ClientBuilder::create()
    ->setSessionTimeout(600000.0)
    ->connect('opc.tcp://plc.local:4840');

$client->getSessionTimeout();   // e.g. 600000.0, or the server's limit
```
<!-- @endcode-block -->

Against UA-.NETStandard, a requested `1000` is raised to the server's
minimum of `10000`. The server does not close an idle session the moment
its timeout passes: it checks for expired sessions every
`MinSessionTimeout` (10 s), so a 10 s session is closed somewhere between
10 and 20 s of inactivity.

### Expired sessions

When a call fails because the server no longer knows the session —
`BadSessionIdInvalid`, `BadSessionClosed` or `BadSessionNotActivated` —
the client reconnects with a new session and repeats the call once,
whatever `setAutoRetry()` says. The reconnect dispatches
`ClientReconnecting`. Subscriptions and monitored items of the expired
session are gone: create them again.

<!-- @method name="ClientBuilder::setRecreateExpiredSession(bool \$enabled = true): self" returns="self" visibility="public" -->

On by default. Turn it off to receive the `ServiceException` instead:

<!-- @code-block language="php" label="no session recreation" -->
```php
$client = ClientBuilder::create()
    ->setRecreateExpiredSession(false)
    ->connect('opc.tcp://plc.local:4840');
```
<!-- @endcode-block -->

## Auto-retry

<!-- @method name="ClientBuilder::setAutoRetry(int \$maxRetries): self" returns="self" visibility="public" -->

<!-- @params -->
<!-- @param name="$maxRetries" type="int" required -->
Maximum number of retry attempts per service call. `0` (default)
disables retry — the original exception propagates immediately.
<!-- @endparam -->
<!-- @endparams -->

When auto-retry is on, every public service method (read, write,
browse, …) runs inside `executeWithRetry`. On a recoverable failure
the client calls `reconnect()` and re-issues the request. Each retry
counts; the total attempt budget is `maxRetries + 1` calls (one
original + N retries). After the budget runs out, the **last**
exception is rethrown.

<!-- @code-block language="php" label="retry up to three times" -->
```php
$client = ClientBuilder::create()
    ->setAutoRetry(3)
    ->connect('opc.tcp://plc.local:4840');

$value = $client->read('i=2261');   // up to 4 attempts total
```
<!-- @endcode-block -->

### Limits per operation

<!-- @method name="ClientBuilder::setOperationRetries(?int \$read = null, ?int \$write = null, ?int \$call = null): self" returns="self" visibility="public" -->

When the connection drops before the response arrives, the server may
already have applied the write or run the method. Repeating a read is
harmless; repeating a command may execute it twice. Set separate limits
to retry reads only:

<!-- @code-block language="php" label="retry reads, never repeat commands" -->
```php
$client = ClientBuilder::create()
    ->setAutoRetry(3)
    ->setOperationRetries(write: 0, call: 0)
    ->connect('opc.tcp://plc.local:4840');
```
<!-- @endcode-block -->

| Limit   | Applies to                                          |
| ------- | --------------------------------------------------- |
| `read`  | `read()`, `readMulti()`                             |
| `write` | `write()`, `writeMulti()`                           |
| `call`  | `call()`, and the file transfer methods built on it |

- An omitted or `null` limit uses `setAutoRetry()`. So does every other
  operation: browse, history updates, node management, subscriptions.
- Each batch of a `readMulti()` or `writeMulti()` has its own budget.
- Each call to `setOperationRetries()` replaces the previous limits. A
  negative limit throws `InvalidArgumentException`.
- [Expired sessions](#expired-sessions) are still recreated with a limit
  of `0`: the server rejects those requests without executing them.

With a limit of `0`, a lost connection leaves the client in the `Broken`
state: check the device, then call `reconnect()` before sending the next
command. The limits avoid automatic repeats, they do not guarantee that a
command runs exactly once.

### What counts as recoverable

The retry path triggers on transport-level failures and channel/session
invalidation:

| Trigger                             | Exception                          |
| ----------------------------------- | ---------------------------------- |
| Socket I/O error or timeout         | `ConnectionException`              |
| Channel rejected by the server      | `ConnectionException` (`BadSecureChannelClosed`) |
| Session invalidated                 | `ServiceException` (`BadSessionIdInvalid`, `BadSessionClosed`, `BadSessionNotActivated`) — recreated once by `setRecreateExpiredSession()`, independently of the retry budget |

These are reasonable to retry because `reconnect()` clears the state
that caused them. Other exceptions are **not** retried:

- `ServiceException` with any other status — the server rejected the
  request semantically, not transiently. Retrying produces the same
  rejection.
- `SecurityException` — certificate, key, or crypto failures. Almost
  always configuration bugs.
- `ConfigurationException`, `EncodingException`, `InvalidNodeIdException`
  — the call is malformed.
- `ServiceUnsupportedException` — the server does not implement the
  service set. Retrying changes nothing. See [Recipes · Handling
  unsupported services](../recipes/service-unsupported.md).

### Retry events

Each retry attempt dispatches `RetryAttempt` (with the attempt number,
the operation name, and the triggering exception). When the budget is
exhausted and the last attempt fails, `RetryExhausted` fires with the
final exception. Wire a PSR-14 dispatcher to surface those — they are
the most useful observability signal you can collect for an unreliable
network path. See [Observability · Event
reference](../observability/event-reference.md).

## When the two interact

A 30-second timeout combined with `setAutoRetry(3)` produces a worst-
case 4×30 = 120-second call. The client does not bound the total
wall-clock duration; tune both knobs to fit your call-site deadline.

<!-- @do-dont -->
<!-- @do -->
Set timeouts and retries based on the **type** of call site:

- Background workers: generous timeout, retry on
- Web request handlers: tight timeout, retry off (the request budget
  cannot afford 4×timeouts of latency)
- CLI scripts: generous timeout, retry on
<!-- @enddo -->
<!-- @dont -->
Don't crank both to large values "to be safe". A 60-second timeout
with `setAutoRetry(5)` means a single broken endpoint can hang your
process for six minutes — long after the operator has retried by hand.
<!-- @enddont -->
<!-- @enddo-dont -->

## Per-call deadlines

The library does not expose a per-call timeout argument. To enforce a
deadline on a specific call without changing the connection-wide
setting, wrap the call in a short-lived helper or schedule a SIGALRM:

<!-- @code-block language="php" label="deadline guard" -->
```php
$deadline = microtime(true) + 2.0;

if (microtime(true) > $deadline) {
    throw new RuntimeException('Deadline exceeded before issuing request');
}

$value = $client->read('i=2261');
```
<!-- @endcode-block -->

The pattern above is a soft deadline — it checks the clock around the
call but cannot interrupt a hung socket read. For hard deadlines on
unreliable links, run the client behind
[`opcua-session-manager`](https://github.com/php-opcua/opcua-session-manager),
which adds a daemon-side watchdog.

## What to read next

- [Connection · Reconnection and recovery](./reconnection-and-recovery.md) —
  what survives an outage, and how to fetch back what you missed.
- [Recipes · Recovering from disconnection](../recipes/disconnection-recovery.md)
  — re-subscribing after `reconnect()`.
- [Reference · Exceptions](../reference/exceptions.md) — the full
  classification of recoverable vs fatal errors.
