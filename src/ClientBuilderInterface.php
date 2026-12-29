<?php

declare(strict_types=1);

namespace PhpOpcua\Client;

use PhpOpcua\Client\Module\ContinuationLimit;
use PhpOpcua\Client\Module\ServiceModule;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Repository\GeneratedTypeRegistrar;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Transport\ClientTransportInterface;
use PhpOpcua\Client\TrustStore\TrustPolicy;
use PhpOpcua\Client\TrustStore\TrustStoreInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use SensitiveParameter;

/**
 * Contract for building and configuring an OPC UA client before connecting.
 *
 * All configuration methods return `self` for fluent chaining. Call {@see connect()} to
 * establish the connection and obtain a {@see Client} instance with operation methods.
 *
 * The builder is reusable: calling `connect()` multiple times creates independent
 * connected clients sharing the same configuration snapshot.
 *
 * @see Client
 * @see ClientBuilder
 */
interface ClientBuilderInterface
{
    /**
     * Create a new client builder instance.
     *
     * @param ?ExtensionObjectRepository $extensionObjectRepository Optional custom repository for extension object decoding.
     * @param ?LoggerInterface $logger Optional PSR-3 logger for connection events, retries, and errors.
     * @return static
     */
    public static function create(?ExtensionObjectRepository $extensionObjectRepository = null, ?LoggerInterface $logger = null): static;

    /**
     * Set the PSR-3 logger for connection events, retries, and errors.
     *
     * @param LoggerInterface $logger
     * @return self
     */
    public function setLogger(LoggerInterface $logger): self;

    /**
     * Get the configured logger.
     *
     * @return LoggerInterface
     */
    public function getLogger(): LoggerInterface;

    /**
     * Set the PSR-14 event dispatcher for client lifecycle and operation events.
     *
     * @param EventDispatcherInterface $eventDispatcher The event dispatcher to use.
     * @return self
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): self;

    /**
     * Get the current PSR-14 event dispatcher.
     *
     * @return EventDispatcherInterface
     */
    public function getEventDispatcher(): EventDispatcherInterface;

    /**
     * Set the security policy for the connection.
     *
     * @param SecurityPolicy $policy The security policy to use.
     * @return self
     */
    public function setSecurityPolicy(SecurityPolicy $policy): self;

    /**
     * Set the message security mode for the connection.
     *
     * @param SecurityMode $mode The security mode to use.
     * @return self
     */
    public function setSecurityMode(SecurityMode $mode): self;

    /**
     * Set the client application certificate and private key for channel-level security.
     *
     * @param string $certPath Path to the client certificate file (DER or PEM).
     * @param string $keyPath Path to the client private key file.
     * @param ?string $caCertPath Optional path to the CA certificate for chain validation.
     * @return self
     */
    public function setClientCertificate(string $certPath, string $keyPath, ?string $caCertPath = null): self;

    /**
     * Set the user certificate and private key for X509 identity token authentication.
     *
     * @param string $certPath Path to the user certificate file.
     * @param string $keyPath Path to the user private key file.
     * @return self
     */
    public function setUserCertificate(string $certPath, string $keyPath): self;

