<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Client;

use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Exception\HandshakeException;
use PhpOpcua\Client\Exception\MessageTypeException;
use PhpOpcua\Client\Exception\ProtocolException;
use PhpOpcua\Client\Exception\SecurityException;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Module\Browse\GetEndpointsService;
use PhpOpcua\Client\Protocol\AcknowledgeMessage;
use PhpOpcua\Client\Protocol\HelloMessage;
use PhpOpcua\Client\Protocol\MessageHeader;
use PhpOpcua\Client\Protocol\SecureChannelRequest;
use PhpOpcua\Client\Protocol\SecureChannelResponse;
use PhpOpcua\Client\Protocol\ServiceTypeId;
use PhpOpcua\Client\Protocol\SessionService;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Transport\ClientTransportInterface;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\UserTokenPolicy;

/**
 * Provides OPC UA handshake and server certificate discovery for the connected client.
 */
trait ManagesHandshakeTrait
{
    /**
     * Perform the HEL/ACK handshake with the server.
     *
     * @param string $endpointUrl The OPC UA endpoint URL.
     * @return void
     *
     * @throws ProtocolException If the server responds with an error or unexpected message type.
     */
    private function doHandshake(string $endpointUrl): void
    {
        $hello = new HelloMessage(maxMessageSize: $this->maxMessageSize, endpointUrl: $endpointUrl);
        $this->logger->debug('Sending HEL message to {url}', $this->logContext(['url' => $endpointUrl]));
        $this->transport->send($hello->encode());

        $response = $this->transport->receive();
        $decoder = new BinaryDecoder($response);
        $header = MessageHeader::decode($decoder);

        if ($header->getMessageType() === 'ERR') {
            $errorCode = $decoder->readUInt32();
            $errorMessage = $decoder->readString();
            throw new HandshakeException($errorCode, $errorMessage ?? '');
        }

        if ($header->getMessageType() !== 'ACK') {
            throw new MessageTypeException('ACK', $header->getMessageType());
        }

        $ack = AcknowledgeMessage::decode($decoder);

        $negotiatedBufferSize = min($ack->getReceiveBufferSize(), HelloMessage::DEFAULT_BUFFER_SIZE);
        $this->logger->debug('ACK received (receiveBufferSize={bufferSize}, negotiated={negotiated})', $this->logContext([
            'bufferSize' => $ack->getReceiveBufferSize(),
            'negotiated' => $negotiatedBufferSize,
        ]));

        $this->transport->setReceiveBufferSize($negotiatedBufferSize);
    }

    /**
     * Discover the server certificate by connecting with no security and querying endpoints.
     *
     * @param string $host The server hostname.
     * @param int $port The server port.
     * @param string $endpointUrl The OPC UA endpoint URL.
     * @return void
     *
     * @throws SecurityException If the server certificate cannot be obtained.
     * @throws ProtocolException If the discovery handshake fails.
     */
    private function discoverServerCertificate(string $host, int $port, string $endpointUrl, bool $requireCertificate = true): void
    {
        $this->logger->debug('Discovering server certificate from {host}:{port}', $this->logContext(['host' => $host, 'port' => $port]));
        $discoveryTransport = $this->transport->createProbe();
        $discoveryTransport->connect($host, $port, $this->timeout);

        $session = $this->performDiscoveryHandshake($discoveryTransport, $endpointUrl);

        $getEndpointsService = new GetEndpointsService($session);
        $request = $getEndpointsService->encodeGetEndpointsRequest(1, $endpointUrl, NodeId::numeric(0, ServiceTypeId::NULL));
        $this->logger->debug('Discovery GetEndpoints request for {url}', $this->logContext(['url' => $endpointUrl]));
        $discoveryTransport->send($request);

        $responseBody = $this->receiveDiscoveryResponse($discoveryTransport);
        $this->logger->debug('Discovery GetEndpoints response received', $this->logContext());
        $decoder = new BinaryDecoder($responseBody);
        $endpoints = $getEndpointsService->decodeGetEndpointsResponse($decoder);

        $this->extractServerCertificateFromEndpoints($endpoints);

        $discoveryTransport->close();

        if ($requireCertificate && $this->serverCertDer === null) {
            throw new SecurityException('Could not obtain server certificate from GetEndpoints');
        }
    }

