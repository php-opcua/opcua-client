<?php

declare(strict_types=1);

namespace PhpOpcua\Client;

use InvalidArgumentException;
use PhpOpcua\Client\ClientBuilder\ManagesAutoRetryTrait;
use PhpOpcua\Client\ClientBuilder\ManagesBatchingTrait;
use PhpOpcua\Client\ClientBuilder\ManagesBrowseDepthTrait;
use PhpOpcua\Client\ClientBuilder\ManagesCacheTrait;
use PhpOpcua\Client\ClientBuilder\ManagesEventDispatcherTrait;
use PhpOpcua\Client\ClientBuilder\ManagesReadWriteConfigTrait;
use PhpOpcua\Client\ClientBuilder\ManagesTimeoutTrait;
use PhpOpcua\Client\ClientBuilder\ManagesTrustStoreTrait;
use PhpOpcua\Client\Event\NullEventDispatcher;
use PhpOpcua\Client\Module\Aggregate\AggregateModule;
use PhpOpcua\Client\Module\Browse\BrowseModule;
use PhpOpcua\Client\Module\ContinuationLimit;
use PhpOpcua\Client\Module\FileTransfer\FileTransferModule;
use PhpOpcua\Client\Module\History\HistoryModule;
use PhpOpcua\Client\Module\ModuleRegistry;
use PhpOpcua\Client\Module\NodeManagement\NodeManagementModule;
use PhpOpcua\Client\Module\ReadWrite\ReadWriteModule;
use PhpOpcua\Client\Module\ServerInfo\ServerInfoModule;
use PhpOpcua\Client\Module\ServiceModule;
use PhpOpcua\Client\Module\Subscription\SubscriptionModule;
use PhpOpcua\Client\Module\TranslateBrowsePath\TranslateBrowsePathModule;
use PhpOpcua\Client\Module\TypeDiscovery\TypeDiscoveryModule;
use PhpOpcua\Client\Protocol\HelloMessage;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Transport\ClientTransportInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;

/**
 * OPC UA client builder. Configures security, credentials, cache, and other options before connecting.
 *
 * All configuration methods return `self` for fluent chaining. Call {@see connect()} to
 * establish the connection and obtain a {@see Client} instance with operation methods.
 *
 * The builder is reusable: calling `connect()` multiple times creates independent
 * connected clients sharing the same configuration snapshot.
 *
 * @see ClientBuilderInterface
 * @see Client
 */
class ClientBuilder implements ClientBuilderInterface
{
    use ManagesTimeoutTrait;
    use ManagesAutoRetryTrait;
    use ManagesBatchingTrait;
    use ManagesCacheTrait;
    use ManagesBrowseDepthTrait;
    use ManagesEventDispatcherTrait;
    use ManagesTrustStoreTrait;
    use ManagesReadWriteConfigTrait;

    private SecurityPolicy $securityPolicy = SecurityPolicy::None;

    private SecurityMode $securityMode = SecurityMode::None;

    private ?string $username = null;

    private ?string $password = null;

    private ?string $clientCertPath = null;

    private ?string $clientKeyPath = null;

    private ?string $caCertPath = null;

    private ?string $userCertPath = null;

    private ?string $userKeyPath = null;

    private ExtensionObjectRepository $extensionObjectRepository;

    private LoggerInterface $logger;

    private ModuleRegistry $moduleRegistry;

    private ?ClientTransportInterface $transport = null;

    private int $maxMessageSize = HelloMessage::DEFAULT_MAX_MESSAGE_SIZE;

    private int $maxPages = ContinuationLimit::MAX_PAGES;

    private int $maxEmptyPages = ContinuationLimit::MAX_EMPTY_PAGES;

    /**
     * Create a new client builder instance.
     *
     * @param ?ExtensionObjectRepository $extensionObjectRepository Optional custom repository for extension object decoding.
     * @param ?LoggerInterface $logger Optional PSR-3 logger for connection events, retries, and errors.
     * @return static
     */
    public static function create(?ExtensionObjectRepository $extensionObjectRepository = null, ?LoggerInterface $logger = null): static
    {
        return new static($extensionObjectRepository, $logger);
    }