    /**
     * Set username/password credentials for session authentication.
     *
     * @param string $username The username.
     * @param string $password The password.
     * @return self
     */
    public function setUserCredentials(string $username, #[SensitiveParameter] string $password): self;

    /**
     * Set the trust store for server certificate validation.
     *
     * @param ?TrustStoreInterface $trustStore
     * @return self
     */
    public function setTrustStore(?TrustStoreInterface $trustStore): self;

    /**
     * Get the current trust store, or null if none configured.
     *
     * @return ?TrustStoreInterface
     */
    public function getTrustStore(): ?TrustStoreInterface;

    /**
     * Set the trust validation policy. Pass null to disable trust validation (accept all certificates).
     *
     * @param ?TrustPolicy $policy
     * @return self
     */
    public function setTrustPolicy(?TrustPolicy $policy): self;

    /**
     * Get the current trust policy. Null means validation is disabled.
     *
     * @return ?TrustPolicy
     */
    public function getTrustPolicy(): ?TrustPolicy;

    /**
     * Enable or disable auto-accept (TOFU) for unknown server certificates.
     *
     * @param bool $enabled
     * @param bool $force
     * @return self
     */
    public function autoAccept(bool $enabled = true, bool $force = false): self;

    /**
     * Enable or disable verification that the server certificate's
     *
     * @param bool $enabled
     * @return self
     */
    public function verifyApplicationUri(bool $enabled = true): self;

    /**
     * Set the cache driver. Pass null to disable caching entirely.
     *
     * @param ?CacheInterface $cache A PSR-16 cache instance, or null to disable.
     * @return self
     */
    public function setCache(?CacheInterface $cache): self;

    /**
     * Get the current cache driver, or null if caching is disabled.
     *
     * @return ?CacheInterface
     */
    public function getCache(): ?CacheInterface;

    /**
     * Set the network timeout for transport operations.
     *
     * @param float $timeout Timeout in seconds.
     * @return self
     */
    public function setTimeout(float $timeout): self;

    /**
     * Get the current network timeout.
     *
     * @return float Timeout in seconds.
     */
    public function getTimeout(): float;

    /**
     * Set the session timeout requested from the server.
     *
     * @param float $milliseconds Timeout in milliseconds; the server may revise it.
     * @return self
     */
    public function setSessionTimeout(float $milliseconds): self;

    /**
     * Get the session timeout requested from the server.
     *
     * @return float Timeout in milliseconds.
     */
    public function getSessionTimeout(): float;

    /**
     * Set the maximum number of automatic reconnection retries on connection loss.
     *
     * @param int $maxRetries Maximum retry count (0 to disable).
     * @return self
     */
    public function setAutoRetry(int $maxRetries): self;

    /**
     * Get the current automatic retry count.
     *
     * @return int
     */
    public function getAutoRetry(): int;

    /**
     * Override the retry limit of {@see self::setAutoRetry()} for single operations.
     *
     * Each call replaces the previous overrides. Expired sessions are still recreated:
     * the server rejects those requests without executing them.
     *
     * @param ?int $read Limit for read and readMulti; null uses the global limit.
     * @param ?int $write Limit for write and writeMulti; null uses the global limit.
     * @param ?int $call Limit for method calls, file transfers included; null uses the global limit.
     * @return self
     *
     * @throws \InvalidArgumentException If a limit is negative.
     */
    public function setOperationRetries(?int $read = null, ?int $write = null, ?int $call = null): self;

    /**
     * Recreate the session and repeat the call once when the server reports the session as no longer valid.
     *
     * @param bool $enabled
     * @return self
     */
    public function setRecreateExpiredSession(bool $enabled = true): self;

    /**
     * Whether an expired session is recreated automatically.
     *
     * @return bool
     */
    public function isRecreateExpiredSession(): bool;

    /**
     * Renew the secure channel security token at 75% of its lifetime.
     *
     * @param bool $enabled
     * @return self
     */
    public function setRenewSecurityToken(bool $enabled = true): self;

    /**
     * Whether the secure channel security token is renewed automatically.
     *
     * @return bool
     */
    public function isRenewSecurityToken(): bool;

    /**
     * Reactivate the current session on the new secure channel when reconnecting, instead of creating a new one.
     *
     * @param bool $enabled
     * @return self
     */
    public function setReactivateSession(bool $enabled = true): self;

    /**
     * Whether a reconnect reactivates the current session.
     *
     * @return bool
     */
    public function isReactivateSession(): bool;

    /**
     * Reactivate a saved session on connect; a new session is created if the server rejects it.
     *
     * @param ?Types\SessionState $state
     * @return self
     */
    public function resumeSession(?Types\SessionState $state): self;

    /**
     * Set the batch size for multi-read and multi-write operations.
     *
     * @param int $batchSize Maximum items per batch (0 to disable batching).
     * @return self
     */
    public function setBatchSize(int $batchSize): self;

    /**
     * Get the configured batch size, or null if not explicitly set.
     *
     * @return int|null
     */
    public function getBatchSize(): ?int;

    /**
     * Set the default maximum depth for recursive browse operations.
     *
     * @param int $maxDepth Maximum depth (-1 for unlimited up to internal cap).
     * @return self
     */
    public function setDefaultBrowseMaxDepth(int $maxDepth): self;

    /**
     * Get the default maximum depth for recursive browse operations.
     *
     * @return int
     */
    public function getDefaultBrowseMaxDepth(): int;

    /**
     * Enable or disable automatic write type detection.
     *
     * @param bool $enabled Whether to enable auto-detection.
     * @return self
     */
    public function setAutoDetectWriteType(bool $enabled): self;

    /**
     * Enable or disable caching for metadata read operations.
     *
     * @param bool $enabled Whether to enable metadata caching.
     * @return self
     */
    public function setReadMetadataCache(bool $enabled): self;

    /**
     * Load generated types from a NodeSet2.xml code generator registrar.
     *
     * @param GeneratedTypeRegistrar $registrar The generated registrar.
     * @return self
     */
    public function loadGeneratedTypes(GeneratedTypeRegistrar $registrar): self;

    /**
     * Return the extension object repository used for custom type decoding.
     *
     * @return ExtensionObjectRepository
     */
    public function getExtensionObjectRepository(): ExtensionObjectRepository;

    /**
     * Add a custom service module to the client.
     *
     * @param ServiceModule $module The module instance to add.
     * @return static
     */
    public function addModule(ServiceModule $module): static;

    /**
     * Replace a built-in module with a custom implementation.
     *
     * @param class-string<ServiceModule> $moduleClass The class name of the module to replace.
     * @param ServiceModule $replacement The replacement module instance.
     * @return static
     */
    public function replaceModule(string $moduleClass, ServiceModule $replacement): static;

    /**
     * Set the largest response the client accepts, in bytes. The default is 16 MiB.
     *
     * The limit is announced to the server and enforced while its message chunks are assembled,
     * so that a server cannot exhaust the memory of the process.
     *
     * @param int $bytes Maximum size in bytes; 0 removes the limit.
     * @return self
     *
     * @throws \InvalidArgumentException If the size is negative.
     */
    public function setMaxMessageSize(int $bytes): self;

    /**
     * Limit the result pages followed by browseAll(), browseRecursive() and the history reads.
     *
     * Beyond a limit they throw a ProtocolException, so that a server that never ends the sequence
     * cannot keep them running forever.
     *
     * @param int $pages Pages accepted in total for one node; 0 removes the limit.
     * @param int $emptyPages Empty pages in a row that stop the sequence; 0 removes the limit.
     * @return self
     *
     * @throws \InvalidArgumentException If a limit is negative.
     */
    public function setMaxPages(int $pages, int $emptyPages = ContinuationLimit::MAX_EMPTY_PAGES): self;

    /**
     * Set a custom wire transport for the resulting {@see Client}.
     *
     * When unset (the default), the client uses
     * {@see Transport\TcpTransport}. Pass an alternative
     * implementation of {@see ClientTransportInterface} to target a different
     * wire encapsulation or to inject a mock transport in tests. Added in v4.4.0.
     *
     * @param ClientTransportInterface $transport
     * @return self
     */
    public function setTransport(ClientTransportInterface $transport): self;

    /**
     * Get the configured transport, or `null` when the builder will fall back
     * to the default {@see Transport\TcpTransport}. Added in v4.4.0.
     *
     * @return ?ClientTransportInterface
     */
    public function getTransport(): ?ClientTransportInterface;

    /**
     * Connect to an OPC UA server endpoint.
     *
     * Performs TCP connection, handshake, secure channel setup, and session creation.
     * Returns a {@see Client} instance ready for operations.
     *
     * @param string $endpointUrl The OPC UA endpoint URL (e.g. "opc.tcp://host:4840").
     * @return Client
     *
     * @throws Exception\ConfigurationException If the endpoint URL is invalid.
     * @throws Exception\ConnectionException If the TCP connection or handshake fails.
     * @throws Exception\ServiceException If a protocol-level error occurs during session creation.
     */
    public function connect(string $endpointUrl): Client;
}