    /**
     * Receive a response on the unsecured discovery channel, assembling its chunks.
     *
     * @param ClientTransportInterface $transport The temporary transport.
     * @return string The response body, starting with the sequence header.
     *
     * @throws ServiceException If the server returned an ERR message or aborted the response.
     * @throws ProtocolException If a chunk is truncated or belongs to a different request, or the response is too large.
     */
    private function receiveDiscoveryResponse(ClientTransportInterface $transport): string
    {
        $body = '';
        $requestId = null;

        do {
            $chunk = $transport->receive();
            $this->assertNotErrorMessage($chunk);
            $chunkType = $chunk[3] ?? 'F';
            $chunkBody = substr($chunk, MessageHeader::HEADER_SIZE + 4);
            $chunkRequestId = $this->readChunkRequestId($chunkBody);
            $requestId ??= $chunkRequestId;

            if ($chunkRequestId !== $requestId) {
                throw new ProtocolException(sprintf('Message chunk for request %d received while assembling request %d', $chunkRequestId, $requestId));
            }

            if ($chunkType === 'A') {
                throw $this->abortException($chunkBody);
            }

            $body .= $body === '' ? $chunkBody : substr($chunkBody, 12);

            if ($chunkType === 'C' && $this->maxMessageSize > 0 && strlen($body) > $this->maxMessageSize) {
                $transport->close();
                throw new ProtocolException("Response larger than the maximum message size of {$this->maxMessageSize} bytes");
            }
        } while ($chunkType === 'C');

        return $body;
    }

    /**
     * Perform a discovery handshake on a temporary transport to obtain a SessionService.
     *
     * @param ClientTransportInterface $transport The temporary transport.
     * @param string $endpointUrl The OPC UA endpoint URL.
     * @return SessionService
     *
     * @throws ProtocolException If the handshake fails.
     */
    private function performDiscoveryHandshake(ClientTransportInterface $transport, string $endpointUrl): SessionService
    {
        $this->logger->debug('Discovery HEL for {url}', $this->logContext(['url' => $endpointUrl]));
        $helloMessage = new HelloMessage(maxMessageSize: $this->maxMessageSize, endpointUrl: $endpointUrl);
        $transport->send($helloMessage->encode());
        $helloResponse = $transport->receive();
        $helloDecoder = new BinaryDecoder($helloResponse);
        $helloHeader = MessageHeader::decode($helloDecoder);
        if ($helloHeader->getMessageType() === 'ERR') {
            $errorCode = $helloDecoder->readUInt32();
            $errorMessage = $helloDecoder->readString();
            throw new HandshakeException($errorCode, $errorMessage ?? '');
        }
        if ($helloHeader->getMessageType() !== 'ACK') {
            throw new MessageTypeException('ACK', $helloHeader->getMessageType());
        }
        AcknowledgeMessage::decode($helloDecoder);

        if ($transport->isSecureChannelExternal()) {
            // TLS already wraps the channel — synthetic IDs are enough for
            // the probe's GetEndpoints exchange.
            $this->logger->debug('Discovery: secure channel supplied by transport (TLS), skipping OPN', $this->logContext());

            return new SessionService(1, 1);
        }

        $this->logger->debug('Discovery ACK received, sending OPN request', $this->logContext());
        $opnRequest = new SecureChannelRequest();
        $transport->send($opnRequest->encode());
        $opnResponse = $transport->receive();
        $this->logger->debug('Discovery OPN response received', $this->logContext());
        $opnDecoder = new BinaryDecoder($opnResponse);
        $opnHeader = MessageHeader::decode($opnDecoder);
        if ($opnHeader->getMessageType() !== 'OPN') {
            throw new MessageTypeException('OPN', $opnHeader->getMessageType());
        }
        $opnDecoder->readUInt32();
        $scResponse = SecureChannelResponse::decode($opnDecoder);

        return new SessionService($scResponse->getSecureChannelId(), $scResponse->getTokenId());
    }