    /**
     * @param ?ExtensionObjectRepository $extensionObjectRepository Optional custom repository for extension object decoding.
     * @param ?LoggerInterface $logger Optional PSR-3 logger for connection events, retries, and errors.
     */
    final public function __construct(?ExtensionObjectRepository $extensionObjectRepository = null, ?LoggerInterface $logger = null)
    {
        $this->extensionObjectRepository = $extensionObjectRepository ?? new ExtensionObjectRepository();
        $this->logger = $logger ?? new NullLogger();
        $this->eventDispatcher = new NullEventDispatcher();
        $this->moduleRegistry = $this->createDefaultModuleRegistry();
    }

    /**
     * Add a custom service module to the client.
     *
     * @param ServiceModule $module The module instance to add.
     * @return static
     */
    public function addModule(ServiceModule $module): static
    {
        $this->moduleRegistry->add($module);

        return $this;
    }

    /**
     * Replace a built-in module with a custom implementation.
     *
     * @param class-string<ServiceModule> $moduleClass The class name of the module to replace.
     * @param ServiceModule $replacement The replacement module instance.
     * @return static
     */
    public function replaceModule(string $moduleClass, ServiceModule $replacement): static
    {
        $this->moduleRegistry->replace($moduleClass, $replacement);

        return $this;
    }

    /**
     * Create the default module registry with all built-in modules.
     *
     * @return ModuleRegistry
     */
    private function createDefaultModuleRegistry(): ModuleRegistry
    {
        $registry = new ModuleRegistry();

        foreach ($this->defaultModules() as $moduleClass) {
            $registry->add(new $moduleClass());
        }

        return $registry;
    }

    /**
     * Return the list of default built-in module classes.
     *
     * @return array<class-string<ServiceModule>>
     */
    private function defaultModules(): array
    {
        return [
            ReadWriteModule::class,
            BrowseModule::class,
            SubscriptionModule::class,
            HistoryModule::class,
            NodeManagementModule::class,
            TranslateBrowsePathModule::class,
            ServerInfoModule::class,
            TypeDiscoveryModule::class,
            AggregateModule::class,
            FileTransferModule::class,
        ];
    }

    /**
     * Set the PSR-3 logger for connection events, retries, and errors.
     *
     * @param LoggerInterface $logger
     * @return self
     */
    public function setLogger(LoggerInterface $logger): self
    {
        $this->logger = $logger;

        return $this;
    }

    /**
     * Get the configured logger.
     *
     * @return LoggerInterface
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Set the largest response the client accepts, in bytes. The default is 16 MiB.
     *
     * The limit is announced to the server and enforced while its message chunks are assembled,
     * so that a server cannot exhaust the memory of the process.
     *
     * @param int $bytes Maximum size in bytes; 0 removes the limit.
     * @return self
     *
     * @throws InvalidArgumentException If the size is negative.
     */
    public function setMaxMessageSize(int $bytes): self
    {
        if ($bytes < 0) {
            throw new InvalidArgumentException('The maximum message size cannot be negative');
        }

        $this->maxMessageSize = $bytes;

        return $this;
    }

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
     * @throws InvalidArgumentException If a limit is negative.
     */
    public function setMaxPages(int $pages, int $emptyPages = ContinuationLimit::MAX_EMPTY_PAGES): self
    {
        if ($pages < 0 || $emptyPages < 0) {
            throw new InvalidArgumentException('The page limits cannot be negative');
        }

        $this->maxPages = $pages;
        $this->maxEmptyPages = $emptyPages;

        return $this;
    }

    /**
     * Set a custom wire transport for the resulting {@see Client}.
     *
     * When unset (the default), the client uses {@see Transport\TcpTransport}.
     * Pass an alternative implementation of
     * {@see ClientTransportInterface} to target a
     * different wire encapsulation (`opc.tls://`, `opc.https://`, in-process
     * loopback, …) or to inject a mock transport in tests.
     *
     * @param ClientTransportInterface $transport
     * @return self
     */
    public function setTransport(ClientTransportInterface $transport): self
    {
        $this->transport = $transport;

        return $this;
    }

    /**
     * Get the configured transport, or `null` when the builder will fall back
     * to the default {@see Transport\TcpTransport}.
     *
     * @return ?ClientTransportInterface
     */
    public function getTransport(): ?ClientTransportInterface
    {
        return $this->transport;
    }

    /**
     * Return the extension object repository used for custom type decoding.
     *
     * @return ExtensionObjectRepository
     *
     * @see ExtensionObjectRepository
     */
    public function getExtensionObjectRepository(): ExtensionObjectRepository
    {
        return $this->extensionObjectRepository;
    }

