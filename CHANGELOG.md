# Changelog

## [v4.7.1] - 2026-12-30

### Upgrade notes

- **Enumerations are now read as PHP enums**, as documented, if you use
  `loadGeneratedTypes()`. Code that relied on the integer must use `->value`.
  The first `read()` of each `Int32` node also reads its DataType.

### Fixed

- **`browseRecursive()` no longer stops at a node that does not exist.** Servers,
  UA-.NETStandard included, publish references to missing nodes, and one of them
  was enough to lose the whole tree. Such a node is returned without children
  and a warning is logged. Any other error is still raised.
- **Null Variants are accepted.** They raised `Unknown variant type: 0`, so an
  event with an empty field, a method with an empty output or a node without a
  value made the whole response fail. A `DataValue` with a null Variant has no
  value: `getValue()` and `type` are `null`.
- **`loadGeneratedTypes()` maps enumerations.** The mappings are keyed by
  DataType, but were looked up by the id of the node that was read, so they
  never matched.
- **Structures can be written.** `write()`, `writeMulti()` and `call()` encode
  DTOs, arrays and decoded ExtensionObjects with the registered codecs, as
  documented. A DTO raised an exception, and a decoded ExtensionObject was sent
  with an empty body.

### Added

- `BuiltinType::Null`, the type of a Variant without a value.
- Backed enums are accepted wherever their value is, for example in `write()`.
- `ExtensionObjectRepository::findTypeIdFor()` and an optional repository in the
  constructor of `BinaryEncoder`, which encodes nested structures with it.
- `StatusCode::BadNodeIdInvalid`.

## [v4.7.0] - 2026-12-29 Hardening

This release fixes two vulnerabilities: a user password that could be sent in
clear text (4.3.2 to 4.6.0) and the session authentication token written to the
logs (4.0.1 to 4.6.0). Upgrading is recommended for everyone.