    /**
     * Extract the server certificate from discovered endpoints matching the configured security.
     *
     * @param \PhpOpcua\Client\Types\EndpointDescription[] $endpoints
     * @return void
     */
    private function extractServerCertificateFromEndpoints(array $endpoints): void
    {
        foreach ($endpoints as $ep) {
            if ($ep->getSecurityPolicyUri() === $this->securityPolicy->value
                && $ep->getSecurityMode() === $this->securityMode->value
            ) {
                if ($ep->getServerCertificate() !== null) {
                    $this->serverCertDer = $ep->getServerCertificate();
                }
                $this->expectedServerApplicationUri = $ep->applicationUri;
                $this->extractTokenPolicies($ep);

                break;
            }
        }

        if ($this->serverCertDer === null) {
            foreach ($endpoints as $ep) {
                if ($ep->getServerCertificate() !== null) {
                    $this->serverCertDer = $ep->getServerCertificate();
                    $this->expectedServerApplicationUri = $ep->applicationUri;

                    break;
                }
            }
        }
    }

    /**
     * Extract user identity token policy IDs from an endpoint description.
     *
     * @param \PhpOpcua\Client\Types\EndpointDescription $endpoint
     * @return void
     */
    private function extractTokenPolicies(\PhpOpcua\Client\Types\EndpointDescription $endpoint): void
    {
        $byType = [0 => [], 1 => [], 2 => []];
        foreach ($endpoint->getUserIdentityTokens() as $tp) {
            $type = $tp->getTokenType();
            if (isset($byType[$type])) {
                $byType[$type][] = $tp;
            }
        }

        if ($byType[0] !== []) {
            $this->anonymousPolicyId = $byType[0][0]->getPolicyId();
        }

        $channelPolicyUri = $this->securityPolicy->value;

        $picked = $this->pickTokenPolicy($byType[1], $channelPolicyUri);
        if ($picked !== null) {
            $this->usernamePolicyId = $picked->getPolicyId();
            $this->usernameTokenSecurityPolicyUri = $picked->getSecurityPolicyUri();
        }

        $picked = $this->pickTokenPolicy($byType[2], $channelPolicyUri);
        if ($picked !== null) {
            $this->certificatePolicyId = $picked->getPolicyId();
        }
    }

    /**
     * Choose the best UserTokenPolicy for the current SecureChannel.
     *
     * @param UserTokenPolicy[] $candidates
     * @param string $channelPolicyUri
     * @return ?UserTokenPolicy
     */
    private function pickTokenPolicy(array $candidates, string $channelPolicyUri): ?UserTokenPolicy
    {
        if ($candidates === []) {
            return null;
        }

        foreach ($candidates as $tp) {
            if ($tp->getSecurityPolicyUri() === $channelPolicyUri) {
                return $tp;
            }
        }

        foreach ($candidates as $tp) {
            $uri = $tp->getSecurityPolicyUri();
            if ($uri === null || $uri === '') {
                return $tp;
            }
        }

        $preferred = [
            SecurityPolicy::Basic256Sha256->value,
            SecurityPolicy::Aes128Sha256RsaOaep->value,
            SecurityPolicy::Aes256Sha256RsaPss->value,
            SecurityPolicy::Basic256->value,
            SecurityPolicy::Basic128Rsa15->value,
        ];

        foreach ($preferred as $uri) {
            foreach ($candidates as $tp) {
                if ($tp->getSecurityPolicyUri() === $uri) {
                    return $tp;
                }
            }
        }

        return $candidates[0];
    }
}