    /**
     * Set the security policy for the connection.
     *
     * @param SecurityPolicy $policy The security policy to use.
     * @return self
     *
     * @see SecurityPolicy
     */
    public function setSecurityPolicy(SecurityPolicy $policy): self
    {
        $this->securityPolicy = $policy;

        return $this;
    }

    /**
     * Set the message security mode for the connection.
     *
     * @param SecurityMode $mode The security mode to use.
     * @return self
     *
     * @see SecurityMode
     */
    public function setSecurityMode(SecurityMode $mode): self
    {
        $this->securityMode = $mode;

        return $this;
    }

    /**
     * Set username/password credentials for session authentication.
     *
     * @param string $username The username.
     * @param string $password The password.
     * @return self
     */
    public function setUserCredentials(string $username, #[SensitiveParameter] string $password): self
    {
        $this->username = $username;
        $this->password = $password;

        return $this;
    }

    /**
     * Set the client application certificate and private key for channel-level security.
     *
     * @param string $certPath Path to the client certificate file (DER or PEM).
     * @param string $keyPath Path to the client private key file.
     * @param ?string $caCertPath Optional path to the CA certificate for chain validation.
     * @return self
     */
    public function setClientCertificate(string $certPath, string $keyPath, ?string $caCertPath = null): self
    {
        $this->clientCertPath = $certPath;
        $this->clientKeyPath = $keyPath;
        $this->caCertPath = $caCertPath;

        return $this;
    }

    /**
     * Set the user certificate and private key for X509 identity token authentication.
     *
     * @param string $certPath Path to the user certificate file.
     * @param string $keyPath Path to the user private key file.
     * @return self
     */
    public function setUserCertificate(string $certPath, string $keyPath): self
    {
        $this->userCertPath = $certPath;
        $this->userKeyPath = $keyPath;

        return $this;
    }

    /**
     * Connect to an OPC UA server endpoint.
     *
     * Creates a new {@see Client} instance with a snapshot of the current configuration,
     * establishes the TCP connection, handshake, secure channel, and session.
     *
     * @param string $endpointUrl The OPC UA endpoint URL (e.g. "opc.tcp://host:4840").
     * @return Client
     *
     * @throws Exception\ConfigurationException If the endpoint URL is invalid.
     * @throws Exception\ConnectionException If the TCP connection or handshake fails.
     * @throws Exception\ServiceException If a protocol-level error occurs during session creation.
     */
    public function connect(string $endpointUrl): Client
    {
        $this->ensureCacheInitialized();

        return new Client(
            endpointUrl: $endpointUrl,
            securityPolicy: $this->securityPolicy,
            securityMode: $this->securityMode,
            clientCertPath: $this->clientCertPath,
            clientKeyPath: $this->clientKeyPath,
            caCertPath: $this->caCertPath,
            username: $this->username,
            password: $this->password,
            userCertPath: $this->userCertPath,
            userKeyPath: $this->userKeyPath,
            logger: $this->logger,
            eventDispatcher: $this->eventDispatcher,
            trustStore: $this->trustStore,
            trustPolicy: $this->trustPolicy,
            autoAcceptEnabled: $this->autoAcceptEnabled,
            autoAcceptForce: $this->autoAcceptForce,
            cache: $this->cache,
            cacheInitialized: $this->cacheInitialized,
            cacheCodec: $this->getCacheCodec(),
            timeout: $this->timeout,
            autoRetry: $this->autoRetry,
            batchSize: $this->batchSize,
            defaultBrowseMaxDepth: $this->defaultBrowseMaxDepth,
            autoDetectWriteType: $this->autoDetectWriteType,
            readMetadataCache: $this->readMetadataCache,
            extensionObjectRepository: $this->extensionObjectRepository,
            enumMappings: $this->enumMappings,
            moduleRegistry: $this->moduleRegistry,
            transport: $this->transport,
            verifyApplicationUri: $this->verifyApplicationUri,
            sessionTimeout: $this->sessionTimeout,
            recreateExpiredSession: $this->recreateExpiredSession,
            renewSecurityToken: $this->renewSecurityToken,
            reactivateSession: $this->reactivateSession,
            resumeSession: $this->resumeSessionState,
            operationRetries: $this->operationRetries,
            maxMessageSize: $this->maxMessageSize,
            maxPages: $this->maxPages,
            maxEmptyPages: $this->maxEmptyPages,
        );
    }
}