Thanks to [@andreybolonin](https://github.com/andreybolonin) for #11, #12, #13,
#14, #15, #18 and #19.

### Upgrade notes

- **`TrustPolicy::Full` now requires a CA certificate.** Pass it as the third
  argument of `setClientCertificate()`, or the connection is refused.
- **Some username logins are now refused** with a `SecurityException`: see the
  first entry under Security. If the server offers an unencrypted user token
  policy on a `Sign` endpoint, connect with `SignAndEncrypt`.
- **Responses larger than 16 MiB are refused.** Raise the limit with
  `ClientBuilder::setMaxMessageSize()` if you read very large values.
- **`session_id` in the log context has a different value.** Treat logs written
  by earlier versions as sensitive.
- **Cache keys have a new format.** Entries written by earlier versions are
  ignored and expire with their TTL: flush persistent caches without a TTL.
- **Custom implementations** of `ClientBuilderInterface` must add
  `setOperationRetries()`, `setMaxMessageSize()` and `setMaxPages()`; those of
  `ClientKernelInterface` must add the new `executeWithRetry()` parameter,
  `getMaxPages()` and `getMaxEmptyPages()`.

### Security

- **The password is no longer sent in clear text when encryption was
  expected.** The user token policy comes from discovery, which is not
  authenticated, so a man in the middle could make a client in `Sign` mode send
  a readable password. On `SecurityPolicy::None` it also happened when the token
  policy required encryption but the server left out its certificate or nonce,
  or when the token policy was unknown. The client now throws a
  `SecurityException`.
- **The authentication token is no longer logged.** `session_id` in the log
  context was the token itself, in every log line written while a session was
  open. It is now the public session identifier, or `null` for a session resumed
  from another client.
- **Limits on what a server can make the client allocate.** Responses are
  limited to 16 MiB, and nested diagnostics and extension objects to 64 levels.
  Without them, a malicious server could exhaust the memory of the process.
- **Endless result pages are stopped.** `browseAll()`, `browseRecursive()` and
  the history reads throw a `ProtocolException` after 100 empty pages in a row
  or 10,000 pages in total. A faulty or malicious server could keep them running
  forever. `ClientBuilder::setMaxPages()` changes the limits.
- **Passwords are hidden in stack traces.** They are marked with
  `#[\SensitiveParameter]`, as are messages before encryption and sending, so an
  exception no longer carries them to logs or error trackers.
- **`TrustPolicy::Full` no longer skips the chain verification** when the CA
  certificate is missing or cannot be read.
- **Short server keys are logged.** A server key shorter than the security
  policy requires produces a warning; the connection goes on.

### Added

- **Retry limits per operation.** `ClientBuilder::setOperationRetries(read,
  write, call)` overrides `setAutoRetry()` for reads, writes and method calls.
  With `write: 0, call: 0` a command whose response was lost is not sent again.
  Expired sessions are still recreated (#13).
- **`Kernel\RetryOperation`**, an optional argument of
  `ClientKernelInterface::executeWithRetry()` that lets custom modules follow
  those limits.
- **`ClientBuilder::setMaxMessageSize()`** sets the largest response accepted,
  in bytes; `0` removes the limit.
- **`ClientBuilder::setMaxPages()`** sets how many result pages `browseAll()`,
  `browseRecursive()` and the history reads follow for one node, and how many
  empty ones in a row; `0` removes a limit.
- **PHP 8.6** in the unit and integration test matrices (#11).

### Changed

- **Cache keys use only characters allowed by PSR-16**, for example
  `opcua.{node_hash}.browse.0.1.0`. The old `:` separator made Symfony's
  `Psr16Cache` throw when PHP assertions are enabled.
- `CacheHit` and `CacheMiss` expose `operation` and `nodeId`, as already
  documented.

### Fixed

- **`Aes256_Sha256_RsaPss` works.** It used PKCS#1 v1.5 signatures and
  OAEP-SHA1, so servers refused the connection. It requires PHP 8.5; earlier
  versions get an explicit `SecurityException`.
- **`invalidateCache()` removes the cached entries of the node.** It looked for
  keys in a different format from the stored ones, so it never deleted anything.
  It covers every browse variant, resolved paths, metadata and write types, on
  the built-in caches and on any PSR-16 store (#15).
- **`browse()` and `browseAll()` cache results per reference type.** Browsing a
  node by one type could return the cached references of another.
- **DateTime conversions keep microseconds** in both directions (#19). Values
  before 1601 are encoded as 0 and values after the year 9999 as the maximum
  Int64, instead of negative or overflowed ticks.
- **Malformed numeric NodeIds are rejected**, as are out-of-range namespace
  indexes and identifiers (#18).
- **Fractional TCP read timeouts are honoured** for outgoing and reverse
  connections (#12).
- **Explicit zero and negative TTLs expire the entry** in both built-in caches.
  A default TTL of zero still means unlimited storage (#14).
- **Discovery accepts responses split into chunks.** Connecting with security
  could fail when the server's endpoint list was larger than 64 KB. An error or
  an aborted response during discovery is now reported as a `ServiceException`.
- After a failed `reconnect()` the client is no longer reported as connected.
- An ECC user certificate signs the session with the raw signature format that
  OPC UA requires.
- A bad status in the OpenSecureChannel response is reported as a
  `ServiceException`.
- Cached values that no longer decode are discarded instead of raising a PHP
  error.

## [v4.6.0] - 2026-09-17 Self-Healing

### Added

- **Sessions survive reconnects and process restarts.** `reconnect()` — and so
  auto-retry — opens a new secure channel and reactivates the existing session
  on it with ActivateSession, instead of creating a new session, so
  subscriptions and monitored items keep running; `SessionReactivated` is
  dispatched. If the server rejects the session, a new one is created. The
  session knowledge is kept across failed reconnect attempts while the server
  is unreachable. `ClientBuilder::setReactivateSession(false)` restores the
  previous behaviour; an expired session (`setRecreateExpiredSession()`) always
  gets a new one. `Client::getSessionState()` returns a `SessionState`
  (endpoint, authentication token, server nonce, session timeout; JSON
  serializable, restored with `SessionState::fromArray()`), `Client::suspend()`
  closes the channel and socket without closing the session, and
  `ClientBuilder::resumeSession()` reactivates a saved session on connect.
  `SessionService::decodeActivateSessionResponse()` now returns the server
  nonce, which signs the next activation. Against UA-.NETStandard, an anonymous
  session resumed by a new client 15 s after a simulated crash delivers every
  sampled value, with and without SignAndEncrypt; a subscription cannot be
  transferred to a new anonymous session (`BadUserAccessDenied`), so
  reactivation is the only way to keep it.
- **Expired sessions are recreated.** When a call fails with
  `BadSessionIdInvalid`, `BadSessionClosed` or `BadSessionNotActivated`,
  `executeWithRetry()` reconnects with a new session and repeats the call once,
  independently of `setAutoRetry()`. The auto-retry documentation already
  listed session invalidation as recoverable, but only `ConnectionException`
  was handled. On by default; `ClientBuilder::setRecreateExpiredSession(false)`
  turns it off. Against UA-.NETStandard, a 10 s session idle for 30 s reads
  again on a new session.
- **Security token renewal can be turned off** with
  `ClientBuilder::setRenewSecurityToken(false)`; it stays on by default.
  `ClientBuilderInterface` gains both setters and their `is…()` getters.

- **Configurable session timeout.** `ClientBuilder::setSessionTimeout(float
  $milliseconds)` (default `120000`, the value previously hard-coded in both
  CreateSession encoders) and `getSessionTimeout()`; `Client::getSessionTimeout()`
  and `OpcUaClientInterface::getSessionTimeout()` return the timeout the server
  granted, which the CreateSession decoder previously discarded.
  `SessionService::encodeCreateSessionRequest()` takes the requested timeout and
  `decodeCreateSessionResponse()` returns `revisedSessionTimeout`. Against
  UA-.NETStandard, `1000` is revised to `10000` and a `10000` session idle for
  30 s fails the next call with `BadSessionIdInvalid` (the server checks for
  expired sessions every 10 s). `ClientBuilderInterface`
  gains `setSessionTimeout()` / `getSessionTimeout()` and `OpcUaClientInterface`
  gains `getSessionTimeout()`: custom implementations must add them.

- **`MonitoredItemResult::$selectClauseResults`**, an optional trailing
  constructor parameter carried through the wire format. The CreateMonitoredItems
  decoder discarded the `EventFilterResult` (`ns=0;i=736`,
  `ServiceTypeId::EVENT_FILTER_RESULT_ENCODING`), so an event item rejected for
  a bad select clause gave no hint of which clause failed. Against open62541,
  `['EventId', 'DoesNotExist', 'Severity']` now reports `[Good,
  BadNodeIdUnknown, Good]`; UA-.NETStandard sends no per-clause results.

- **`PublishResult::$publishTime` and `PublishResult::$acknowledgementResults`**,
  added as optional trailing constructor parameters and carried through the
  wire format. The Publish decoder read both and discarded them: an
  acknowledgement the server rejected went unnoticed, and `publish()` lacked
  the publish time `republish()` already returned. Against UA-.NETStandard, a
  valid acknowledgement reports `Good`, an unknown sequence number
  `BadSequenceNumberUnknown` and an unknown subscription
  `BadSubscriptionIdInvalid`.

- **`SecureChannelRenewed` event** (`channelId`, `tokenId`, `revisedLifetime`),
  dispatched after each security token renewal.

- **Data change filters.** Items passed to `createMonitoredItems()` and
  `modifyMonitoredItems()` accept a `filter` key —
  `['trigger' => int, 'deadbandType' => int, 'deadbandValue' => float]` —
  encoded as a `DataChangeFilter` ExtensionObject
  (`ServiceTypeId::DATA_CHANGE_FILTER_ENCODING`, `ns=0;i=724`). Omitted keys
  default to the StatusValue trigger with no deadband. A Percent deadband on a
  variable without an `EURange` is rejected per item with
  `BadMonitoredItemFilterUnsupported`.
- **`discardOldest` on creation.** `createMonitoredItems()` accepts
  `discardOldest` (default `true`, as before); it could previously be set only
  through `modifyMonitoredItems()`.
- **`MonitoredItemsBuilder`**: `monitoringMode()`, `discardOldest()` and
  `dataChangeFilter()`, so the builder covers every item key.
- **`republished` on notification events.** `DataChangeReceived`,
  `EventNotificationReceived` and the nine alarm events carry
  `bool $republished` (default `false`, added as the last constructor
  parameter).

### Changed

- **Browse raises the result's Bad status.** `browse()`,
  `browseWithContinuation()`, `browseNext()` and, through them, `browseAll()`
  and `browseRecursive()` discarded the StatusCode of the BrowseResult, so a
  node that does not exist returned an empty array indistinguishable from a
  node without children. A Bad result now raises `ServiceException` with that
  status code (`BadNodeIdUnknown`, `BadReferenceTypeIdInvalid`,
  `BadContinuationPointInvalid`, …); a rejected browse is not cached. Callers
  that relied on an empty array for a missing node must catch it.
- **HistoryRead raises the result's Bad status.** `historyReadRaw()`,
  `historyReadProcessed()` and `historyReadAtTime()` discarded the
  StatusCode of the node's HistoryRead result, so a rejected read — an
  unknown aggregate, an unsupported operation — returned an empty array
  indistinguishable from "no data". A Bad result now raises
  `ServiceException` with that status code. Callers that relied on an empty
  array for a rejected read must catch it.
- **`republish()` dispatches PSR-14 events**, consistent with `publish()`:
  `DataChangeReceived`, `EventNotificationReceived` and the alarm events, with
  `republished: true`. A retransmission can repeat a notification `publish()`
  already delivered, so listeners that must not process a value twice check
  the flag. `PublishResponseReceived` and `SubscriptionKeepAlive` remain
  `publish()`-only.

### Fixed

- **`Client::getAutoRetry()` reported a retry that never happened.** For a
  connected client whose `autoRetry` was never set it returned `1`, while
  `executeWithRetry()` applies `autoRetry ?? 0` and does not retry. It now
  returns `0`, the effective default; `setAutoRetry()` still enables retries.
  Verified against UA-.NETStandard: without `setAutoRetry()` a closed socket
  raises `ConnectionException`, with `setAutoRetry(1)` the next read reconnects.
- **History reads stopped at the server's first page.** The documentation said
  continuation points were followed transparently, but the decoder discarded
  them: against open62541, which returns at most 1 024 values per response,
  `historyReadRaw()` of 1 500 values returned 1 024 without an error, whatever
  `numValuesPerNode` was. `historyReadRaw()`, `historyReadProcessed()` and
  `historyReadAtTime()` now follow continuation points until the server is
  done; with `numValuesPerNode` set, reading stops at that many values and the
  pending continuation point is released. The HistoryRead encoders accept a
  continuation point and the release flag, and
  `HistoryReadService::decodeHistoryReadResponseWithContinuation()` returns
  the values with the continuation point.
- **The secure channel security token was never renewed.** The client asked
  for a one-hour token, discarded the lifetime the server granted and had no
  renewal path, so every connection failed once the token expired: against
  UA-.NETStandard with a 30 s token, the first request after expiry returned
  `0x807F0000` and the server then closed the channel, losing session and
  subscriptions. The client now schedules a renewal at 75% of the revised
  lifetime and, on the first request after that point, sends an
  OpenSecureChannel `Renew` on the open channel — with a fresh nonce and new
  symmetric keys when security is active — then keeps using the same session.
  A connection idle past the token lifetime renews on its next request.
  `SecureChannelRequest::encode()` takes the request type and sequence number,
  `SecureChannel::createOpenSecureChannelMessage()` a `$renew` flag, and
  `SessionService::setTokenId()` updates the token of a channel without
  security.
- **Responses larger than one message chunk were truncated.** The transport
  returned a single chunk and `unwrapResponse()` treated it as the whole
  message, while the Hello advertises no message size or chunk count limit, so
  servers legitimately split any response above the negotiated buffer
  (65 535 bytes) into chunks. The client decoded the first chunk only — a
  one-hour `historyReadRaw()` failed with `Buffer underflow` — and left the
  remaining chunks on the socket. `unwrapResponse()` now reads the chunks that
  follow an intermediate (`C`) chunk and appends their bodies, in plain and
  secured channels alike (each chunk is verified and decrypted on its own). An
  abort chunk (`A`) raises `ServiceException` with the server's error and
  reason; a chunk belonging to another request raises `ProtocolException`.
  Verified against UA-.NETStandard: a 262 144-byte `readFile()` in one call,
  with no security, Sign and SignAndEncrypt.
- **Responses were not matched to their request.** A response left on the
  socket — the tail of a truncated message, or the answer to a request whose
  reply was never read — was taken as the reply to the next call, so the
  connection kept returning other requests' data without an error. The client
  now remembers the request ID issued last and discards responses to any other
  request. Transports that own the secure channel (such as the HTTPS
  transport, which pairs each response with its request) are not checked.
- **The data change `filter` was silently ignored.** The recipe
  *Subscribing to data changes* documented a deadband `filter`, but both
  encoders always wrote a null filter, so every change was reported. Verified
  against UA-.NETStandard: with an Absolute deadband of 5 on a value of 100, a
  write of 102 is now suppressed and a write of 110 reported.
- **Six `StatusCode` constants had the wrong value.** Hand-written, they
  held the value of a different code: `BadNotReadable` `0x803E0000` →
  `0x803A0000` (the old value is `BadNotFound`), `BadNoData` `0x80B10000` →
  `0x809B0000` (old value `BadNoDataAvailable`), `BadAggregateNotSupported`
  `0x80D80000` → `0x80D50000` (old value `BadBoundNotSupported`) and
  `UncertainDataSubNormal` `0x40A30000` → `0x40A40000` (the old value is not a
  standard code). Comparisons against them never matched what servers send, and
  the client-side aggregate calculators emitted the wrong codes.
  `BadFileHandleInvalid` and `BadFileNotOpened` are not standard codes: they
  are deprecated and now alias the codes FileType methods return,
  `BadInvalidArgument` (`0x80AB0000`, was `0x80E70000`, `BadDataSetIdInvalid`)
  and `BadInvalidState` (`0x80AF0000`, was `0x80E80000`,
  `BadTransactionPending`). Every value is checked by an integration test
  against the code UA-.NETStandard itself returns.
- **`StatusCode::getName()` returned hex for most codes.** It knew only the
  30 codes with a constant, so a server's `BadMonitoredItemFilterUnsupported`
  came back as `0x80440000`, and any code with InfoBits — a Good value with
  `Overflow`, say — came back as hex too. It now names all 272 standard codes
  (generated from the OPC Foundation's UA-Nodeset `StatusCode.csv`) from the
  upper 16 bits and appends the set low bits in brackets: `StructureChanged`,
  `SemanticsChanged` and, under the DataValue InfoType, the limit, overflow and
  historian flags (`Good [LimitHigh, Overflow]`); undefined bits are appended
  as hex. The table references the constants by name.
- **Event reference.** Key fields listed properties the classes do not have
  (`acknowledger`, `shelved`, `oldSeverity` / `newSeverity`); the monitored
  item, `SubscriptionTransferred` and `TriggeringConfigured` events were
  described as firing on Good only, while they fire for every result with its
  `statusCode`; the alarm rows now describe the actual deduction rules. The
  `@see` tags of the subscription events pointed to the removed
  `ManagesSubscriptionsTrait`; they now point to `SubscriptionModule`.

- **`republish()` now returns the retransmitted notifications.**
  `SubscriptionService::decodeRepublishResponse()` read the header of every
  NotificationData entry and skipped its body, so `notifications` was always
  an empty array even when the server retransmitted data. Publish and
  Republish responses now share one decoder (`DecodesNotificationDataTrait`),
  so `republish()` returns the same `DataChangeNotification` /
  `EventNotification` objects as `publish()`. Entries without a body, with
  an empty body or XML-encoded are skipped without desynchronising the
  decoder, in both responses.

### Tests

- Session reactivation (`SessionReactivationTest`, against UA-.NETStandard,
  None and Basic256Sha256 SignAndEncrypt): a dropped connection reactivates
  the same session and the subscription's counter values continue without a
  gap; with reactivation off a new session is created; a client resuming the
  session of a crashed one after 15 s receives every missed value (republishing
  the unacknowledged sequence numbers); a suspended session resumes; an unknown
  saved session falls back to a new one. The reactivation cases fail when the
  pending session is ignored. Unit: `SessionState` JSON round trip and
  validation, builder and `MockClient` options.
- Auto-retry default (`AutoRetryDefaultTest`, against UA-.NETStandard): a
  client without `setAutoRetry()` reports `0` and throws `ConnectionException`
  after its socket is closed; with `setAutoRetry(1)` the next read reconnects.
  Unit: no `RetryAttempt` by default, one with `autoRetry` 1. The existing
  tests that expected `getAutoRetry()` to return `1` after connecting now
  expect `0`.
- Session recreation and token renewal flags (against UA-.NETStandard): an
  expired 10 s session reads again on a new session with `ClientReconnecting`,
  and with recreation off the call fails with `BadSessionIdInvalid`; with
  renewal off, reads on the 30 s token server fail once the token expires. The
  recreation test fails without the change. Unit: builder and `MockClient`
  defaults and setters, no OPN sent when renewal is off.
- Session timeout (`SessionTimeoutTest`, against UA-.NETStandard): the default
  is granted at 120 000 ms, 15 000 ms at 15 000 and 1 000 ms raised to
  10 000; after 30 s idle the 10 s session fails with `BadSessionIdInvalid`
  while the default one still reads. Unit: builder default and setter, the
  requested value in the CreateSession request, `MockClient`.
- Event filter results (`EventFilterResultTest`, against open62541): valid
  clauses give a Good item without per-clause results; a mixed and a fully
  invalid selection report the status of every clause. Unit: the
  `EventFilterResult` is decoded and survives the wire round-trip.
- Publish (`PublishResultTest`, against UA-.NETStandard): `publishTime` is
  within seconds of now, and three acknowledgements report `Good`,
  `BadSequenceNumberUnknown` and `BadSubscriptionIdInvalid`. Unit: both fields
  are decoded and survive the wire round-trip.
- History pagination (`HistoryContinuationTest`, against open62541-historizing):
  the server's first page holds 1 024 of 1 500 inserted values plus a
  continuation point; `historyReadRaw()` returns all 1 500 with a second
  HistoryRead that carries it, and `numValuesPerNode` 1 100 and 5 return exactly
  those values (the latter releasing the continuation point), each in two
  requests counted on the wire. Unit: the
  continuation point and release flag are encoded and decoded, pages are
  followed for raw, processed and at-time reads, and the continuation point is
  released when `numValuesPerNode` is reached.
- Token renewal (`SecureChannelRenewalTest`, against the test suite's
  `opcua-short-token-lifetime` server with a 30 s token): in None, Sign and
  SignAndEncrypt, 45 s of reads succeed with at least one renewal and the same
  session; a subscription created before the renewal keeps delivering data
  changes after it, on the same session; after 40 s idle the next read renews
  and succeeds. All fail without the renewal. Unit: the Renew request encoding, renewal once due with
  the new token on the next request, no renewal before.
- Browse (`BrowseStatusTest`, against UA-.NETStandard): a missing node raises
  `BadNodeIdUnknown` from `browse()`, `browseAll()` and `browseRecursive()`,
  also on a repeated call (not cached); an unknown reference type raises
  `BadReferenceTypeIdInvalid`; an unknown continuation point raises
  `BadContinuationPointInvalid`; a node without children returns `[]`. Unit:
  a Bad BrowseResult raises its status, an Uncertain one keeps decoding.
- Unit (`ClientChunkedResponseTest`): chunked responses are assembled; stale
  responses, single or chunked, are discarded; abort chunks, ERR messages
  between chunks and chunks of another request are raised; transports with an
  external secure channel skip the request check. The unit mock transports echo
  the request ID of the last request, as a server does. Integration, against
  UA-.NETStandard with no security, Sign and SignAndEncrypt
  (`ChunkedMessageTest`): a 262 144-byte `readFile()` in one call, and a read
  after an abandoned request returns its own value.

- Unit: a Republish response carrying DataChange, StatusChange and
  EventNotificationList entries decodes into typed objects; bodyless, empty
  and XML-encoded entries are skipped. Integration, against UA-.NETStandard:
  for every unacknowledged sequence number, `republish()` returns the same
  client handles and values `publish()` delivered.
- Unit: the DataChangeFilter ExtensionObject is encoded for create and modify,
  with defaults for missing keys; `discardOldest` is encoded on creation; the
  builder sets mode, discard policy and filter; `republish()` dispatches
  data change, event and alarm events flagged `republished` and no
  publish-only events, while `publish()` events stay unflagged. Integration,
  against UA-.NETStandard: an Absolute deadband suppresses small changes and is
  removed through `modifyMonitoredItems()`; a Percent deadband on a variable
  without an `EURange` is rejected. The new tests fail against the previous
  encoder and module.
- Integration, against UA-.NETStandard (`StatusCodeConstantsTest`): each
  corrected constant equals the code the stack returns — `BadNotReadable` on a
  write-only variable, `BadNoData` and `UncertainDataSubNormal` from the SDK's
  aggregate calculators, `BadAggregateNotSupported` for an unknown aggregate,
  and `BadFileHandleInvalid` / `BadFileNotOpened` from FileType `Read`.
  Requires the test suite's new processed-history support and
  `HistoricalWithBadSamples` node. Unit: `getName()` names every standard
  code and appends InfoBits.

### Documentation

- **New page: [Connection · Reconnection and recovery](docs/connection/reconnection-and-recovery.md).**
  What survives a broken connection is bounded by three server-revised clocks —
  the session timeout (`getSessionTimeout()`), the subscription lifetime
  (`revisedPublishingInterval × revisedLifetimeCount`) and the monitored item
  queue (`revisedQueueSize × revisedSamplingInterval`) — and each one that runs
  out changes the recovery: reactivating the session (short outage), taking the
  subscriptions over with `transferSubscriptions()` plus `republish()` of the
  `availableSequenceNumbers` (session gone, subscription alive), or recreating
  the subscription and backfilling with `historyReadRaw()` (nothing survived). It opens with what the client does on its
  own — token renewal, reactivation on `reconnect()`, expired-session
  recreation, auto-retry (off by default, no backoff) — and what stays with the
  application: acknowledgements, transfer, republish, recreating subscriptions
  and history backfill. Also covers `suspend()` / `resumeSession()`
  across a process restart and `DataValue::isOverflow()` for values the server
  discarded from a monitored item queue. Linked from
  `docs/connection/timeouts-and-retry.md`,
  `docs/connection/opening-and-closing.md` and
  `docs/recipes/disconnection-recovery.md`; `llms.txt` and `llms-full.txt`
  summarise the three scenarios.

## [v4.5.1] - 2026-09-11

### Added

- **DataValue InfoBits accessors.** `DataValue::isOverflow()`, `DataValue::limit()`
  and `DataValue::hasInfoBits()` read the InfoBits carried by the status code
  (OPC UA Part 4 §7.34.2), backed by static helpers that work on any raw code:
  `StatusCode::isOverflow()`, `StatusCode::limit()` and
  `StatusCode::hasDataValueInfoBits()`. New constants `StatusCode::Overflow`,
  `LimitLow`, `LimitHigh` and `LimitConstant`, and a `DataValueLimit` enum
  (`None`, `Low`, `High`, `Constant`). InfoType is checked on its full two-bit
  field, so the reserved InfoType `0x0C00` is not mistaken for DataValue
  InfoBits. The overflow bit is only set for monitored items with a
  `queueSize` greater than 1 (the library default is 1). Additive — no wire
  or behaviour change.

### Fixed

- **`SecureChannel::addAsymmetricPadding()` no longer passes values above 255
  to `chr()`.** With keys over 2048 bits (e.g. RSA-4096) the asymmetric padding
  count can exceed 255: the padding bytes must carry its low byte and
  ExtraPaddingSize its high byte (OPC UA Part 6). `chr()` produced the low byte
  only through its implicit `% 256`, which PHP 8.5 deprecates and PHP 9 will
  reject. Both bytes are now masked explicitly with `& 0xFF` — byte-for-byte
  identical output on PHP 8.2–8.5, so no wire change.

### Documentation

- **`modifyMonitoredItems()` is documented as a full replacement, not a partial
  update.** Omitted keys are sent as defaults — `clientHandle` `0`, `queueSize`
  `0` (revised to 1), `samplingInterval` `-1`, `discardOldest` `true` — so
  changing one parameter silently resets the others, and a reset
  `clientHandle` breaks handle-to-node maps while the call still returns
  Good. Verified against UA-.NETStandard. Stated in the PHPDoc of
  `OpcUaClientInterface`, `Client` and `SubscriptionModule`, in
  `docs/operations/monitored-items.md` (whose example omitted the
  `clientHandle`), in the subscription recipe and in the LLM/AI-skill
  references. Also documented: `queueSize` defaults to 1, items without a
  `clientHandle` get their position plus one, and items are always created
  with `discardOldest: true`.

### Tests

- New regression test in `SecureChannelFullCoverageTest`: a padding count of
  416 with RSA-4096 parameters encodes as low byte `0xA0` plus ExtraPaddingSize
  `1`, stays block-aligned, and raises no deprecation. The same padding logic
  duplicated in the test helpers (`SecurityTestHelpers`, `SecureChannelTest`,
  `SecurityCoverageTest`) is masked the same way, so the suite runs free of
  deprecations on PHP 8.5.

## [v4.5.0] - 2026-08-11

Security hardening release: the remaining items from the security review are
implemented. All checks are interoperability-tested against UA-.NETStandard in
None / Sign / SignAndEncrypt, RSA (Basic256Sha256) and ECC (NIST P-256/P-384,
Brainpool P256r1/P384r1).

### Security

- **CreateSessionResponse `serverSignature` is now verified** (OPC UA Part 4
  §5.6.2 proof of possession). The client stores the nonce it sends in the
  CreateSessionRequest and verifies that the server signed
  `clientCertificate || clientNonce` with the private key of its application
  instance certificate — mirror of the existing `clientSignature`. For ECC
  policies the raw `r||s` wire signature is converted to DER before
  verification. A failed verification aborts the session with
  `ServiceException`. Previously the signature was read and discarded.
  The check fails closed: with security active, a CreateSessionResponse
  whose `serverSignature` or `serverCertificate` is missing/empty — or a
  client-side state where the certificate or nonce needed for verification
  is unavailable — throws `ServiceException` instead of skipping the check.
- **ECDH ephemeral key signature is now verified** (ECC profiles): the
  `EphemeralKeyType.signature` returned in the AdditionalParameters of
  CreateSession/ActivateSession responses is verified over the raw public key
  bytes against the server certificate before the key is accepted for nonce
  derivation. A missing or invalid signature aborts with `ServiceException`,
  as does an unavailable server certificate while security is active
  (fail closed).
- **Server certificate is bound to the endpoint's ApplicationUri**: on secure
  connections the SAN `ApplicationUri` of the server certificate must match
  the `ApplicationUri` declared in the endpoint's ApplicationDescription
  during discovery, otherwise `UntrustedCertificateException` is thrown — a
  certificate trusted for server A is no longer accepted from server B.
  Configurable via the new `ClientBuilder::verifyApplicationUri(bool)`
  (default `true`); disable only for servers with misconfigured SAN
  extensions. `EndpointDescription` gains a nullable `applicationUri` property
  (BC-safe, also round-tripped through the wire cache codec).
- **Incoming secure channel headers are validated** (`SecureChannel::processMessage`):
  `channelId` and `tokenId` must match the negotiated values, and the
  sequence number of every verified message must be strictly increasing
  (anti-replay, OPC UA Part 6 §6.7.2.4), allowing the documented wrap-around
  below 1024 past the policy threshold. Violations throw `SecurityException`.
  The check fails closed: a verified plaintext too short to contain the
  sequence header throws `SecurityException` instead of being skipped. The
  anti-replay counter is per channel — it restarts only because every
  `connect()` constructs a fresh `SecureChannel`, and would correctly keep
  increasing across a token renewal on the same instance.
- **Trust store decisions no longer rely on SHA-1 alone**:
  `FileTrustStore::isTrusted()` keeps the SHA-1 fingerprint for file naming
  (wire thumbprint compatibility) but compares the stored DER against the
  presented certificate via SHA-256, so a SHA-1 collision cannot impersonate
  a trusted certificate.
- **`BinaryDecoder::readExtensionObject()` guards against over-consuming
  codecs**: a codec reading past the declared body length now raises
  `EncodingException` instead of attempting a negative skip.

### Static analysis

- **PHPStan level 9 on `src/`** (`phpstan.neon`, run via `composer phpstan`)
  with `treatPhpDocTypesAsCertain: false` — no baseline, no `@phpstan-ignore`
  comments. The cleanup is behavior-preserving except where noted under
  *Changed* below.

### Added

- **Value objects replace internal associative arrays**:
  - `Module\NodeManagement\AddNodeItem` — typed AddNodes item (placement +
    per-class attributes with their defaults).
    `NodeManagementService::encodeAddNodesRequest()` now takes
    `AddNodeItem[]`; the public `addNodes()` keeps accepting arrays and
    converts via `AddNodeItem::fromArray()`.
  - `Module\TranslateBrowsePath\BrowsePath` and `RelativePathElement` —
    `TranslateBrowsePathService::encodeTranslateRequest()` now takes
    `BrowsePath[]`; the public `translateBrowsePaths()` keeps accepting
    arrays.
  - `Module\Subscription\DataChangeNotification` and `EventNotification` —
    wire-serializable notification objects (see *Changed*).
  - `Module\TypeDiscovery\DiscoveredType` — wire-serializable cached
    discovery entry; stale cache payloads in the old array format are
    discarded and rediscovered transparently.
- **`Variant::asInt()` / `Variant::asString()`** — typed accessors with
  validated coercion; throw `EncodingException` when the value cannot be
  coerced.
- **`Module\ModuleHostInterface`** — names the contract
  (`registerMethod()`) that the host client offers to modules; `Client`
  implements it and `ServiceModule::$client` is documented as
  `ModuleHostInterface&OpcUaClientInterface`.
- **Conditional return types** on `OpcUaClientInterface::translateBrowsePaths()`
  and `createMonitoredItems()` (matching the ones `readMulti()` and
  `writeMulti()` already had): static analysers now infer the builder for
  `null` input and the result array otherwise.
- **Composer scripts** `test`, `test:unit`, `test:integration` (used by CI
  as well).

### Changed

- **BREAKING — `PublishResult::$notifications` now contains
  `DataChangeNotification` / `EventNotification` objects** instead of
  `['type' => 'DataChange'|'Event', 'clientHandle' => …, …]` arrays. Replace
  `$n['type'] === 'DataChange'` checks with `instanceof` and array offsets
  with properties (`$n->clientHandle`, `$n->dataValue`, `$n->eventFields`).
  The PSR-14 events (`DataChangeReceived`, `EventNotificationReceived`, …)
  are unchanged.
- **BREAKING — the wire DTOs are now `final`** (`NodeId`, `QualifiedName`,
  `LocalizedText`, `DataValue`, `Variant`, `ExtensionObject`,
  `EndpointDescription`, `ReferenceDescription`, `BrowseNode`,
  `StructureDefinition`, `StructureField`, `UserTokenPolicy`, and the module
  result DTOs such as `PublishResult`, `CallResult`, `BrowseResultSet`, …).
  `ClientBuilder::__construct` is `final` to make `ClientBuilder::create()`
  (`new static`) safe.
- **`addNodes()` items: `value` must be a `?Variant`** — this was already
  required at encode time; the PHPDoc shape said `mixed` and is now
  corrected.
- **Misuse now fails fast with a clear exception instead of a PHP fatal**:
  module methods called before `connect()` throw `ConnectionException`
  ("module not booted"); `reconnect()` without a previous connection throws
  `ConnectionException`; missing key material in `SecureChannel` /
  `SessionService` secure paths throws `SecurityException`;
  `WriteMultiBuilder::value()`/`typed()` before `node()` throw
  `LogicException`; `BinaryEncoder::writeVariantValue()` validates the value
  against the `BuiltinType` and throws `EncodingException`;
  `NodeId::toString()` on an unknown type throws
  `InvalidNodeIdException`; loading an EC public key for an unsupported
  curve throws `SecurityException` instead of producing garbage.
- **`Client::getAuthToken()`** returns the OPC UA null NodeId (`i=0`) when
  no session is active, instead of `null` (its declared return type was
  already `NodeId`).
- Removed the unused private `SecureChannel::asymmetricSignAndEncrypt()`.
- **`Cache\SimpleCacheTrait`** — the PSR-16 members duplicated verbatim
  between `FileCache` and `InMemoryCache` (`getMultiple()`, `setMultiple()`,
  `deleteMultiple()`, `has()`, `getDefaultTtl()`, `resolveTtl()` and the
  `$defaultTtl` property) now live in a shared trait used by both classes.
  Behavior-preserving; the storage-specific `get`/`set`/`delete`/`clear`
  implementations are unchanged.

### Code quality

- **SonarCloud code-smell cleanup** (32 issues, behavior-preserving):
  dead stores removed from the binary decoders (the reads that advance the
  buffer offset are kept, the unused assignments are dropped); duplicated
  method bodies now delegate (`decodeBrowseNextResponse`,
  `decodeSetPublishingModeResponse`, `writeDataTypeAttributes`,
  `SecurityPolicy::getDerivedSignatureKeyLength()`/`getKeyDerivationAlgorithm()`);
  `Client::requireSession()` moved into `ManagesSessionTrait` where it is
  used; the unused `$userPrivateKey` parameter dropped from the private
  `SessionService::writeIdentityToken()` (the user token signature is
  written separately); nested ternaries and collapsible `if`s flattened;
  duplicated exception-message literals extracted to private constants;
  `BinaryEncoder::writeNodeId()` gains a defensive `default` that throws
  `EncodingException` on an unknown encoding byte (previously unreachable
  and silently skipped). Only observable change: the unsupported-curve
  message of `loadEcPublicKeyFromBytes()` is now "Unsupported EC curve: …".
  The PascalCase constants in `src/Types` (spec-mandated names) are
  excluded from Sonar rule S115 via `sonar-project.properties`.

### CI

- The test workflow runs in three phases: format check and PHPStan in
  parallel (PHPStan gates the rest), then unit tests (Linux/macOS/Windows ×
  PHP 8.2–8.5), then integration tests. The PHP 8.5 integration leg runs the
  full suite and produces the coverage report; the other legs run the
  integration group only.
- **SonarCloud analysis** enabled for the repository, running CI-based via
  `SonarSource/sonarqube-scan-action` on the PHP 8.5 integration leg
  (`sonar-project.properties`; requires the `SONAR_TOKEN` secret). The scan
  ingests the same `coverage/clover.xml` already sent to Codecov, so
  SonarCloud reports coverage too. The README shows the SonarCloud badges
  (quality gate, ratings, coverage, vulnerabilities, code smells,
  duplicated lines) next to the existing tests/coverage ones.

### Tests

- New `tests/Unit/Security/SecurityHardeningFixesTest.php` (17 tests):
  serverSignature accept/tamper/MITM cases, ApplicationUri match/mismatch/
  opt-out, trust-store SHA-256 content binding, channelId/tokenId mismatch,
  sequence monotonicity (replay, regression, wrap-around), ExtensionObject
  over-consumption guard.

## [v4.4.1] - 2026-06-10

- Bump uanetstandard-test-suite to v1.5.2

### Fixed

- **`AttributeId::DataTypeDefinition` corrected from `26` to `23`** (OPC 10000-6
  Annex A.1 — `26` is `AccessRestrictions`). With the wrong id, servers replied
  `Bad_AttributeIdInvalid` to the DataTypeDefinition read and
  `discoverDataTypes()` silently skipped every custom type, returning `0`.
  Thanks to the community report that caught this.

### Tests

- New `tests/Unit/Types/AttributeIdTest.php` pinning all `AttributeId`
  constants to the values defined in OPC 10000-6 Annex A.1.
- `ClientTypeDiscoveryTest` now decodes the raw ReadRequest captured by
  `MockTransport` and asserts the attributeId actually serialized on the wire
  is `23` (previously the mock never inspected outgoing requests, which is why
  the wrong id went unnoticed).
- Integration `TypeDiscoveryTest` strengthened: `discoverDataTypes()` must now
  find at least 1 custom type on the test server, and a new test verifies that
  a discovered `DynamicCodec` decodes the `PointValue` ExtensionObject without
  any manually registered codec. Requires `uanetstandard-test-suite` v1.5.2+,
  where the custom DataType nodes expose the `DataTypeDefinition` attribute
  and link their encoding nodes via `HasEncoding` (previously `HasComponent`).

## [v4.4.0] - 2026-05-28

- Bump extra-test-suite to v1.2.0
- Bump uanetstandard-test-suite to v1.5.0

Minor release. New `AggregateModule` for client-side aggregate computation, `HistoryModule` gains write access via the OPC UA HistoryUpdate service, the wire transport is now pluggable via `ClientTransportInterface`, a `TcpTransport::fromConnectedSocket()` seam enables the companion [`opcua-client-ext-reverse-connect`](https://github.com/php-opcua/opcua-client-ext-reverse-connect) listener (OPC UA Part 6 §7.1.2.3), two new transport-contract methods (`createProbe` + `isSecureChannelExternal`) plus an `openSecureChannelExternal()` branch open the door for the [`opcua-client-ext-transport-https`](https://github.com/php-opcua/opcua-client-ext-transport-https) `opc.https://` transport (OPC UA Part 6 §7.4), and a new `FileTransferModule` wraps the OPC UA Part 5 File Transfer service set.

### Added — AggregateModule

- **`AggregateModule`** — built-in module (registered by default) that computes
  OPC UA aggregate functions client-side from a raw DataValue buffer. Exposed
  via `Client::__call()` (not in `OpcUaClientInterface`).
- Supported functions: `Interpolate`, `Minimum`, `Maximum`, `Average`, `Count`.
- Two methods:
    - `aggregate(DataValue[], start, end, intervalMs, AggregateFunction, ?AggregateOptions)`
    - `historyAggregate(NodeId|string, start, end, intervalMs, AggregateFunction, ?AggregateOptions)` — fetch raw history + aggregate.
- `AggregateOptions` DTO: `stepped`, `treatUncertainAsBad`, `useSlopedExtrapolation`, `percentDataBad/Good`.
- `StatusCode` extended with `UncertainDataSubNormal`, `BadAggregateInvalidInputs/NotSupported/ConfigurationRejected`, Historian InfoBits (`Calculated`, `Interpolated`, `Partial`, `ExtraData`, `MultiValue`) and `withDataValueInfoBits()` helper.
- 32 unit tests + 6 integration tests against UA-.NETStandard.

### Added — HistoryUpdate

- 9 new methods on `OpcUaClientInterface` / `Client` / `MockClient`, all delegating to `HistoryModule`:
    - `historyInsertData()`, `historyReplaceData()`, `historyUpdateData()` (DataValue[] → int[] per-entry status)
    - `historyDeleteRawModified()` (range → int overall status)
    - `historyDeleteAtTime()` (timestamps → int[])
    - `historyInsertEvent()`, `historyReplaceEvent()`, `historyUpdateEvent()` (selectFields + Variant[][] → int[])
    - `historyDeleteEvent()` (eventIds → int[])
- `PerformUpdateType` enum (Insert/Replace/Update/Remove, OPC UA Part 11 §6.9.2).
- `HistoryUpdateResult` DTO (statusCode + per-operation status codes), WireSerializable.
- `HistoryUpdateService` protocol service.
- `ServiceTypeId::HISTORY_UPDATE_REQUEST = 700`.
- 14 unit tests + 7 integration tests (5 Data ops with strict round-trip assertions against the new `open62541-historizing` server in `php-opcua/extra-test-suite` v1.2.0 — port 24842 — plus 2 protocol-level Event round trips).
- `TestHelper::ENDPOINT_HISTORIZING` + `connectForHistorizing()` factory.

### Added — Events (PSR-14)

5 new event classes dispatched after the corresponding operations:

- `HistoryDataUpdated(client, nodeId, PerformUpdateType, valueCount, operationResults)` — emitted by `historyInsertData/ReplaceData/UpdateData`.
- `HistoryDataDeleted(client, nodeId, kind, statusCode, operationResults)` — emitted by `historyDeleteRawModified` (`kind='rawModified'`) and `historyDeleteAtTime` (`kind='atTime'`).
- `HistoryEventUpdated(client, nodeId, PerformUpdateType, eventCount, operationResults)` — emitted by `historyInsertEvent/ReplaceEvent/UpdateEvent`.
- `HistoryEventDeleted(client, nodeId, eventCount, operationResults)` — emitted by `historyDeleteEvent`.
- `AggregateComputed(client, AggregateFunction, rawInputCount, intervalCount, ?nodeId)` — emitted by `aggregate()` and `historyAggregate()`.

### Added — Pluggable transport

- **`ClientTransportInterface`** — wire-transport contract with 6 methods (`connect`, `send`, `receive`, `setReceiveBufferSize`, `close`, `isConnected`). Lives at `PhpOpcua\Client\Transport\ClientTransportInterface`.
- `TcpTransport` now implements `ClientTransportInterface` — pure additive, no behaviour change.
- `Client::__construct` gains a new optional 28th parameter `?ClientTransportInterface $transport = null` that defaults to `new TcpTransport()` (BC-safe — all existing callers using named args keep compiling).
- `Client::$transport` property is now typed against the interface.
- `ClientBuilder::setTransport(ClientTransportInterface)` + `getTransport(): ?ClientTransportInterface`, plumbed through to the `Client` ctor. Both also declared on `ClientBuilderInterface`.
- `ManagesHandshakeTrait::performDiscoveryHandshake()` parameter now typed against the interface (the discovery probe itself still instantiates `new TcpTransport()` internally).
- `InMemoryTransport` test helper at `tests/Unit/Helpers/InMemoryTransport.php` — records sent messages, replays queued responses, satisfies the contract end-to-end. Doubles as the canonical "how to write a custom transport" example referenced from `docs/extensibility/transport.md`.
- 16 new unit tests (`tests/Unit/Transport/ClientTransportInterfaceTest.php` + `tests/Unit/ClientBuilderTransportTest.php`); full suite stays at 1399 passing.
- New doc page `docs/extensibility/transport.md` covering the contract, when to write a custom transport (and when not — PubSub stays in its own package), wiring via the builder, the `InMemoryTransport` worked example, and the invariant rules each implementation must respect.

### Added — Reverse Connect transport seam

- **`TcpTransport::fromConnectedSocket(mixed $socket, ?float $readTimeout = null): self`** — public factory that wraps a stream socket already in CONNECTED state, bypassing `stream_socket_client()`. The factory takes ownership of the socket; non-resource input raises `ConnectionException`.
- `ManagesConnectionTrait::performConnect()` skips `transport->connect($host, $port)` when `transport->isConnected()` is already `true`. Standard connector flow is unchanged.
- `ClientTransportInterface` is untouched — the factory is on the concrete `TcpTransport`.
- 10 new unit tests (`tests/Unit/Transport/TcpTransportFromConnectedSocketTest.php`) using `stream_socket_server()` over loopback TCP so the suite stays portable on Linux, macOS, and Windows. Full suite at **1426 passing**.
- The listener, RHE parser, whitelist validator, and orchestration live in [`php-opcua/opcua-client-ext-reverse-connect`](https://github.com/php-opcua/opcua-client-ext-reverse-connect). The core only exposes the seam.
- New doc section in `docs/extensibility/transport.md` covering `fromConnectedSocket()`.

### Added — HTTPS transport seam

- **`ClientTransportInterface::createProbe(): self`** — returns a fresh, independent transport sibling for the discovery probe. `Client::connect()` opens a side connection to `GetEndpoints` before the main secure channel; previously the probe was hardcoded to `new TcpTransport()`, which broke when the main transport spoke anything else (e.g. HTTPS).
- **`ClientTransportInterface::isSecureChannelExternal(): bool`** — when `true`, the client skips the OPC UA `OpenSecureChannel` exchange because the transport already wraps the wire in a confidential, authenticated channel (e.g. TLS in HTTPS).
- **`ManagesSecureChannelTrait::openSecureChannelExternal()`** — new branch invoked when `isSecureChannelExternal() === true`. Initialises `SessionService` with synthetic `secureChannelId` / `tokenId` (read-and-discarded by the response decoder), registers all built-in modules against the session via `initServices()`, and skips OPN entirely.
- **`ManagesSecureChannelTrait::closeSecureChannel()`** — early-returns when the transport reports `isSecureChannelExternal() === true`. There is no UA-level `CloseSecureChannel` to send: TLS (or the equivalent lower-layer transport) owns the channel and closes it through its own mechanism.
- **`ManagesHandshakeTrait::performDiscoveryHandshake()`** — short-circuits the probe-side OPN exchange when the probe transport reports `isSecureChannelExternal() === true`.
- `TcpTransport` implements both new methods (`createProbe` returns `new self()`, `isSecureChannelExternal` returns `false`). The test fixture `InMemoryTransport` mirrors the same defaults.
- `tests/Unit/Transport/ClientTransportInterfaceTest.php` updated for the new 8-method contract. Full suite at **1426 passing**.
- The `opc.https://` transport itself (Part 6 §7.4 — binary, JSON, XML-SOAP) lives in the companion package [`php-opcua/opcua-client-ext-transport-https`](https://github.com/php-opcua/opcua-client-ext-transport-https). The core only exposes the seam.

### Added — File Transfer (Part 5)

- **`FileTransferModule`** — 10th default module (registered automatically by `ClientBuilder`). Wraps the six methods of the OPC UA File Transfer service set (Part 5 §C.2) into typed PHP calls. Lives at `PhpOpcua\Client\Module\FileTransfer\FileTransferModule`.
- 6 new methods on `OpcUaClientInterface` / `Client` / `MockClient`:
    - `openFile(NodeId|string $fileNodeId, OpenFileMode|int $mode): int` — returns the server-assigned fileHandle.
    - `closeFile(NodeId|string $fileNodeId, int $fileHandle): void`.
    - `readFile(NodeId|string $fileNodeId, int $fileHandle, int $length): string` — short-reads allowed at EOF (Part 5 §C.2.3).
    - `writeFile(NodeId|string $fileNodeId, int $fileHandle, string $data): void`.
    - `getFilePosition(NodeId|string $fileNodeId, int $fileHandle): int`.
    - `setFilePosition(NodeId|string $fileNodeId, int $fileHandle, int $position): void`.
- **`OpenFileMode` enum** (int-backed bit field: `Read=1, Write=2, EraseExisting=4, Append=8`) + `OpenFileMode::toByte(...)` helper for OR-combining cases. `openFile()` accepts either the enum or a pre-combined Byte.
- **Per-file Method NodeId cache** — each FileType instance carries its own Open/Close/Read/Write/GetPosition/SetPosition Method children. The module resolves them once via `translateBrowsePaths` on first use, then reuses the cached result. Cache is cleared by `Client::disconnect()` (module's `reset()`).
- **Edge-case handling** — non-Good `CallResult` is wrapped in `ServiceException` with the StatusCode mnemonic in the message. New `StatusCode` constants: `BadInvalidState`, `BadFileHandleInvalid`, `BadFileNotOpened`. `BadNotWritable` was already present.
- 4 new event classes dispatched lazily after the corresponding operations:
    - `FileOpened(client, fileNodeId, fileHandle, mode)`
    - `FileClosed(client, fileNodeId, fileHandle)`
    - `FileBytesRead(client, fileNodeId, fileHandle, bytesRead, requestedLength)`
    - `FileBytesWritten(client, fileNodeId, fileHandle, bytesWritten)`
- 17 new unit tests (`tests/Unit/Module/FileTransfer/FileTransferModuleTest.php`) covering registration, Open with enum / Byte mode, per-method Variant typing on the wire, error propagation from both translate and call paths, per-(file, method) cache hits, dispatch via Closure pattern. Full suite stays at **1416 passing**.
- 6 integration tests (`tests/Integration/FileTransferTest.php`) against `uanetstandard-test-suite` v1.3.0 fixtures on port 4840: Open/Read/Close on `ReadOnlyFile`, empty-file read, chunked 256 KB drain on `LargeFile`, round-trip on `WritableFile`, GetPosition/SetPosition cooperation, `BadNotWritable` on attempted Write of a read-only file. Each test self-skips if the fixture is missing (server v < 1.3.0).
- New doc page `docs/operations/file-transfer.md` covering the six methods, the `OpenFileMode` enum, examples for read/chunked-read/overwrite, Method NodeId caching strategy, failure modes, dispatched events. Cascading updates in `docs/index.md`, `docs/overview.md` (9 → 10 modules), `docs/extensibility/modules.md` (nine → ten + new row), `docs/reference/client-api.md` (new "File Transfer" divider), `docs/observability/event-reference.md` (52 → 56), `docs/reference/enums.md` (new `OpenFileMode` section).

### Added — File Transfer · FileDirectoryType wrappers

- 4 new methods on `OpcUaClientInterface` / `Client` / `MockClient` covering OPC UA Part 5 §C.3 (the `FileDirectoryType` management surface):
    - `createDirectory(NodeId|string $directoryNodeId, string $directoryName): NodeId`.
    - `createFileInDirectory(NodeId|string $directoryNodeId, string $fileName, bool $requestFileOpen = false): CreateFileResult`. Returns a two-tuple `(NodeId, fileHandle)`; `fileHandle` is `0` when the caller did not also ask to open the file.
    - `deleteFileSystemObject(NodeId|string $directoryNodeId, NodeId|string $targetNodeId): void`.
    - `moveOrCopyFileSystemObject(NodeId|string $directoryNodeId, NodeId|string $sourceNodeId, NodeId|string $targetDirectoryNodeId, bool $createCopy, string $newName = ''): NodeId`. Both move (`createCopy = false`, source removed) and copy (`createCopy = true`, source preserved) are supported.
- **`CreateFileResult` DTO** (readonly, `WireSerializable`) — registered on the wire registry by the module's `registerWireTypes()`.
- Method NodeId resolution uses the same per-`(directory, method)` cache as the FileType six.
- Cascading updates in `docs/operations/file-transfer.md` (new "FileDirectoryType" section with the `CreateFileResult` DTO + move-vs-copy worked examples) and `docs/reference/client-api.md` (four new `@method` lines under the existing "File Transfer" divider).

### Added — DataValue type accessor

- **`DataValue::$type`** (`public readonly ?BuiltinType`) — derived from the inner `Variant` at construction time. Mirrors what was previously only reachable as `$dv->getVariant()->type`, removing the dependency on the `@deprecated` `getVariant()` method and on `DataValue::$value` (which is private — the deprecation note's "use `->value` instead" wording cannot be acted on directly).
- **`DataValue::getType(): ?BuiltinType`** — symmetric with the existing `getValue()`: one returns the unwrapped value, the other the OPC UA data type of that value. Returns `null` when the `DataValue` was constructed without a `Variant` (e.g. a `DataValue::bad($statusCode)` fault).
- The new accessor is what GitHub Discussion #9 raised — discovering the `BuiltinType` of a read result previously meant `$client->read($id)->getVariant()->type`. Now `$client->read($id)->type` (or `->getType()`) covers the same need with one less hop.
- 3 new unit tests in `tests/Unit/Types/TypesTest.php` (encode-fixture, `null`-Variant case, parametric across every `BuiltinType` case). Full suite stays at **1429 passing**.
- Doc cascade: `docs/types/data-value-and-variant.md` (new symmetric section + null-Variant pitfall updated), `llms.txt` / `llms-full.txt` (DataValue surface), the `opcua-client` v4.4.0 skill's `references/TYPES.md` + `references/ARCHITECTURE.md` + `references/PITFALLS.md`.

## [v4.3.2] - 2026-05-15

Patch release. Closes the remaining `BadIdentityTokenInvalid (0x80200000)`
failures on servers that advertise multiple per-policy UserName tokens
(open62541, Siemens TIA, KEPServerEX, B&R). No public API changes.

### Compliance

- **UserName / Certificate `UserTokenPolicy` selection now matches the
  SecureChannel.** `extractTokenPolicies` overwrote the policyId on every
  iteration, so on servers exposing one UserName policy per algorithm the
  last (`UserName_Aes256Sha256RsaPss_Token`) always won regardless of the
  channel. Selection now prefers an exact `SecurityPolicyUri` match, then
  empty (per spec means "use channel policy"), then the strongest
  client-supported policy. Reported by @H4rw3y5ag3 in discussion #5.
- **UserName password is now encrypted with `UserTokenPolicy.SecurityPolicyUri`
  even on SecureChannel = None** (OPC UA Part 4 §7.41).
  `writeUsernameIdentityToken` previously sent plaintext whenever the channel
  was None, which servers like Siemens TIA reject. Encryption is performed
  against the server certificate already obtained via discovery. Reported by @H4rw3y5ag3 in discussion #5.

### Added

- `Protocol\SessionService::setUserTokenEncryptionContext(?string $serverCertDer, ?MessageSecurity $messageSecurity)`
  — injects the crypto material needed to encrypt the UserName token
  independently of the SecureChannel state.
- `Protocol\SessionService::setUserTokenPolicyIds()` gained an optional
  fourth parameter `?string $usernameTokenSecurityPolicyUri`.

### Diagnostics

- `scripts/diagnose.php` redacts the configured credentials as `<username>` /
  `<password>` (word-boundary regex on the username) and applies redaction
  inside the logger as well, so credentials no longer leak through the
  `trace` field of `getTraceAsString()`.

## [v4.3.1] - 2026-05-12

Patch release. Completes the v4.3.0 compliance work on identity-token policyId
discovery. No public API changes.

### Compliance

- **UserName and Certificate policyId discovery.** Previously the client only
  triggered `GetEndpoints` discovery when the server certificate or the
  anonymous policyId were unknown. If `anonymousPolicyId` was already cached,
  a subsequent connection with UserName or Certificate credentials skipped
  discovery and fell back to the hardcoded defaults (`"username"`,
  `"certificate"`) from `SessionService`. Servers that publish non-standard
  policyIds (open62541, Siemens S7, several COTS PLCs) rejected
  `ActivateSession` with `BadIdentityTokenInvalid (0x80200000)`. The
  discovery trigger in `Client\ManagesConnectionTrait::performConnect` now
  also fires when `usernamePolicyId` or `certificatePolicyId` is null. This
  completes the v4.3.0 anonymous-policyId compliance fix for the remaining
  two identity token types. Reported in discussion #5.

## [v4.3.0] - 2026-04-23

This is a **consolidation release**. For end users the only action required is
to flush any persistent cache on upgrade. The public `Client`, `ClientBuilder`,
and `ClientKernelInterface` surfaces are unchanged (only additive) — with one
visible behaviour change: `NodeManagementModule` is back in the default module
list (see *Changed* below).

### Compliance

- **ECC sequence numbers now follow OPC UA 1.05.4 (Part 6 §6.7.2.4).** For ECC
  policies the first sequence number is `0` (was `1`) and wraps at
  `UInt32.MaxValue`. RSA is unchanged. Compatible with both pre- and
  post-`d188383` UA-.NETStandard servers. No public API change. Covered by 12
  new tests in `tests/Unit/Security/SecureChannelSequenceNumberTest.php`.
- **`RequestHeader.timestamp` is now a valid `UtcTime`.** Per OPC UA 1.05 Part 4 §7.33 the field is 100-ns ticks since 1601-01-01; the client was writing `0` (which decodes to 1601-01-01), so servers with `verifyRequestTimestamp` enabled (e.g. open62541) rejected every request with `BadInvalidTimestamp (0x80230000)`. Fixed in all 7 call sites that build a RequestHeader: `Protocol/AbstractProtocolService::writeRequestHeader`, `Protocol/SessionService` (CreateSession + ActivateSession, secure + non-secure variants), `Protocol/SecureChannelRequest` (OpenSecureChannel), `Security/SecureChannel` (OPN inner), `Client/ManagesSessionTrait` (CloseSession), `Client/ManagesSecureChannelTrait` (CloseSecureChannel). Now every RequestHeader carries `writeDateTime(new \DateTimeImmutable())`.
- **Anonymous `policyId` is now discovered for all security modes.** `Client\ManagesConnectionTrait::performConnect` guarded the GetEndpoints discovery call with `$isSecure`, so with `SecurityPolicy::None` the client never read the server's advertised `UserTokenPolicy[0].policyId` and fell back to a hardcoded `"anonymous"` — the value UA-.NETStandard happens to use. Other servers (open62541: `"open62541-anonymous-policy"`) replied with `BadIdentityTokenInvalid (0x80200000)`. Discovery now runs whenever either the server certificate or the anonymous policy ID is still unknown, independent of the security mode. The cert-required-but-missing error is still raised only when the connection actually needs a cert.
- **NodeManagement service type IDs now reference the DefaultBinary encoding.** `Protocol\ServiceTypeId::{ADD_NODES,ADD_REFERENCES,DELETE_NODES,DELETE_REFERENCES}_REQUEST` held the abstract `*Request` DataType NodeIds (`486 / 492 / 498 / 504`); the binary protocol dispatches on the `*Request_Encoding_DefaultBinary` object NodeIds (`488 / 494 / 500 / 506`). Browse / Read / Write were already correct. The bug never surfaced in CI because UA-.NETStandard replies with `ServiceFault` to unsupported services and the client's former crash-on-ServiceFault (`EncodingException: Buffer underflow`) masked the wrong-type-id symptom.

The three `RequestHeader` / discovery / type-id items above were latent wire-format bugs — all three had no visible effect against UA-.NETStandard (permissive enough to tolerate them) and only surfaced once integration testing reached open62541 (see *CI* below).

### Security (BREAKING for persistent caches)

- **Removed `unserialize()` from every cache code path.** `FileCache`, the
  `Client` cache runtime, and the module-level cache writes now go through
  `Cache\WireCacheCodec` — plain JSON gated by the existing `Wire\WireTypeRegistry`
  allowlist. Prevents PHP object-injection attacks on cache backends writable
  by an untrusted party.
- Pre-v4.3.0 cache entries are discarded on first access (cache miss +
  refetch). Flush persistent caches on upgrade to avoid the transient
  cold-cache period.
- New: `Cache\CacheCodecInterface`, `Cache\WireCacheCodec`, `Exception\CacheCorruptedException`.
- `Types\StructureDefinition` and `Types\StructureField` now implement
  `Wire\WireSerializable` (they are cached by `discoverDataTypes()`).

### Added

- `ClientBuilder::setCacheCodec(?CacheCodecInterface)` — override the default
  codec. Omit to get the secure `WireCacheCodec` default.
- `CoreWireTypes::registerForCache(WireTypeRegistry)` — register only the
  types actually cached (subset of `::register()`).
- `ClientKernelInterface::getCacheCodec(): CacheCodecInterface` — additive;
  third-party implementations of the interface must add the method.
- **Client-side `ServiceFault` decoding.** When a server returns a top-level `ServiceFault` (TypeId `ns=0;i=397`, OPC UA 1.05 Part 4 §7.35) the client now raises `ServiceException` carrying the `ResponseHeader.ServiceResult` instead of reading past the empty fault body and throwing the misleading `EncodingException: Buffer underflow: need 4 bytes, have 0`. New helper `Protocol\ServiceFault::throwIf(NodeId, int)` is invoked from `AbstractProtocolService::readResponseMetadata()` (covers every module service in one hook) and from the two `SessionService` decoders that have dedicated read paths (`decodeCreateSessionResponse` / `decodeActivateSessionResponse`). New constant `Protocol\ServiceTypeId::SERVICE_FAULT = 397`.
- **`Exception\ServiceUnsupportedException`** — dedicated subclass of `ServiceException`, raised by `ServiceFault::throwIf` specifically when the `ServiceResult` is `BadServiceUnsupported (0x800B0000)`. Lets callers distinguish "this server does not implement this service set" from other transport-level faults without string-matching on the exception message. Extends `ServiceException`, so existing handlers continue to match.

### Fixed

- Cleaned up dead `executeWithRetry()` code in the (now-removed) concrete
  `Kernel\ClientKernel`. `Client\ManagesConnectionTrait::executeWithRetry()`
  is the single source of truth. The old method logged "retrying" and
  re-threw without calling `reconnect()`, so no behaviour change for users.
- `ManagesHandshakeTrait::performDiscoveryHandshake()` now recognises an `ERR` response during the HEL/ACK exchange and raises the same `HandshakeException("Server error during handshake: [<code>] <message>")` as the main handshake. Previously the discovery path threw a generic `MessageTypeException("Expected ACK response, got: ERR")`, which was less informative and became the observed error whenever the main connect was preceded by discovery.

### Changed

- **Removed the unused `Kernel\ClientKernel` concrete class.** It was never
  instantiated at runtime — `Client` implements `ClientKernelInterface`
  itself. The interface is unchanged. Third-party code mocking the concrete
  class in tests should switch to mocking the interface.
- **`NodeManagementModule` is back in `ClientBuilder::defaultModules()`.** With `ServiceFault` decoding and `ServiceUnsupportedException` in place, the module is wired unconditionally — the builder does not probe the server at connect time, so there is zero added latency or network traffic for users who never call NodeManagement. If the server does not implement the service set, the **first** call to `addNodes()` / `deleteNodes()` / `addReferences()` / `deleteReferences()` raises `ServiceUnsupportedException("Server returned ServiceFault: 0x800B0000 BadServiceUnsupported")`; subsequent calls behave identically. Default module count is now 8 (was 7 in v4.2.x, 8 in v4.1.x and earlier).

### CI

- **open62541 test server consumed via [`php-opcua/extra-test-suite@v1.0.0`](https://github.com/php-opcua/extra-test-suite).** New sibling repo that ships a docker-compose stack of OPC UA servers not covered by `uanetstandard-test-suite` (`open62541` with `NodeManagement` on `:24840`, room for Prosys / Milo / node-opcua in future minor releases). Pre-built images are published to GHCR on tag push; every matrix leg of the `integration` job consumes them via the composite action — `docker compose pull` + `up -d` with a CI-specific override that sets `restart: "no"` (the base compose uses `restart: unless-stopped` for dev machines). Mandatory on every leg, not an opt-in per PHP version — same treatment as `uanetstandard-test-suite`. Warm step time ≈ 10–15 s vs the 3–5 min that an in-repo build from source would have required. No endpoint env var is threaded through the workflow: port `24840` is part of the suite's versioned contract and `TestHelper::ENDPOINT_NODE_MANAGEMENT` hardcodes
  it, mirroring the `ENDPOINT_NO_SECURITY` / `ENDPOINT_USERPASS` / … constants used for `uanetstandard-test-suite`.
- **`composer format:check` promoted to a dedicated, non-blocking `format` job.**

### Testing

- Expanded unit coverage with new and extended test files across `Cache`,
  `Security`, `Types`, `Module`, `Wire`, `Client`, and `Testing` namespaces.
- `tests/Unit/Protocol/ServiceFaultTest.php` — 9 cases covering positive detection, status-code preservation, non-fault typeIds, namespace-0 guard, string-identifier guard, buggy-good-status edge case, `ServiceUnsupportedException` for `BadServiceUnsupported`, base `ServiceException` for other statuses, subclass-of-`ServiceException` backward compatibility.
- `tests/Unit/ClientBuilder/ModuleBuilderTest.php` — updated to reflect the 8-module default.
- `tests/Integration/NodeManagementTest.php` — six tests un-skipped, tagged `->group('integration')` (no dedicated `node-management` group — the `extra-test-suite` dependency is mandatory, just like `uanetstandard-test-suite`). Run whenever the caller starts both suites (locally) or uses both composite actions (CI); there is no env-var gate and no skip. New-node namespace switched from `2` (UA-.NETStandard-specific) to `1` (standard Application namespace).
- `tests/Integration/Helpers/TestHelper::ENDPOINT_NODE_MANAGEMENT` (constant) and `connectForNodeManagement()` (helper) — both now resolve the endpoint from a hardcoded `opc.tcp://localhost:24840`, matching `ENDPOINT_NO_SECURITY` / `ENDPOINT_USERPASS` / … in shape. The module is in the client defaults, so the helper is a one-liner `ClientBuilder::connect(self::ENDPOINT_NODE_MANAGEMENT)`.

## [v4.2.0] - 2026-04-17

### Added

- **Wire-serialization infrastructure for cross-process IPC.** New `PhpOpcua\Client\Wire` namespace that lets value-objects travel across a JSON-based RPC boundary (e.g. the `opcua-session-manager` daemon ↔ `ManagedClient`) with an explicit `__t` type allowlist enforced at decode time.
    - **`WireSerializable` interface** — contract for DTO classes that know how to emit their own payload (`jsonSerialize(): array`) and reconstruct from it (`static fromWireArray(array): static`), plus declare a stable short wire id (`static wireTypeId(): string`).
    - **`WireTypeRegistry`** — the security gate. Encodes arbitrary PHP values recursively, wrapping each `WireSerializable` / `BackedEnum` / pure `UnitEnum` / `DateTimeImmutable` value with an explicit `__t` discriminator. Decoding rejects any `__t` that is not explicitly registered, so typed payloads cannot instantiate unknown classes. Enum support covers both backed (`::from($scalar)`) and pure (`cases()` name-scan) variants. Reserved ids (empty, `DateTime`) and id/class collisions throw `EncodingException` at registration time.
    - **`CoreWireTypes::register()`** — idempotent helper that installs the cross-cutting core types on a registry: `NodeId`, `QualifiedName`, `LocalizedText`, `DataValue`, `Variant`, `ExtensionObject`, `BrowseNode`, `ReferenceDescription`, `EndpointDescription`, `UserTokenPolicy` + enums `BuiltinType`, `NodeClass`, `BrowseDirection`, `ConnectionState`.
    - **All built-in module DTOs implement `WireSerializable`:** `SubscriptionResult`, `TransferResult`, `MonitoredItemResult`, `MonitoredItemModifyResult`, `PublishResult`, `SetTriggeringResult`, `CallResult`, `BrowsePathResult`, `BrowsePathTarget`, `BrowseResultSet`, `AddNodesResult`, `BuildInfo`. Byte strings inside `Variant::ByteString` and `ExtensionObject::body` are base64-wrapped so that JSON can carry arbitrary binary payloads without mutation.
    - **`ServiceModule::registerWireTypes(WireTypeRegistry): void`** — optional hook (default no-op) that every built-in service module overrides to register the DTOs it emits. Third-party modules override to make their own DTOs transparently reachable through `ManagedClient::__call()`.
    - **`ModuleRegistry::buildWireTypeRegistry()`** — orchestrator that returns a fresh registry populated with the core types plus every loaded module's declared types. Used on both the daemon (to decide what it accepts / emits) and on `ManagedClient` (to mirror the daemon's allowlist after the `describe` handshake).
- **`OpcUaClientInterface::getRegisteredMethods(): string[]`** and **`::getLoadedModules(): class-string[]`** — two introspection methods that expose the method / module surface of the underlying client. Implemented on `Client` (reads the internal method-handlers map + module registry), `MockClient` (interface-reflection default), and `ManagedClient` (from the cached `describe` response).
- **Kernel + ServiceModule architecture.** The `Client` now delegates all OPC UA service operations to self-contained `ServiceModule` classes, replacing the trait-based approach. Each module encapsulates its protocol services, DTOs, and methods in a single directory.
- **`ClientKernel`** (`src/Kernel/ClientKernel.php`) — shared infrastructure API for all modules: `executeWithRetry()`, `ensureConnected()`, `nextRequestId()`, `send()`, `receive()`, `unwrapResponse()`, `createDecoder()`, `resolveNodeId()`, `getAuthToken()`, `dispatch()`, `logContext()`.
- **`ClientKernelInterface`** (`src/Kernel/ClientKernelInterface.php`) — public contract for the kernel infrastructure that modules depend on.
- **`ServiceModule`** abstract base class — each module implements `register()`, `boot()`, `reset()`, and optionally `requires()` for dependency declaration.
- **`ModuleRegistry`** — manages module lifecycle with topological dependency sort, method conflict detection, and ordered boot/reset.
- **8 built-in modules:** `ReadWriteModule`, `BrowseModule`, `SubscriptionModule`, `HistoryModule`, `NodeManagementModule`, `TranslateBrowsePathModule`, `ServerInfoModule`, `TypeDiscoveryModule`.
- **`ClientBuilder::addModule()`** — register a custom third-party module.
- **`ClientBuilder::replaceModule()`** — swap a built-in module with a custom implementation.
- **`Client::hasMethod(string): bool`** and **`Client::hasModule(string): bool`** — runtime introspection for registered methods and modules.
- **`OpcUaClientInterface::hasMethod()`** and **`OpcUaClientInterface::hasModule()`** — added to the public API contract.
- **`ModuleConflictException`** — thrown when two modules try to register the same method name (use `replaceModule()` to intentionally swap).
- **`MissingModuleDependencyException`** — thrown when a module's `requires()` dependencies are not satisfied.
- **`MockClient::hasMethod()`** and **`MockClient::hasModule()`** — added to match the updated interface.

### Changed

- **`Client` is now a thin proxy.** All built-in service methods (read, write, browse, etc.) are concrete, fully typed one-liners that delegate to the registered module handler. `__call()` is used **only** for custom third-party module methods not in the interface.
- **Module-specific DTOs co-located with their module.** Types used by a single module now live in the module's namespace instead of `Types\`. Shared types (`NodeId`, `DataValue`, `Variant`, `StatusCode`, etc.) remain in `Types\`.
- **Module-specific protocol services co-located with their module.** Each module contains its own protocol service class. Shared base class `AbstractProtocolService` and `ServiceTypeId` remain in `Protocol\`.
- **`MockClient`** implements the full `OpcUaClientInterface` and keeps its existing handler/tracking API unchanged.
- **`NodeManagementModule` is no longer registered by `ClientBuilder` by default.** The module, its public API (`addNodes`, `deleteNodes`, `addReferences`, `deleteReferences`), and its unit tests remain shipped and tested, but `ClientBuilder::defaultModules()` omits it until integration coverage is available. UA-.NET Standard — which powers every server in `uanetstandard-test-suite` — does not implement the NodeManagement service set and replies with a top-level `ServiceFault` (`0x800B0000 BadServiceUnsupported`) that the current decoders do not surface as a `ServiceException`. Consumers targeting servers that do implement the service set can opt in with `ClientBuilder::addModule(new NodeManagementModule())`. The six integration tests in `tests/Integration/NodeManagementTest.php` are marked `->skip(...)` with a pointer to `ROADMAP.md`, which now tracks the re-enablement plan.

### Also added

- **Server BuildInfo convenience methods.** Six new methods on `OpcUaClientInterface` for quick access to standard OPC UA Server BuildInfo nodes (mandatory on every server):
    - `getServerProductName()` — reads `ns=0;i=2262`, returns `?string`
    - `getServerManufacturerName()` — reads `ns=0;i=2263`, returns `?string`
    - `getServerSoftwareVersion()` — reads `ns=0;i=2264`, returns `?string`
    - `getServerBuildNumber()` — reads `ns=0;i=2265`, returns `?string`
    - `getServerBuildDate()` — reads `ns=0;i=2266`, returns `?DateTimeImmutable`
    - `getServerBuildInfo()` — reads all five nodes in a single `readMulti()` call, returns a `BuildInfo` DTO
- **New `BuildInfo` readonly DTO** (`PhpOpcua\Client\Types\BuildInfo`) with five public properties: `productName`, `manufacturerName`, `softwareVersion`, `buildNumber`, `buildDate`.
- **New `ManagesServerInfoTrait`** (`src/Client/ManagesServerInfoTrait.php`) encapsulating the server info logic.
- **MockClient** supports all six server info methods with **pre-populated defaults** (`MockServer`, `php-opcua`, `1.0.0`, `1`, `2026-01-01`). Override any field via `onRead('i=2262', ...)` — same pattern as all other mock nodes.
- **NodeManagement Services.** Four new methods on `OpcUaClientInterface` for dynamic address space modification on servers that support it:
    - `addNodes(array $nodesToAdd)` — add one or more nodes, returns `AddNodesResult[]` (status code + server-assigned NodeId per node). Supports all 8 node classes (Object, Variable, Method, ObjectType, VariableType, ReferenceType, DataType, View) with class-specific attributes encoded automatically as ExtensionObject.
    - `deleteNodes(array $nodesToDelete)` — delete nodes, returns `int[]` status codes.
    - `addReferences(array $referencesToAdd)` — add references between nodes, returns `int[]` status codes.
    - `deleteReferences(array $referencesToDelete)` — delete references, returns `int[]` status codes.
- **New `AddNodesResult` readonly DTO** (`PhpOpcua\Client\Types\AddNodesResult`) with `statusCode` and `addedNodeId` properties.
- **New `NodeManagementService`** protocol class (`src/Protocol/NodeManagementService.php`) handling binary encoding/decoding for all four services.
- **New `ManagesNodeManagementTrait`** (`src/Client/ManagesNodeManagementTrait.php`) encapsulating node management operations.
- **MockClient** supports all four node management methods with sensible defaults (Good status codes, echoed NodeIds).

### Fixed

- **`Client::resolveNodeId()` no longer misclassifies NodeId strings whose identifier contains slashes as browse paths.** Servers based on the UA-.NET Standard stack routinely expose string NodeIds like `ns=1;s=TestServer/Dynamic/Counter`. The previous heuristic (`str_contains($nodeId, '/')`) treated any slash-bearing string as a browse path and dispatched to `TranslateBrowsePathModule`, producing `ServiceException: 0x806F0000 (BadNotFound)` on every read/write/browse of such nodes. The resolver now matches the OPC UA NodeId grammar first (`/^(ns=\d+;)?[isgb]=/`) and only falls back to the browse-path handler when the string does not look like a NodeId and contains a `/`. Explicit `startingNodeId` arguments continue to route through the browse-path handler. Six new unit tests in `tests/Unit/ClientResolveNodeIdTest.php` cover the dispatch table (`ns=N;s=a/b/c`, `s=a/b/c`, `ns=0;i=N`, `/Objects/Server` browse path, startingNodeId override, and passthrough of `NodeId` instances).
- **Client method handlers survive a disconnect / reconnect cycle.** Previously `resetConnectionState()` cleared `methodHandlers` on `disconnect()`, so any call into a thin-proxy method (`read`, `browse`, `write`, …) after disconnect triggered `Error: Value of type null is not callable` instead of the documented `ConnectionException('Not connected: call connect() first')`. The handler map is now preserved across the reset; the module closure runs, hits `$this->kernel->ensureConnected()`, and raises the correct exception. `registerMethod()` was updated to allow the same owner to re-register its methods on reconnect without triggering `ModuleConflictException`; cross-module conflicts still throw.
- **Windows compatibility for `FileTrustStore` and `FileCache`.** Replaced all hardcoded `/` path separators with `DIRECTORY_SEPARATOR` in both classes. `FileTrustStore::defaultBasePath()` now detects Windows via `PHP_OS_FAMILY` and uses `%APPDATA%\opcua` (with `%LOCALAPPDATA%` and `sys_get_temp_dir()` fallbacks) instead of the Unix-only `~/.opcua`. `rtrim()` calls now strip both `/` and `\` to handle paths from either OS. All affected test files updated accordingly.
- **Windows test compatibility.** Added `->skipOnWindows()` to 8 unit tests that rely on `pcntl_fork()` (Unix-only extension) or platform-specific socket behavior (`fwrite()` on a closed socket does not fail immediately on Windows). Affected files: `ClientHandshakeErrorTest.php` (2 tests), `ClientDiscoveryCoverageTest.php` (5 tests), `TcpTransportCoverageTest.php` (1 test).

### Changed

- **CI workflow now tests on macOS and Windows.** Unit tests run on `ubuntu-latest`, `macos-latest`, and `windows-latest` across PHP 8.2–8.5 (12 combinations). Integration tests remain Ubuntu-only (require Docker for OPC UA test servers).
- **Updated `codecov/codecov-action` from v5 to v6** to resolve Node.js 20 deprecation warnings on GitHub Actions runners.

## [v4.1.1] - 2026-04-13

### Fixed

- **Cache serialization compatibility with restricted `allowed_classes`.** `cachedFetch()` now wraps values as safe strings (base64-encoded serialized data) before storing them in the PSR-16 cache. The cache backend only ever sees plain strings, which are not subject to `allowed_classes` restrictions. This fixes the `__PHP_Incomplete_Class` error that occurred on cache hit when the backend called `unserialize()` with `allowed_classes => false` — most notably the default behavior in **Laravel 13** (`serializable_classes => false` in `config/cache.php`). Legacy (unwrapped) cached values are handled transparently for backward compatibility. ([#1](https://github.com/php-opcua/opcua-client/issues/1), [php-opcua/laravel-opcua#1](https://github.com/php-opcua/laravel-opcua/issues/1))

## [v4.1.0] - 2026-04-13

### Added

- **ECC security policies: `ECC_nistP256`, `ECC_nistP384`, `ECC_brainpoolP256r1`, and `ECC_brainpoolP384r1`.** Full Elliptic Curve Cryptography support for OPC UA secure channels, including (see [ECC disclaimer](doc/10-security.md) and [1.05.4 compliance roadmap](ROADMAP.md#ecc-1054-compliance)):
    - ECDSA signatures (SHA-256 / SHA-384) for OpenSecureChannel (sign-only, no asymmetric encryption)
    - ECDH ephemeral key agreement for symmetric key derivation
    - HKDF-SHA256 / HKDF-SHA384 key derivation with mode-dependent salt (replaces P_SHA for ECC)
    - HMAC-SHA256 / HMAC-SHA384 symmetric signing for MSG messages
    - AES-128-CBC (P-256) / AES-256-CBC (P-384) symmetric encryption
    - Auto-generated ECC certificates when no client certificate is provided (NIST P-256/P-384 or Brainpool P-256/P-384)
    - Username/password authentication via `EccEncryptedSecret` protocol (ECDH + AES + ECDSA signature)
    - `ECDHPolicyUri` request in CreateSession `AdditionalHeader` to obtain server ephemeral key
    - Parsing of `ECDHKey` (EphemeralKeyType) from server's `AdditionalHeader` response
    - Raw R||S ECDSA signature format conversion (DER to/from raw) for OPN, ActivateSession, and EncryptedSecret
- **New `SecurityPolicy` enum cases:** `EccNistP256`, `EccNistP384`, `EccBrainpoolP256r1`, `EccBrainpoolP384r1` with methods `isEcc()`, `getEcdhCurveName()`, `getEphemeralKeyLength()`.
- **New `MessageSecurity` methods:** `computeEcdhSharedSecret()`, `deriveKeysHkdf()`, `generateEphemeralKeyPair()`, `loadEcPublicKeyFromBytes()`, `ecdsaDerToRaw()`, `ecdsaRawToDer()`.
- **New `CertificateManager` methods:** `getKeyType()`, ECC certificate generation via optional `$eccCurveName` parameter on `generateSelfSignedCertificate()`.
- **7 new NIST ECC integration tests** against the `uanetstandard-test-suite` ECC server (port 4848): P-256 Sign, P-256 SignAndEncrypt (anonymous + admin + read), P-384 SignAndEncrypt (anonymous + admin), P-384 Sign.
- **7 new Brainpool ECC integration tests** against the `uanetstandard-test-suite` Brainpool server (port 4849): brainpoolP256r1 Sign, brainpoolP256r1 SignAndEncrypt (anonymous + admin + read), brainpoolP384r1 SignAndEncrypt (anonymous + admin), brainpoolP384r1 Sign.

- **5 new granular exception classes** for more precise error handling (all backward-compatible — extend existing exceptions):
    - `OpenSslException` (extends `SecurityException`) — thrown when an OpenSSL function returns false.
    - `SignatureVerificationException` (extends `SecurityException`) — thrown when OPN or MSG signature verification fails.
    - `UnsupportedCurveException` (extends `SecurityException`) — thrown for unsupported ECC curves, with `$curveName` property.
    - `MessageTypeException` (extends `ProtocolException`) — thrown when the server responds with an unexpected message type, with `$expected` and `$actual` properties.
    - `HandshakeException` (extends `ProtocolException`) — thrown when the HEL/ACK handshake fails with a server error, with `$errorCode` property.
- **`CertificateParseException`** (extends `SecurityException`) — thrown for missing fields in parsed certificates.
- **ECC disclaimer** in README and Security documentation noting that no commercial OPC UA vendor supports ECC endpoints yet, and the implementation is tested exclusively against UA-.NETStandard.
- **ECC 1.05.4 compliance section** in ROADMAP with detailed analysis of `LegacySequenceNumbers` and per-message IV requirements.

### Changed

- **Unit test coverage raised to 99%+.** Added 200+ unit tests across all source files. Every `src/` class and trait now has dedicated coverage — Client traits, Security (SecureChannel, MessageSecurity, CertificateManager), Protocol (SessionService, MonitoredItemService), TrustStore (FileTrustStore), Cache (FileCache), and Types (DataValue).
- **Test infrastructure reorganized.** Eliminated `*BoostTest.php` files. Extracted shared test helpers into `tests/Unit/Helpers/ClientTestHelpers.php`. Each source class now has its tests in the matching path (`src/Foo/Bar.php` → `tests/Unit/Foo/BarTest.php`).
- **Exception hierarchy granularized.** Generic `SecurityException` and `ProtocolException` throws replaced with specific subclasses (`OpenSslException`, `SignatureVerificationException`, `UnsupportedCurveException`, `MessageTypeException`, `HandshakeException`). All existing `catch (SecurityException)` and `catch (ProtocolException)` code continues to work unchanged.
- **`EnsuresOpenSslSuccess` trait.** Extracted the duplicated `ensureNotFalse()` method from `CertificateManager` and `MessageSecurity` into a shared trait in `src/Security/EnsuresOpenSslSuccess.php`. Now throws `OpenSslException` instead of generic `SecurityException`.
- **`MessageSecurity::getCoordinateSize()`.** Extracted duplicated EC coordinate size match expression into a reusable private method.
- **Diagnostic info parsing in `BrowseService` and `WriteService`.** Replaced manual byte-reading loops with `$decoder->skipDiagnosticInfoArray()` for correct OPC UA DiagnosticInfo format parsing.
- **Removed all inline comments from function bodies** per CONTRIBUTING.md guidelines. Extracted `SessionService::readEccServerEphemeralKey()` to replace commented ECC key parsing logic.
- **Removed `glob() === false` dead branches** in `FileTrustStore` and `FileCache` — `glob()` never returns `false` on Linux with a valid pattern.
- **`FileTrustStore::parseCertificateInfo` changed from `private` to `protected`** to enable proper subclass-based testing.
- **`FileTrustStore::throwCertificateParseExceptionIfNull`** — new protected method replacing nullable ternary operators for certificate date fields, with dedicated `CertificateParseException`.

## [v4.0.3] - 2026-04-07

### Added

- **AI-Ready documentation.** Added `llms-skills.md` with 15 task-oriented recipes for AI coding assistants (connect, read, write, browse, subscribe, security, session manager, Laravel, testing, history, methods, types, logging, events, troubleshooting). Designed to be fed to Claude, Cursor, Copilot, ChatGPT, and other AI tools so they can generate correct code for the php-opcua ecosystem.
- Added AI-Ready section to README with instructions for integrating with Claude Code, Cursor, GitHub Copilot, and other AI tools.

## [v4.0.2] - 2026-04-02

### Changed

- **Migrated test infrastructure from `opcua-test-suite` to `uanetstandard-test-suite`.** Integration tests now run against the [OPC Foundation UA-.NETStandard](https://github.com/OPCFoundation/UA-.NETStandard) reference implementation instead of node-opcua. This is the de facto standard OPC UA stack, maintained by the same organization that defines the specification.
- Updated GitHub Actions workflow to use `php-opcua/uanetstandard-test-suite@v1.1.0`.
- Updated certificate paths in `TestHelper.php` to point to the new test suite.

### Added

- **Certificate validation integration tests (`CertificateValidationTest.php`).** New tests that verify real certificate validation against the strict server (port 4842, no auto-accept):
    - Trusted client certificate connects successfully.
    - Untrusted self-signed certificate is rejected.
    - Anonymous connection without credentials is rejected.
    - Self-signed certificate without OPC UA SAN is rejected even on auto-accept server.

### Fixed

- Fixed `TrustedCertsDir` path in the test server — client certificates were not being loaded into the server's trust store, meaning certificate validation on port 4842 was never actually enforced.

## [v4.0.1] - 2026-03-30

### Added

- **Comprehensive debug logging for all OPC UA service calls.** Every request sent to and response received from the server is now logged at `DEBUG` level via PSR-3, enabling full observability of the client–server communication. Previously, only a few operations (connection lifecycle, type discovery, retry logic) were logged. The following traits now include request/response logging:
    - **ManagesBrowseTrait** — `GetEndpoints`, `Browse`, `BrowseNext`.
    - **ManagesHandshakeTrait** — `HEL/ACK` handshake, discovery `GetEndpoints`, discovery `OPN`.
    - **ManagesHistoryTrait** — `HistoryReadRaw`, `HistoryReadProcessed`, `HistoryReadAtTime`.
    - **ManagesSecureChannelTrait** — `OpenSecureChannel` (with and without security), `CloseSecureChannel`.
    - **ManagesSessionTrait** — `CreateSession`, `ActivateSession`, `CloseSession`.
    - **ManagesSubscriptionsTrait** — `CreateSubscription`, `CreateMonitoredItems`, `CreateEventMonitoredItem`, `DeleteMonitoredItems`, `ModifyMonitoredItems`, `SetTriggering`, `DeleteSubscription`, `Publish`, `TransferSubscriptions`, `Republish`.
    - **ManagesTranslateBrowsePathTrait** — `TranslateBrowsePaths`.
    - **ManagesReadWriteTrait** — `Read`, `ReadMulti`, `Write`, `WriteMulti` (including batched), `Call`.
- Each log entry includes contextual data (NodeId, subscription ID, item count, status codes, channel ID, etc.) for effective filtering and debugging.
- **`endpoint` and `session_id` in every log context.** All log messages now include `endpoint` (the connected OPC UA endpoint URL) and `session_id` (the authentication token) in the PSR-3 context array. These fields are not part of the log message text, but are available for structured logging pipelines (e.g. Monolog processors for Graylog/ELK). A new `logContext()` helper method in `Client` centralizes this enrichment.

## [v4.0.0] - 2026-03-26

### Removed

- **CLI tool extracted to [`php-opcua/opcua-cli`](https://github.com/php-opcua/opcua-cli).** The entire `src/Cli/` directory, `bin/opcua-cli`, CLI tests, `doc/15-cli.md`, and `https://github.com/php-opcua/opcua-cli/blob/master/doc/03-code-generation.md` have been moved to a standalone package. Install it with `composer require php-opcua/opcua-cli`. All 10 commands (`browse`, `read`, `write`, `endpoints`, `watch`, `generate:nodeset`, `dump:nodeset`, `trust`, `trust:list`, `trust:remove`), the NodeSet2.xml code generator, and all CLI documentation now live in the new repository.
- Removed `"bin"` entry from `composer.json`.
- Renamed `doc/16-trust-store.md` → `doc/15-trust-store.md` (CLI sections replaced with a link to the new package).

### Added

- **CLI `dump:nodeset` command.** Export a live server's address space to a NodeSet2.xml file: `opcua-cli dump:nodeset opc.tcp://server:4840 --output=MyPLC.NodeSet2.xml [--namespace=2]`. Browses the entire address space recursively, reads node attributes (DataType, ValueRank, IsAbstract, Symmetric), discovers structured DataType definitions and enumerations, and produces a valid NodeSet2.xml that can be fed directly to `generate:nodeset`. Filters by namespace index (default: all non-zero). Full security support.
- **NodeSet2.xml Code Generator.** New `generate:nodeset` CLI command reads OPC UA NodeSet2.xml files (companion specifications, PLC information models) and generates five types of PHP classes:
    - **NodeId constants** — one class per file with all node IDs as string constants, usable with `read()`, `write()`, `browse()`.
    - **PHP enums** — `BackedEnum` classes for every OPC UA enumeration type in the file.
    - **Typed DTOs** — `readonly` classes with typed properties for structured DataTypes. Enum fields are typed with the generated enum class. Array fields (`ValueRank >= 0`) use `array`. Optional fields (`IsOptional`) are nullable.
    - **Binary codecs** — `ExtensionObjectCodec` implementations that decode into DTOs and encode from DTOs. Array fields use `readArray`/`writeArray` helpers. Enum fields cast via `::from()`.
    - **Registrar** — implements `GeneratedTypeRegistrar` with `registerCodecs()`, `getEnumMappings()`, and `dependencyRegistrars()`. Uses NodeId constants (not raw strings) for codec registration.
    - Parses `<UAObject>`, `<UAVariable>`, `<UAMethod>`, `<UAObjectType>`, `<UAVariableType>`, `<UAReferenceType>`, `<UADataType>` with struct and enum `<Definition>`. Resolves `<Aliases>` and `HasEncoding` references. Sanitizes field names and class names (handles special characters and numeric prefixes).
    - Usage: `opcua-cli generate:nodeset path/to/File.NodeSet2.xml --output=src/Generated/ --namespace=App\\OpcUa [--base-namespace=PhpOpcua\\Nodeset]`.
    - No server connection required — works entirely from the local XML file.
    - See [Code Generation](https://github.com/php-opcua/opcua-cli/blob/master/doc/03-code-generation.md) for full documentation.
- **Generated Type Loading and Automatic Dependency Resolution.**
    - `loadGeneratedTypes(GeneratedTypeRegistrar $registrar)` — registers codecs and enum mappings with the builder (called before `connect()`). After loading, `read()` on enum nodes returns PHP `BackedEnum` instances instead of raw `int`, and structured types return typed DTO objects with property access (`$snapshot->Temperature_C` instead of `$data['Temperature_C']`).
    - **Automatic dependency resolution**: each Registrar declares its NodeSet dependencies via `dependencyRegistrars()`. When loaded, dependencies are resolved recursively — e.g. loading `MachineToolRegistrar` automatically loads Machinery, DI, and IA.
    - **`only: true`**: skip dependency loading when you need only the specification itself: `new MachineToolRegistrar(only: true)`.
    - Stackable — call `loadGeneratedTypes()` multiple times for different NodeSet files. Duplicate registrations are handled gracefully.
    - Zero impact if not used — full backward compatibility, no changes to existing behavior.
    - Companion package [`php-opcua/opcua-client-nodeset`](https://github.com/php-opcua/opcua-client-nodeset) provides pre-generated types for all 51 OPC Foundation companion specifications (807 PHP files, 338 enums, 191 DTOs, 191 codecs).
- **ModifyMonitoredItems.** Change sampling interval, queue size, and other parameters on existing monitored items without recreating them. `$client->modifyMonitoredItems($subId, [...])` returns `MonitoredItemModifyResult[]` with revised parameters. Dispatches `MonitoredItemModified` event per item.
- **SetTriggering.** Configure a monitored item as a trigger for other items — linked items are only sampled when the trigger changes. `$client->setTriggering($subId, $triggerId, $linksToAdd, $linksToRemove)` returns `SetTriggeringResult` with per-link status codes. Dispatches `TriggeringConfigured` event.
- **Read Metadata Cache.** Non-Value attributes (DisplayName, BrowseName, DataType, NodeClass, Description, etc.) can now be cached via PSR-16 to avoid redundant server reads. Opt-in via `setReadMetadataCache(true)`. The Value attribute (id 13) is never cached. Use `read($nodeId, $attributeId, refresh: true)` to bypass the cache and re-read from the server. `invalidateCache($nodeId)` clears all cached metadata for a node.
- **Write Type Auto-Detection.** The `write()` method no longer requires an explicit `BuiltinType`. When omitted, the client reads the node first to determine the correct type, then caches it via PSR-16 for subsequent writes to the same node.
    - `setAutoDetectWriteType(bool)` — enable/disable the feature (default: enabled).
    - When auto-detect is on and an explicit type is provided, it is validated against the detected node type.
    - `WriteTypeDetectionException` — thrown when the type cannot be determined (no value on node, or auto-detect disabled without explicit type).
    - `WriteTypeMismatchException` — thrown when the explicit type does not match the detected type. Carries `$nodeId`, `$expectedType`, `$givenType`.
    - Two new events: `WriteTypeDetecting` (before detection), `WriteTypeDetected` (after detection, with `$detectedType` and `$fromCache`).
    - `WriteMultiBuilder::value(mixed)` — new builder method for writing without specifying a type.
    - `invalidateCache()` now also clears cached write types.
- **PSR-14 Event Dispatcher.** The client now dispatches 38 granular events at every key lifecycle point. Inject any PSR-14 `EventDispatcherInterface` via `$builder->setEventDispatcher($dispatcher)` on the `ClientBuilder`. Events cover:
    - **Connection** (6): `ClientConnecting`, `ClientConnected`, `ConnectionFailed`, `ClientReconnecting`, `ClientDisconnecting`, `ClientDisconnected`
    - **Session** (3): `SessionCreated`, `SessionActivated`, `SessionClosed`
    - **Secure Channel** (2): `SecureChannelOpened`, `SecureChannelClosed`
    - **Subscription** (9): `SubscriptionCreated`, `SubscriptionDeleted`, `SubscriptionTransferred`, `MonitoredItemCreated`, `MonitoredItemDeleted`, `DataChangeReceived`, `EventNotificationReceived`, `PublishResponseReceived`, `SubscriptionKeepAlive`
    - **Alarms — generic** (1): `AlarmEventReceived`
    - **Alarms — specific** (8): `AlarmActivated`, `AlarmDeactivated`, `AlarmAcknowledged`, `AlarmConfirmed`, `AlarmShelved`, `AlarmSeverityChanged`, `LimitAlarmExceeded`, `OffNormalAlarmTriggered`
    - **Read/Write/Browse** (4): `NodeValueRead`, `NodeValueWritten`, `NodeValueWriteFailed`, `NodeBrowsed`
    - **Type Discovery** (1): `DataTypesDiscovered`
    - **Cache** (2): `CacheHit`, `CacheMiss`
    - **Retry** (2): `RetryAttempt`, `RetryExhausted`
- `NullEventDispatcher` — no-op PSR-14 dispatcher used by default. Zero overhead: event objects are lazily instantiated via closures and never allocated when no real dispatcher is set.
- `ManagesEventDispatcherTrait` — trait providing `setEventDispatcher()`, `getEventDispatcher()`, and the internal `dispatch()` helper with lazy closure support.
- `psr/event-dispatcher` ^1.0 added as dependency (interface-only package, zero runtime code).
- All event classes carry an `$client` property referencing the `OpcUaClientInterface` instance that emitted them.
- Alarm-specific events are automatically deduced from event notification fields (ActiveState, AckedState, ConfirmedState, ShelvingState, Severity, EventType). Known LimitAlarm and OffNormalAlarm type NodeIds are recognized.
- `MockClient` updated with `setEventDispatcher()` / `getEventDispatcher()` support.
- Unit tests for the event system: NullEventDispatcher, custom dispatcher, event properties, alarm event classes.
- Documentation: [Events](doc/14-events.md) chapter with full event reference, Laravel integration, and practical examples.
- **Code style enforcement.** Added `friendsofphp/php-cs-fixer` with Laravel-style rules (PSR-12 + opinionated). Run `composer format` before committing. `.editorconfig` included for IDE support.
- **CLI `write` command.** Write a value to a node from the terminal: `opcua-cli write <endpoint> <nodeId> <value> [--type=Int32]`. The `--type` flag is optional — when omitted, the type is auto-detected from the node. Supports all scalar types (Boolean, Int32, Double, String, etc.) with automatic value casting.
- **CLI Tool** (`bin/opcua-cli`). Five commands: `browse` (flat + recursive tree), `read` (any attribute), `endpoints` (discover security), `watch` (subscription or polling). Full security, JSON output, debug logging. Zero additional dependencies. Documentation: [CLI Tool](https://github.com/php-opcua/opcua-cli).
- `MockClient::onGetEndpoints()` handler for mocking endpoint discovery results.
- **Server Trust Store.** Persistent server certificate validation for industrial-grade deployments.
    - `FileTrustStore` — file-based trust store (`~/.opcua/trusted/` default, configurable path). Stores trusted and rejected certificates as DER files.
    - `TrustPolicy` enum — three validation levels: `Fingerprint` (presence in trust store), `FingerprintAndExpiry` (+ certificate expiration check), `Full` (+ CA chain verification).
    - `setTrustPolicy(null)` — disables trust validation entirely (default — backward compatible, behaves like before).
    - `autoAccept(true)` — TOFU (Trust On First Use): automatically trusts new certificates and saves them to the store.
    - `autoAccept(true, force: true)` — also accepts and updates changed certificates (replaces the stored cert).
    - `autoAccept(true)` without `force` — rejects changed certificates even with auto-accept enabled (security protection against MITM).
    - `trustCertificate(string $certDer)` — manually trust a certificate programmatically.
    - `untrustCertificate(string $fingerprint)` — remove a certificate from the trust store programmatically.
    - `UntrustedCertificateException` — thrown when a server certificate is rejected. Carries `$fingerprint` and `$certDer` for programmatic handling.
    - Five new events: `ServerCertificateTrusted` (cert passed validation), `ServerCertificateRejected` (cert rejected), `ServerCertificateAutoAccepted` (cert auto-accepted via TOFU), `ServerCertificateManuallyTrusted` (cert added via `trustCertificate()`), `ServerCertificateRemoved` (cert removed via `untrustCertificate()`).
    - PSR-3 logging: DEBUG for trusted certs, INFO for auto-accepted and manual trust/remove, WARNING for rejected certs.
    - CLI commands: `trust <endpoint>` (download and trust), `trust:list` (list trusted certs), `trust:remove <fingerprint>` (remove cert).
    - CLI options: `--trust-store=<path>` (custom store path), `--trust-policy=<policy>` (set validation level), `--no-trust-policy` (disable trust for single command).
    - CLI shows helpful guidance when `UntrustedCertificateException` is caught — suggests `trust` command and `--no-trust-policy` flag.

### Refactored

- **ClientBuilder/Client split.** The `Client` class has been split into `ClientBuilder` (configuration, entry point) and `Client` (connected operations). `ClientBuilder::create()` is the new preferred entry point. Configuration setters (`setSecurityPolicy`, `setEventDispatcher`, `setTrustStore`, `loadGeneratedTypes`, etc.) live on `ClientBuilder`; operation methods (`read`, `write`, `browse`, etc.) live on `Client`. `connect()` on the builder returns a `Client`. `ClientBuilder` implements `ClientBuilderInterface`, `Client` implements `OpcUaClientInterface`. Builder traits live in `src/ClientBuilder/`, client traits in `src/Client/`.
- **`discoverServerCertificate()`** (72 lines) split into `discoverServerCertificate()`, `performDiscoveryHandshake()`, `extractServerCertificateFromEndpoints()`, and `extractTokenPolicies()`.
- **`openSecureChannelWithSecurity()`** (68 lines) split into `openSecureChannelWithSecurity()`, `loadClientCertificateAndKey()`, and `buildCertificateChain()`.
- **`createAndActivateSession()`** (56 lines) split into `createAndActivateSession()`, `createSession()`, `activateSession()`, and `loadUserCertificate()`.
- **Diagnostic info skip helper.** Extracted duplicated `skipDiagnosticInfo()` from 8 Protocol service classes into `BinaryDecoder::skipDiagnosticInfo()`, `skipDiagnosticInfoBody()`, and `skipDiagnosticInfoArray()`.
- **Protocol service base class.** Introduced `AbstractProtocolService` with shared `encodeRequestAuto()`, `writeRequestHeader()`, `readResponseMetadata()`, and `wrapInMessage()`. All 10 Protocol service classes now extend it, eliminating ~400 lines of duplicated encode/decode boilerplate.
- **Service NodeId constants.** Introduced `ServiceTypeId` class with named constants for all OPC UA service type IDs, well-known nodes, identity tokens, event filter encodings, and server limit nodes. Replaced all hard-coded `NodeId::numeric(0, N)` magic numbers across Protocol and Client layers.
- **`ExtensionObject` DTO.** `BinaryDecoder::readExtensionObject()` now returns a typed `ExtensionObject` readonly class instead of `array|object`. Properties: `$typeId` (NodeId), `$encoding` (int), `$body` (?string, raw bytes), `$value` (mixed, decoded). Helpers: `isDecoded()`, `isRaw()`. `DataValue::getValue()` auto-extracts the decoded value when a codec is registered — no change needed for decoded access. `BinaryEncoder::writeExtensionObject()` now accepts `ExtensionObject` only (no array).

### Breaking Changes

- **ClientBuilder/Client split.** `new Client()` is replaced by `ClientBuilder::create()` (or `new ClientBuilder()`). Configuration methods (`setSecurityPolicy`, `setSecurityMode`, `setClientCertificate`, `setUserCredentials`, `setEventDispatcher`, `setTrustStore`, `setTrustPolicy`, `autoAccept`, `loadGeneratedTypes`, `setTimeout`, `setAutoRetry`, `setBatchSize`, `setCache`, `setAutoDetectWriteType`, `setReadMetadataCache`, `setDefaultBrowseMaxDepth`) are on `ClientBuilder`, not `Client`. `connect()` now returns a `Client` instance: `$client = ClientBuilder::create()->connect('...')`. `Client` constructor is no longer public.
- `BinaryDecoder::readExtensionObject()` returns `ExtensionObject` instead of `array`. Code accessing `$result['typeId']` must change to `$result->typeId`, `$result['body']` to `$result->body`.
- `BinaryEncoder::writeExtensionObject()` no longer accepts `array` — pass `ExtensionObject` instances.
- `DataValue::getValue()` for raw ExtensionObjects (no codec) now returns `ExtensionObject` DTO instead of `array`. Decoded ExtensionObjects (with codec) are unchanged — auto-extracted.

## [3.0.0] - 2026-03-22

### Changed

- **`ExtensionObjectRepository` is now instance-level instead of static.** Each `Client` has its own isolated codec registry. Pass it via the constructor (`new Client(extensionObjectRepository: $repo)`) or access it with `$client->getExtensionObjectRepository()`. Codecs registered on one client no longer affect other clients in the same process.
- **Strict return types for all service responses.** The following methods now return typed DTOs with `public readonly` properties instead of associative arrays:
    - `createSubscription()` → `SubscriptionResult` (`->subscriptionId`, `->revisedPublishingInterval`, `->revisedLifetimeCount`, `->revisedMaxKeepAliveCount`)
    - `createMonitoredItems()` → `MonitoredItemResult[]` (`->statusCode`, `->monitoredItemId`, `->revisedSamplingInterval`, `->revisedQueueSize`)
    - `createEventMonitoredItem()` → `MonitoredItemResult`
    - `call()` → `CallResult` (`->statusCode`, `->inputArgumentResults`, `->outputArguments`)
    - `browseWithContinuation()` / `browseNext()` → `BrowseResultSet` (`->references`, `->continuationPoint`)
    - `publish()` → `PublishResult` (`->subscriptionId`, `->sequenceNumber`, `->moreNotifications`, `->notifications`)
    - `translateBrowsePaths()` → `BrowsePathResult[]` (`->statusCode`, `->targets`) with `BrowsePathTarget` (`->targetId`, `->remainingPathIndex`)

- **All existing Type classes now expose `public readonly` properties.** You can access `$ref->nodeId`, `$ref->displayName`, `$variant->type`, `$dv->statusCode`, etc. directly instead of calling getter methods. Affected classes: `NodeId`, `Variant`, `DataValue`, `QualifiedName`, `LocalizedText`, `ReferenceDescription`, `EndpointDescription`, `UserTokenPolicy`, `BrowseNode`.
- **`nodeClassMask` parameter replaced with `nodeClasses` array.** Browse methods (`browse()`, `browseWithContinuation()`, `browseAll()`, `browseRecursive()`) now accept `NodeClass[] $nodeClasses = []` instead of `int $nodeClassMask = 0`. Pass an array of `NodeClass` enum values (e.g., `[NodeClass::Object, NodeClass::Variable]`) instead of a raw bitmask integer. Empty array means all classes (same as the old `0`).
- **Ambiguous `$items` parameters renamed** for named parameter clarity: `readMulti($readItems)`, `writeMulti($writeItems)`, `createMonitoredItems($subscriptionId, $monitoredItems)`.
- PHP 8.5 added to the CI test matrix.

### Added

- `SubscriptionResult`, `MonitoredItemResult`, `CallResult`, `BrowseResultSet`, `PublishResult`, `BrowsePathResult`, `BrowsePathTarget` DTO classes in `Types/`.
- `Client::getExtensionObjectRepository()` method on `Client` and `OpcUaClientInterface`.
- `Client` constructor now accepts an optional `?ExtensionObjectRepository $extensionObjectRepository` parameter.
- `BinaryDecoder` constructor now accepts an optional `?ExtensionObjectRepository` parameter for codec resolution.
- 800+ unit and integration tests with 99.5%+ code coverage.
- **PSR-3 Logging.** Inject any PSR-3 compatible logger (Monolog, Laravel, etc.) via `$client->setLogger($logger)` or the constructor. Logs connection events (INFO), retry attempts (WARNING), batch splits (INFO), failures (ERROR), and protocol details (DEBUG). Uses `NullLogger` by default.
- `psr/log` ^3.0 added as dependency (interface-only package, zero runtime code).
- **PSR-16 Cache for browse results.** Browse, browseAll, and resolveNodeId results are cached by default using an in-memory PSR-16 cache (300s TTL). Pass `useCache: false` to bypass the cache on any call, or plug in any PSR-16 driver (Laravel Cache, Redis, etc.) via `$client->setCache($driver)`. Ships with `InMemoryCache` and `FileCache`. Use `invalidateCache($nodeId)` or `flushCache()` to manage entries.
- `psr/simple-cache` ^3.0 added as dependency (interface-only package, zero runtime code).
- `InMemoryCache` — PSR-16 in-memory cache implementation with configurable TTL.
- `FileCache` — PSR-16 file-based cache implementation that survives process restarts.
- `ManagesCacheTrait` — trait providing `setCache()`, `getCache()`, `invalidateCache()`, `flushCache()` and internal cache key generation.
- `getEndpoints()` results are now cached. Pass `useCache: false` to bypass.
- `discoverDataTypes()` results are now cached. On cache hit, discovered type definitions are replayed from cache (registers codecs without server round-trips). Especially useful with `FileCache` to persist discovered types across PHP process restarts. Pass `useCache: false` to bypass.
- **`MockClient` for testing.** A drop-in `OpcUaClientInterface` implementation with no TCP connection. Register response handlers with `onRead()`, `onWrite()`, `onBrowse()`, `onCall()`, `onResolveNodeId()`. Track calls with `getCalls()`, `callCount()`, `getCallsFor()`.
- **`DataValue` factory methods.** `DataValue::ofInt32(42)`, `ofDouble(3.14)`, `ofString('hello')`, `ofBoolean(true)`, `of($value, BuiltinType)`, `bad(StatusCode)`.
- **Automatic DataType discovery.** `$client->discoverDataTypes()` browses the server's DataType hierarchy, reads `DataTypeDefinition` attributes (OPC UA 1.04+), and automatically creates `DynamicCodec` instances for all server-defined structured types. Eliminates the need to manually implement codecs for custom types. Supports Structure, StructureWithOptionalFields, and Union types.
- `StructureField`, `StructureDefinition` DTOs in `Types/` for representing discovered type definitions.
- `DynamicCodec` — a generic `ExtensionObjectCodec` that decodes/encodes based on a `StructureDefinition`.
- `DataTypeMapping` — maps OPC UA DataType NodeIds to `BuiltinType` enum values.
- **`transferSubscriptions()`** — transfer existing subscriptions to a new session after reconnection without data loss. Returns `TransferResult[]` with status codes and available sequence numbers.
- **`republish()`** — re-request notifications that were sent but not yet acknowledged. Essential for the session manager to recover from session loss.
- `TransferResult` DTO in `Types/`.
- `StructureDefinitionParser` — parses the binary body of `StructureDefinition` ExtensionObjects.
- `BinaryDecoder::readVariantValue()` is now public (was private).
- **Fluent/Builder API** for multi-node operations. `readMulti()`, `writeMulti()`, `createMonitoredItems()`, and `translateBrowsePaths()` now return a fluent builder when called without arguments: `$client->readMulti()->node('i=2259')->value()->node('i=1001')->displayName()->execute()`. The array-based API still works when passing arguments directly.
- **All methods accepting `NodeId` now also accept `string`.** Pass OPC UA string format directly (e.g., `'i=2259'`, `'ns=2;i=1001'`, `'ns=2;s=MyNode'`). Applies to: `read`, `write`, `browse`, `browseAll`, `browseWithContinuation`, `browseRecursive`, `call` (both params), `historyReadRaw`, `historyReadProcessed`, `historyReadAtTime`, `createEventMonitoredItem`, `resolveNodeId` ($startingNodeId). Also works inside arrays for `readMulti`, `writeMulti`, `createMonitoredItems`, `translateBrowsePaths`.

### Deprecated

- Getter methods on Type classes that are now redundant with `public readonly` properties. All existing getters still work but are marked `@deprecated`. Affected methods include `getNodeId()`, `getDisplayName()`, `getBrowseName()`, `getNodeClass()`, `getStatusCode()` (on DataValue), `getSourceTimestamp()`, `getServerTimestamp()`, `getVariant()`, `getType()` (on Variant), `getValue()` (on Variant), `getDimensions()`, `getNamespaceIndex()`, `getIdentifier()`, `getLocale()`, `getText()`, and all getters on `EndpointDescription`, `UserTokenPolicy`, `ReferenceDescription`, `BrowseNode`. Use direct property access (`->property`) instead.

### Breaking Changes

- All service response methods listed above now return typed objects instead of arrays. Code using `$result['key']` must change to `$result->key`.
- `ExtensionObjectRepository` methods (`register`, `get`, `has`, `unregister`, `clear`) are no longer static. Replace `ExtensionObjectRepository::register(...)` with `$repo->register(...)`.
- Browse methods no longer accept `int $nodeClassMask`. Use `array $nodeClasses` with `NodeClass` enum values instead. Replace `nodeClassMask: 3` with `nodeClasses: [NodeClass::Object, NodeClass::Variable]`.
- `readMulti($items)` renamed to `readMulti($readItems)`, `writeMulti($items)` to `writeMulti($writeItems)`, `createMonitoredItems(..., $items)` to `createMonitoredItems(..., $monitoredItems)`. Only affects code using named parameters.

## [2.0.0] - 2026-03-19

### Added

- `Client::setTimeout(float $timeout)` method to configure the timeout (in seconds) for TCP connection and all socket I/O operations. Default remains 5 seconds. The method is fluent and also available on `OpcUaClientInterface`.
- The configured timeout is now passed to `TcpTransport::connect()` both for the main connection and for the server certificate discovery connection.
- `ConnectionState` enum (`Disconnected`, `Connected`, `Broken`) to track the client's connection lifecycle.
- `Client::isConnected()` method returning `true` only when the state is `Connected`.
- `Client::getConnectionState()` method returning the current `ConnectionState`.
- `Client::reconnect()` method to re-establish the connection using the last endpoint URL. Performs a full cleanup + connect cycle. Throws `ConfigurationException` if `connect()` was never called.
- `Client::setAutoRetry(int $maxRetries)` and `Client::getAutoRetry()` methods for configurable automatic reconnect+retry on `ConnectionException` during operations. Default: 0 if never connected, 1 if connected at least once.
- All operations (read, write, browse, call, subscriptions, history, getEndpoints) are wrapped with the auto-retry mechanism.
- `ensureConnected()` private method with state-aware exception messages: `"Not connected: call connect() first"` (Disconnected) and `"Connection lost: call reconnect() or connect() to re-establish"` (Broken).
- `Client::setBatchSize(int $batchSize)` and `Client::getBatchSize(): ?int` methods for configurable automatic batching of `readMulti`/`writeMulti`. When the number of items exceeds the batch size, requests are transparently split and results merged. `setBatchSize(0)` disables batching entirely and skips server operation limits discovery on `connect()`.
- Automatic discovery of server operation limits (`MaxNodesPerRead`, `MaxNodesPerWrite`) after `connect()`. The limits are read from the standard OPC UA nodes (ns=0, i=11705 and i=11707). A server-reported value > 0 is used as the default batch size when `setBatchSize()` is not explicitly called.
- `Client::getServerMaxNodesPerRead(): ?int` and `Client::getServerMaxNodesPerWrite(): ?int` methods to inspect the discovered server limits.
- `BrowseNode` type for representing recursive br owse tree nodes, wrapping `ReferenceDescription` with children.
- `Client::browseAll()` method that browses a node and automatically follows all continuation points, returning the complete list of references.
- `Client::browseRecursive(NodeId, direction, maxDepth, ...)` method for recursive address space traversal. Builds a tree of `BrowseNode` objects. Default `maxDepth` is configurable (default: 10), use `-1` for unlimited (hardcoded cap at 256). Includes cycle detection via visited NodeId tracking to prevent infinite loops on circular references.
- `Client::setDefaultBrowseMaxDepth(int)` and `Client::getDefaultBrowseMaxDepth(): int` methods to configure the default `maxDepth` for `browseRecursive()`. Default: 10. Passing `maxDepth` explicitly to `browseRecursive()` overrides the configured default.
- `BrowseDirection` enum (`Forward`, `Inverse`, `Both`) replacing the raw `int $direction` parameter in all browse methods (`browse`, `browseWithContinuation`, `browseAll`, `browseRecursive`, `getBinaryDecoder`). Default is `BrowseDirection::Forward`.
- `TranslateBrowsePathService` protocol service implementing the OPC UA `TranslateBrowsePathsToNodeIds` service (request NodeId 554).
- `Client::translateBrowsePaths(array $browsePaths)` method for translating browse paths to NodeIds. Supports multiple paths in a single request with full control over reference types and direction.
- `Client::resolveNodeId(string $path, ?NodeId $startingNodeId)` helper method for resolving human-readable paths like `"/Objects/Server/ServerStatus"` to NodeIds. Supports namespaced segments (`"2:Temperature"`) and custom starting nodes.
- `ExtensionObjectCodec` interface for implementing custom ExtensionObject decoders/encoders with `decode(BinaryDecoder)` and `encode(BinaryEncoder, mixed)` methods.
- `ExtensionObjectRepository` static registry for registering codecs by type NodeId. Supports registration by class name or instance, unregister, has, get, and clear. When a codec is registered, `BinaryDecoder::readExtensionObject()` automatically uses it instead of returning a raw binary blob.
- All new methods are also available on `OpcUaClientInterface`.

### Tests

- Unit tests for `ExtensionObjectRepository`: default empty, register by class/instance, unregister, clear, independent typeIds, string NodeIds.
- Unit tests for ExtensionObject decoding: codec-based decoding, raw fallback without codec, XML encoding fallback, no-body encoding, codec round-trip.
- Unit tests for `setTimeout()` and `getTimeout()` covering: default value, setter/getter, fluent chaining, fractional seconds, multiple updates, and `OpcUaClientInterface` compliance.
- Unit tests for `ConnectionState`: enum cases, initial state, disconnect on never-connected client, state-specific exception messages, `reconnect()` without prior connect, and `setAutoRetry` configuration.
- Unit tests for auto-retry: default value, fluent chaining, override, disable, multiple updates, chaining with setTimeout, interface compliance, and no retry when not connected.
- Integration tests for timeout behavior: custom timeout with operations, short but sufficient timeout, connection failure with very short timeout on unreachable host, and timeout persistence across multiple operations.
- Integration tests for connection state transitions: Connected after connect, Disconnected after disconnect, Broken on failed connect, state-specific messages, reconnect recovery, and operations after reconnect.
- Integration tests for auto-retry: default values after connect/disconnect/failed connect, override persistence, operations with retry enabled/disabled, state after retry, and no retry after explicit disconnect.
- Unit tests for batching: default null, fluent chaining, store, disable, update, chaining with other config methods, interface compliance, and server limits null before connect.
- Integration tests for batching: readMulti/writeMulti with and without batching, batch splitting, batchSize=1, result order preservation, server limits discovery, limits reset after disconnect, and setBatchSize override.
- Unit tests for `BrowseNode`: wrapping ReferenceDescription, children management, and nested tree structure.
- Integration tests for `browseAll` and `browseRecursive`: all references, comparison with browse, tree structure, maxDepth 1/2/3, subtree browsing, default maxDepth, configurable default, explicit override, unlimited depth, cycle detection with `BrowseDirection::Both`.
- Unit tests for `setDefaultBrowseMaxDepth` and `getDefaultBrowseMaxDepth`: default value, fluent chaining, store, unlimited, multiple updates, chaining with other config, and interface compliance.
- Unit tests for `BrowseDirection` enum: cases, values, `from()`, and `tryFrom()`.
- Integration test for `BrowseDirection::Both` verifying both forward and inverse references are returned.
- Integration tests for `translateBrowsePaths`: single path, multi-segment path, multiple paths, non-existent path.
- Integration tests for `resolveNodeId`: simple path, without leading slash, deep path, custom starting node, resolve-then-read, non-existent path exception.

### Documentation

- Added "Connection State", "Reconnect", and "Auto-Retry" sections to `doc/02-connection.md` with usage examples and behavior details.
- Added "Timeout Configuration" section to `doc/02-connection.md` with usage examples and tips.
- Added "Configurable Timeout", "Connection State Management", and "Auto-Retry" to the features list in `doc/01-introduction.md` and `README.md`.
- Added `ConnectionState` enum to `doc/08-types.md` types reference.
- Updated `doc/09-error-handling.md` with state-aware `ConnectionException` messages, `ConfigurationException` for reconnect, and recommended error handling pattern with `ConnectionState` check and auto-retry tip.
- Added `ConnectionState.php` to the project structure in `doc/11-architecture.md`.
- Updated disconnection section in `doc/02-connection.md` to document state reset and auto-retry behavior.
- Updated "Full Secure Connection" examples in `doc/02-connection.md` and `README.md` to show `setTimeout()`.
- Added "Automatic Batching" section to `doc/04-reading-writing.md` with server limits discovery, transparent batching, manual batch size, and behavior table.
- Added "Auto-Batching" to the features list in `doc/01-introduction.md` and `README.md`.
- Updated `connect()` step list in `doc/02-connection.md` to include server operation limits discovery.
- Added "Browse All", "Recursive Browse", and `BrowseNode` documentation to `doc/03-browsing.md` with configurable default depth, parameter order (direction before maxDepth), depth limits table, disclaimer for high values, cycle detection explanation, configuration methods table, and `BrowseDirection` enum usage.
- Added `BrowseDirection` enum to `doc/08-types.md`.
- Added `BrowseNode` type to `doc/08-types.md`.
- Added `BrowseNode.php` to the project structure in `doc/11-architecture.md`.
- Updated browse feature description in `doc/01-introduction.md` and `README.md` to include recursive browsing and automatic continuation.
- Added "Path Resolution" section to `doc/03-browsing.md` with `resolveNodeId()` and `translateBrowsePaths()` documentation, path format, namespaced segments, and advanced usage.
- Added "Path Resolution" to the features list in `doc/01-introduction.md` and `README.md`.
- Added `TranslateBrowsePathService.php` to the project structure in `doc/11-architecture.md`.
- Added "ExtensionObject Codecs" section to `doc/08-types.md` with interface, registry API, usage example, and notes.
- Added "ExtensionObject Codecs" to the features list in `doc/01-introduction.md` and `README.md`.
- Added `ExtensionObjectCodec.php` and `ExtensionObjectRepository.php` to the project structure in `doc/11-architecture.md`.
- Updated `README.md` disclaimer to recommend `php-opcua/opcua-session-manager` for session persistence across PHP requests.

### Fixed

- `Variant` now preserves multi-dimensional array dimensions. Previously, `BinaryDecoder::readVariant()` read the dimensions from the OPC UA binary stream but discarded them. Dimensions are now stored in the `Variant` via the new `getDimensions(): ?int[]` and `isMultiDimensional(): bool` methods. `BinaryEncoder::writeVariant()` now writes the dimensions back (flag `0x40`) when present, enabling correct round-trips of multi-dimensional arrays.

## [1.1.1] - 2026-03-18

### Added

- `NodeId::parse(string $nodeIdString)` static method to parse a NodeId from its OPC UA string representation (e.g. `i=85`, `ns=2;i=1001`, `ns=2;s=MyNode`, `ns=0;g=...`, `ns=0;b=...`). Throws `InvalidNodeIdException` on invalid or unknown formats.
- `NodeId::toString()` method to serialize a NodeId back to its canonical OPC UA string form. The namespace prefix (`ns=X;`) is omitted when the namespace index is 0.
- `NodeId::__toString()` magic method for seamless string casting.
- Unit tests for `NodeId::parse()` and `NodeId::toString()` covering: numeric, string, guid, and opaque types, namespace handling, special characters, error cases, and parse/toString roundtrip consistency.

## [1.1.0] - 2026-03-18

### Changed

- Improved `Client` readability by splitting it into focused traits and various minor optimizations.

### Added

- Auto-generation of self-signed client certificates when none are provided. The client now automatically generates an in-memory RSA 2048-bit self-signed X.509 certificate on the fly when a secure connection is requested without calling `setClientCertificate()`. This simplifies initial setup and testing against servers that accept any client certificate (e.g. auto-accept servers).
- `CertificateManager::generateSelfSignedCertificate()` method that generates a self-signed certificate with proper OPC UA extensions (keyUsage, extendedKeyUsage, subjectAltName with application URI and hostname). The certificate and private key are generated entirely in memory without writing permanent files to disk.
- Unit tests for `generateSelfSignedCertificate()` covering: valid DER output, RSA key size, SAN/applicationUri, thumbprint, public key extraction, uniqueness across calls, and no filesystem side effects.
- Integration tests for secure connections using auto-generated certificates (SignAndEncrypt and Sign modes, with and without username/password authentication).

## [1.0.1] - 2026-03-16

### Generalization

- Added `OpcUaClientInterface` for `Client` rappresentation
