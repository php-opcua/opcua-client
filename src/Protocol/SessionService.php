<?php

declare(strict_types=1);

namespace PhpOpcua\Client\Protocol;

use OpenSSLAsymmetricKey;
use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\SecurityException;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Security\MessageSecurity;
use PhpOpcua\Client\Security\SecureChannel;
use PhpOpcua\Client\Security\SecurityMode;
use PhpOpcua\Client\Security\SecurityPolicy;
use PhpOpcua\Client\Types\LocalizedText;
use PhpOpcua\Client\Types\NodeId;
use SensitiveParameter;

class SessionService
{
    private int $sequenceNumber = 2;

    private string $usernamePolicyId = 'username';

    private ?string $lastEccServerEphemeralKey = null;

    private ?string $currentEccServerEphemeralKey = null;

    private ?string $lastClientNonce = null;

    private string $certificatePolicyId = 'certificate';

    private string $anonymousPolicyId = 'anonymous';

    private ?string $usernameTokenSecurityPolicyUri = null;

    private ?string $userTokenServerCertDer = null;

    private ?MessageSecurity $userTokenMessageSecurity = null;

    /**
     * @param int $secureChannelId
     * @param int $tokenId
     * @param ?SecureChannel $secureChannel
     */
    public function __construct(
        private readonly int $secureChannelId,
        private int $tokenId,
        private readonly ?SecureChannel $secureChannel = null,
    ) {
    }

    /**
     * @param string|null $serverCertDer
     * @param MessageSecurity|null $messageSecurity
     * @return void
     */
    public function setUserTokenEncryptionContext(
        ?string $serverCertDer,
        ?MessageSecurity $messageSecurity,
    ): void {
        $this->userTokenServerCertDer = $serverCertDer;
        $this->userTokenMessageSecurity = $messageSecurity;
    }

    /**
     * @param ?string $usernamePolicyId
     * @param ?string $certificatePolicyId
     * @param ?string $anonymousPolicyId
     * @param ?string $usernameTokenSecurityPolicyUri
     */
    public function setUserTokenPolicyIds(
        ?string $usernamePolicyId = null,
        ?string $certificatePolicyId = null,
        ?string $anonymousPolicyId = null,
        ?string $usernameTokenSecurityPolicyUri = null,
    ): void {
        if ($usernamePolicyId !== null) {
            $this->usernamePolicyId = $usernamePolicyId;
        }
        if ($certificatePolicyId !== null) {
            $this->certificatePolicyId = $certificatePolicyId;
        }
        if ($anonymousPolicyId !== null) {
            $this->anonymousPolicyId = $anonymousPolicyId;
        }
        $this->usernameTokenSecurityPolicyUri = $usernameTokenSecurityPolicyUri;
    }

    public function getSecureChannelId(): int
    {
        if ($this->secureChannel !== null) {
            return $this->secureChannel->getSecureChannelId();
        }

        return $this->secureChannelId;
    }

    public function getTokenId(): int
    {
        if ($this->secureChannel !== null) {
            return $this->secureChannel->getTokenId();
        }

        return $this->tokenId;
    }

    /**
     * @param int $tokenId
     * @return void
     */
    public function setTokenId(int $tokenId): void
    {
        $this->tokenId = $tokenId;
    }

    public function getNextSequenceNumber(): int
    {
        if ($this->secureChannel !== null) {
            return $this->secureChannel->getNextSequenceNumber();
        }

        return $this->sequenceNumber++;
    }

    public function getSecureChannel(): ?SecureChannel
    {
        return $this->secureChannel;
    }

    private function requireSecureChannel(): SecureChannel
    {
        return $this->secureChannel ?? throw new SecurityException('Secure channel not established');
    }

    /**
     * @param int $requestId
     * @param string $endpointUrl
     * @param float $requestedSessionTimeout Session timeout in milliseconds.
     */
    public function encodeCreateSessionRequest(int $requestId, string $endpointUrl, float $requestedSessionTimeout = 120000.0): string
    {
        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
            return $this->encodeCreateSessionRequestSecure($requestId, $endpointUrl, $requestedSessionTimeout);
        }

        $body = new BinaryEncoder();
        $this->writeSecurityHeader($body);
        $this->writeSequenceHeader($body, $requestId);

        $body->writeNodeId(NodeId::numeric(0, ServiceTypeId::CREATE_SESSION_REQUEST));

        $this->writeRequestHeader($body, $requestId);

        $this->writeCreateSessionBody($body, $endpointUrl, $requestedSessionTimeout);

        return $this->wrapInMessage($body->getBuffer(), 'MSG');
    }

    /**
     * @param BinaryDecoder $decoder
     * @return array{sessionId: NodeId, authenticationToken: NodeId, revisedSessionTimeout: float, serverNonce: ?string, serverCertificate: ?string}
     */
    public function decodeCreateSessionResponse(BinaryDecoder $decoder): array
    {
        $this->readSecurityHeader($decoder);
        $this->readSequenceHeader($decoder);

        $typeId = $decoder->readNodeId();

        $status = $this->readResponseHeader($decoder);

        ServiceFault::throwIf($typeId, $status);

        $sessionId = $decoder->readNodeId();
        $authenticationToken = $decoder->readNodeId();
        $revisedSessionTimeout = $decoder->readDouble();
        $serverNonce = $decoder->readByteString();
        $serverCertificate = $decoder->readByteString();

        $endpointCount = $decoder->readInt32();
        for ($i = 0; $i < $endpointCount; $i++) {
            $this->skipEndpointDescription($decoder);
        }

        $certCount = $decoder->readInt32();
        for ($i = 0; $i < $certCount; $i++) {
            $this->skipSignedSoftwareCertificate($decoder);
        }

        $decoder->readString();
        $serverSignature = $decoder->readByteString();

        $decoder->readUInt32();

        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
            $this->verifyServerSignature($serverCertificate, $serverSignature);
        }

        $eccServerEphemeralKey = $this->readEccServerEphemeralKey($decoder);

        return [
            'sessionId' => $sessionId,
            'authenticationToken' => $authenticationToken,
            'revisedSessionTimeout' => $revisedSessionTimeout,
            'serverNonce' => $serverNonce,
            'serverCertificate' => $serverCertificate,
            'eccServerEphemeralKey' => $eccServerEphemeralKey,
        ];
    }

    /**
     * @param int $requestId
     * @param NodeId $authenticationToken
     * @param ?string $username
     * @param ?string $password
     * @param ?string $userCertDer
     * @param ?OpenSSLAsymmetricKey $userPrivateKey
     * @param ?string $serverNonce
     */
    public function encodeActivateSessionRequest(
        int $requestId,
        NodeId $authenticationToken,
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
        ?string $userCertDer = null,
        ?OpenSSLAsymmetricKey $userPrivateKey = null,
        ?string $serverNonce = null,
        ?string $eccServerEphemeralKey = null,
    ): string {
        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
            return $this->encodeActivateSessionRequestSecure(
                $requestId,
                $authenticationToken,
                $username,
                $password,
                $userCertDer,
                $userPrivateKey,
                $serverNonce,
                $eccServerEphemeralKey,
            );
        }

        $body = new BinaryEncoder();
        $this->writeSecurityHeader($body);
        $this->writeSequenceHeader($body, $requestId);

        $body->writeNodeId(NodeId::numeric(0, ServiceTypeId::ACTIVATE_SESSION_REQUEST));

        $body->writeNodeId($authenticationToken);
        $body->writeDateTime(new \DateTimeImmutable());
        $body->writeUInt32($requestId);
        $body->writeUInt32(0);
        $body->writeString(null);
        $body->writeUInt32(10000);
        $body->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
        $body->writeByte(0);

        $body->writeString(null);
        $body->writeByteString(null);

        $body->writeInt32(0);

        $body->writeInt32(0);

        $this->writeIdentityToken(
            $body,
            $username,
            $password,
            $userCertDer,
            $serverNonce,
        );

        if ($userCertDer !== null && $userPrivateKey !== null && $serverNonce !== null) {
            $this->writeUserTokenSignature($body, $userPrivateKey, $serverNonce);
        } else {
            $body->writeString(null);
            $body->writeByteString(null);
        }

        return $this->wrapInMessage($body->getBuffer(), 'MSG');
    }

    /**
     * @param BinaryDecoder $decoder
     * @return ?string The server nonce to sign the next ActivateSession with.
     */
    public function decodeActivateSessionResponse(BinaryDecoder $decoder): ?string
    {
        $this->readSecurityHeader($decoder);
        $this->readSequenceHeader($decoder);

        $typeId = $decoder->readNodeId();
        $statusCode = $this->readResponseHeader($decoder);

        ServiceFault::throwIf($typeId, $statusCode);

        if (($statusCode & 0x80000000) !== 0) {
            throw new ServiceException(sprintf('ActivateSession failed with status 0x%08X', $statusCode), $statusCode);
        }

        $serverNonce = $decoder->readByteString();
        $count = $decoder->readInt32();
        for ($i = 0; $i < $count; $i++) {
            $decoder->readUInt32();
        }
        $decoder->skipDiagnosticInfoArray();

        return $serverNonce;
    }

    /**
     * @param BinaryEncoder $encoder
     */
    private function writeSecurityHeader(BinaryEncoder $encoder): void
    {
        $encoder->writeUInt32($this->getTokenId());
    }

    /**
     * @param BinaryEncoder $encoder
     * @param int $requestId
     */
    private function writeSequenceHeader(BinaryEncoder $encoder, int $requestId): void
    {
        $encoder->writeUInt32($this->getNextSequenceNumber());
        $encoder->writeUInt32($requestId);
    }

    /**
     * @param BinaryEncoder $encoder
     * @param int $requestHandle
     */
    private function writeRequestHeader(BinaryEncoder $encoder, int $requestHandle): void
    {
        $encoder->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
        $encoder->writeDateTime(new \DateTimeImmutable());
        $encoder->writeUInt32($requestHandle);
        $encoder->writeUInt32(0);
        $encoder->writeString(null);
        $encoder->writeUInt32(10000);
        $encoder->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
        $encoder->writeByte(0);
    }

    /**
     * @param BinaryDecoder $decoder
     */
    private function readSecurityHeader(BinaryDecoder $decoder): void
    {
        $decoder->readUInt32();
    }

    /**
     * @param BinaryDecoder $decoder
     */
    private function readSequenceHeader(BinaryDecoder $decoder): void
    {
        $decoder->readUInt32();
        $decoder->readUInt32();
    }

    /**
     * @param BinaryDecoder $decoder
     */
    public function readResponseHeader(BinaryDecoder $decoder): int
    {
        $decoder->readInt64();
        $decoder->readUInt32();
        $statusCode = $decoder->readUInt32();
        $diagMask = $decoder->readByte();
        $decoder->skipDiagnosticInfoBody($diagMask);
        $count = $decoder->readInt32();
        for ($i = 0; $i < $count; $i++) {
            $decoder->readString();
        }

        $additionalHeaderTypeId = $decoder->readNodeId();
        $additionalHeaderEncoding = $decoder->readByte();

        if (getenv('OPCUA_ECC_DEBUG')) {
            fwrite(STDERR, '[ECC] AdditionalHeader: typeId=' . $additionalHeaderTypeId . ' encoding=' . $additionalHeaderEncoding . "\n");
        }

        if ($additionalHeaderEncoding === 0x01) {
            $bodyLen = $decoder->readInt32();
            $bodyBytes = $decoder->readRawBytes($bodyLen);
            if (getenv('OPCUA_ECC_DEBUG')) {
                fwrite(STDERR, '[ECC] AdditionalHeader body: ' . $bodyLen . 'b hex=' . bin2hex(substr($bodyBytes, 0, 40)) . "...\n");
            }
            $this->parseAdditionalParameters($bodyBytes);
        }

        return $statusCode;
    }

    /**
     * @param string $bodyBytes
     */
    private function parseAdditionalParameters(string $bodyBytes): void
    {
        $dec = new BinaryDecoder($bodyBytes);

        $paramCount = $dec->readInt32();
        for ($i = 0; $i < $paramCount; $i++) {
            $dec->readUInt16();
            $key = $dec->readString();

            $variantEncoding = $dec->readByte();
            if ($key === 'ECDHKey' && ($variantEncoding & 0x3F) === 22) {
                $dec->readNodeId();
                $extEncoding = $dec->readByte();
                if ($extEncoding === 0x01) {
                    $dec->readInt32();
                    $publicKey = $dec->readByteString();
                    $signature = $dec->readByteString();
                    $this->verifyEccEphemeralKeySignature($publicKey, $signature);
                    $this->lastEccServerEphemeralKey = $publicKey;
                }
            } else {
                $this->skipVariantValue($dec, $variantEncoding);
            }
        }
    }

    /**
     * @param ?string $publicKey
     * @param ?string $signature
     *
     * @throws ServiceException If the signature does not verify.
     */
    private function verifyEccEphemeralKeySignature(?string $publicKey, ?string $signature): void
    {
        if ($this->secureChannel === null || ! $this->secureChannel->isSecurityActive()) {
            return;
        }

        if ($publicKey === null || $publicKey === '') {
            return;
        }

        $serverCertDer = $this->secureChannel->getServerCertDer();
        if ($serverCertDer === null) {
            throw new ServiceException('Cannot verify the ECDH ephemeral key signature: server certificate unavailable');
        }

        if ($signature === null || $signature === '') {
            throw new ServiceException('ECDH ephemeral key is missing the server signature');
        }

        $policy = $this->secureChannel->getPolicy();
        $messageSecurity = $this->secureChannel->getMessageSecurity();

        if ($policy->isEcc()) {
            $coordinateSize = (int) ($policy->getEphemeralKeyLength() / 2);
            $signature = $messageSecurity->ecdsaRawToDer($signature, $coordinateSize);
        }

        $serverLeafCert = $this->extractLeafCertificate($serverCertDer);
        $ok = $messageSecurity->asymmetricVerify($publicKey, $signature, $serverLeafCert, $policy);
        if (! $ok) {
            throw new ServiceException('ECDH ephemeral key server signature verification failed');
        }
    }

    /**
     * @param BinaryDecoder $dec
     * @param int $encoding
     */
    private function skipVariantValue(BinaryDecoder $dec, int $encoding): void
    {
        $builtinType = $encoding & 0x3F;
        match ($builtinType) {
            1 => $dec->readByte(),
            2, 3 => $dec->readByte(),
            4, 5 => $dec->readRawBytes(2),
            6, 7 => $dec->readUInt32(),
            8, 9 => $dec->readRawBytes(8),
            10 => $dec->readRawBytes(4),
            11 => $dec->readRawBytes(8),
            12 => $dec->readString(),
            13 => $dec->readRawBytes(8),
            14 => $dec->readRawBytes(16),
            15, 16 => $dec->readByteString(),
            22 => $this->skipExtensionObject($dec),
            default => null,
        };
    }

    /**
     * @param BinaryDecoder $dec
     */
    private function skipExtensionObject(BinaryDecoder $dec): void
    {
        $dec->readNodeId();
        $enc = $dec->readByte();
        if ($enc === 0x01) {
            $len = $dec->readInt32();
            $dec->readRawBytes($len);
        }
    }

    /**
     * @return ?string
     */
    /**
     * @param BinaryEncoder $body
     * @param string $eccPolicyUri
     */
    private function writeEcdhAdditionalHeader(BinaryEncoder $body, string $eccPolicyUri): void
    {
        $inner = new BinaryEncoder();
        $inner->writeInt32(1);
        $inner->writeUInt16(0);
        $inner->writeString('ECDHPolicyUri');
        $inner->writeByte(12);
        $inner->writeString($eccPolicyUri);
        $innerBytes = $inner->getBuffer();

        $body->writeNodeId(NodeId::numeric(0, 17537));
        $body->writeByte(0x01);
        $body->writeInt32(strlen($innerBytes));
        $body->writeRawBytes($innerBytes);
    }

    public function getLastEccServerEphemeralKey(): ?string
    {
        return $this->lastEccServerEphemeralKey;
    }

    /**
     * @param BinaryDecoder $decoder
     * @return ?string
     */
    private function readEccServerEphemeralKey(BinaryDecoder $decoder): ?string
    {
        $remaining = $decoder->getRemainingLength();
        if ($remaining <= 0) {
            return null;
        }

        if (getenv('OPCUA_ECC_DEBUG')) {
            fwrite(STDERR, "[ECC] CreateSession response: $remaining bytes remaining after maxRequestSize\n");
            $rawRemaining = $decoder->readRawBytes($remaining);
            fwrite(STDERR, '[ECC] Remaining hex: ' . bin2hex(substr($rawRemaining, 0, min(80, $remaining))) . "\n");

            $innerDec = new BinaryDecoder($rawRemaining);

            try {
                $key = $innerDec->readByteString();
                fwrite(STDERR, '[ECC] eccServerEphemeralKey: ' . strlen($key ?? '') . " bytes\n");

                return $key;
            } catch (\Throwable $e) {
                fwrite(STDERR, '[ECC] Failed to read eccServerEphemeralKey: ' . $e->getMessage() . "\n");

                return null;
            }
        }

        try {
            return $decoder->readByteString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param string $bodyBytes
     * @param string $msgType
     */
    private function wrapInMessage(string $bodyBytes, string $msgType): string
    {
        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
        }

        $totalSize = MessageHeader::HEADER_SIZE + 4 + strlen($bodyBytes);

        $encoder = new BinaryEncoder();
        $header = new MessageHeader($msgType, 'F', $totalSize);
        $header->encode($encoder);
        $encoder->writeUInt32($this->getSecureChannelId());
        $encoder->writeRawBytes($bodyBytes);

        return $encoder->getBuffer();
    }

    /**
     * @param string $innerBody
     * @param string $msgType
     */
    public function wrapWithSecureChannel(string $innerBody, string $msgType = 'MSG'): string
    {
        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
            return $this->secureChannel->buildMessage($innerBody, $msgType);
        }

        $body = new BinaryEncoder();
        $body->writeUInt32($this->getTokenId());
        $body->writeUInt32($this->getNextSequenceNumber());

        $decoder = new BinaryDecoder($innerBody);
        $decoder->readNodeId();
        $decoder->readNodeId();
        $decoder->readInt64();
        $requestHandle = $decoder->readUInt32();
        $body->writeUInt32($requestHandle);

        $body->writeRawBytes($innerBody);
        $bodyBytes = $body->getBuffer();
        $totalSize = MessageHeader::HEADER_SIZE + 4 + strlen($bodyBytes);

        $encoder = new BinaryEncoder();
        $header = new MessageHeader($msgType, 'F', $totalSize);
        $header->encode($encoder);
        $encoder->writeUInt32($this->getSecureChannelId());
        $encoder->writeRawBytes($bodyBytes);

        return $encoder->getBuffer();
    }

    /**
     * @param string $rawResponse
     */
    public function unwrapResponse(string $rawResponse): string
    {
        if ($this->secureChannel !== null && $this->secureChannel->isSecurityActive()) {
            return $this->secureChannel->processMessage($rawResponse);
        }

        return substr($rawResponse, MessageHeader::HEADER_SIZE + 4);
    }

    /**
     * @param int $requestId
     * @param string $endpointUrl
     * @param float $requestedSessionTimeout
     */
    private function encodeCreateSessionRequestSecure(int $requestId, string $endpointUrl, float $requestedSessionTimeout): string
    {
        $innerBody = new BinaryEncoder();

        $innerBody->writeNodeId(NodeId::numeric(0, ServiceTypeId::CREATE_SESSION_REQUEST));

        $eccPolicyUri = ($this->secureChannel !== null && $this->secureChannel->getPolicy()->isEcc())
            ? $this->secureChannel->getPolicy()->value : null;

        $innerBody->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
        $innerBody->writeDateTime(new \DateTimeImmutable());
        $innerBody->writeUInt32($requestId);
        $innerBody->writeUInt32(0);
        $innerBody->writeString(null);
        $innerBody->writeUInt32(10000);
        if ($eccPolicyUri !== null) {
            $this->writeEcdhAdditionalHeader($innerBody, $eccPolicyUri);
        } else {
            $innerBody->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
            $innerBody->writeByte(0);
        }

        $secureChannel = $this->requireSecureChannel();
        $clientCertDer = $secureChannel->getClientCertDer();
        $applicationUri = $clientCertDer !== null
            ? ($secureChannel->getCertificateManager()->getApplicationUri($clientCertDer) ?? 'urn:opcua-client:client')
            : 'urn:opcua-client:client';
        $innerBody->writeString($applicationUri);
        $innerBody->writeString(null);
        $innerBody->writeLocalizedText(new LocalizedText(null, 'opcua-client'));
        $innerBody->writeUInt32(1);
        $innerBody->writeString(null);
        $innerBody->writeString(null);
        $innerBody->writeInt32(0);

        $innerBody->writeString(null);
        $innerBody->writeString($endpointUrl);
        $innerBody->writeString('opcua-client-session');

        $nonce = random_bytes(32);
        $this->lastClientNonce = $nonce;
        $innerBody->writeByteString($nonce);

        $innerBody->writeByteString($clientCertDer);

        $innerBody->writeDouble($requestedSessionTimeout);
        $innerBody->writeUInt32(0);

        return $secureChannel->buildMessage($innerBody->getBuffer());
    }

    /**
     * @param int $requestId
     * @param NodeId $authenticationToken
     * @param ?string $username
     * @param ?string $password
     * @param ?string $userCertDer
     * @param ?OpenSSLAsymmetricKey $userPrivateKey
     * @param ?string $serverNonce
     */
    private function encodeActivateSessionRequestSecure(
        int $requestId,
        NodeId $authenticationToken,
        ?string $username,
        #[SensitiveParameter]
        ?string $password,
        ?string $userCertDer,
        ?OpenSSLAsymmetricKey $userPrivateKey,
        ?string $serverNonce,
        ?string $eccServerEphemeralKey = null,
    ): string {
        $innerBody = new BinaryEncoder();

        $innerBody->writeNodeId(NodeId::numeric(0, ServiceTypeId::ACTIVATE_SESSION_REQUEST));

        $innerBody->writeNodeId($authenticationToken);
        $innerBody->writeDateTime(new \DateTimeImmutable());
        $innerBody->writeUInt32($requestId);
        $innerBody->writeUInt32(0);
        $innerBody->writeString(null);
        $innerBody->writeUInt32(10000);
        if ($this->secureChannel !== null && $this->secureChannel->getPolicy()->isEcc()) {
            $this->writeEcdhAdditionalHeader($innerBody, $this->secureChannel->getPolicy()->value);
        } else {
            $innerBody->writeNodeId(NodeId::numeric(0, ServiceTypeId::NULL));
            $innerBody->writeByte(0);
        }

        $this->currentEccServerEphemeralKey = $eccServerEphemeralKey;

        $this->writeClientSignature($innerBody, $serverNonce);

        $innerBody->writeInt32(0);

        $innerBody->writeInt32(0);

        $this->writeIdentityToken(
            $innerBody,
            $username,
            $password,
            $userCertDer,
            $serverNonce,
        );

        if ($userCertDer !== null && $userPrivateKey !== null && $serverNonce !== null) {
            $this->writeUserTokenSignature($innerBody, $userPrivateKey, $serverNonce);
        } else {
            $innerBody->writeString(null);
            $innerBody->writeByteString(null);
        }

        return $this->requireSecureChannel()->buildMessage($innerBody->getBuffer());
    }

    /**
     * @param ?string $serverCertDer
     * @param ?string $serverSignature
     *
     * @throws ServiceException If the signature is missing or does not verify.
     */
    private function verifyServerSignature(?string $serverCertDer, ?string $serverSignature): void
    {
        $secureChannel = $this->requireSecureChannel();

        if ($serverCertDer === null || $serverCertDer === '' || $serverSignature === null || $serverSignature === '') {
            throw new ServiceException('CreateSessionResponse is missing the server signature required on a secure channel');
        }

        $clientCertDer = $secureChannel->getClientCertDer();
        $clientNonce = $this->lastClientNonce;
        if ($clientCertDer === null || $clientNonce === null) {
            throw new ServiceException('Cannot verify the CreateSessionResponse server signature: client certificate or nonce unavailable');
        }

        $policy = $secureChannel->getPolicy();
        $messageSecurity = $secureChannel->getMessageSecurity();
        $dataToVerify = $clientCertDer . $clientNonce;

        if ($policy->isEcc()) {
            $coordinateSize = (int) ($policy->getEphemeralKeyLength() / 2);
            $serverSignature = $messageSecurity->ecdsaRawToDer($serverSignature, $coordinateSize);
        }

        $serverLeafCert = $this->extractLeafCertificate($serverCertDer);
        $ok = $messageSecurity->asymmetricVerify($dataToVerify, $serverSignature, $serverLeafCert, $policy);
        if (! $ok) {
            throw new ServiceException('CreateSessionResponse server signature verification failed');
        }
    }

    /**
     * @param BinaryEncoder $encoder
     * @param ?string $createSessionNonce
     */
    private function writeClientSignature(BinaryEncoder $encoder, ?string $createSessionNonce = null): void
    {
        $secureChannel = $this->requireSecureChannel();
        $serverCertDer = $secureChannel->getServerCertDer();
        $serverNonce = $createSessionNonce ?? $secureChannel->getServerNonce();
        $clientPrivateKey = $secureChannel->getClientPrivateKey();
        $policy = $secureChannel->getPolicy();

        if ($serverCertDer === null || $serverNonce === null || $clientPrivateKey === null) {
            $encoder->writeByteString(null);
            $encoder->writeString(null);

            return;
        }

        $serverLeafCert = $this->extractLeafCertificate($serverCertDer);
        $dataToSign = $serverLeafCert . $serverNonce;
        $signature = $secureChannel->getMessageSecurity()->asymmetricSign(
            $dataToSign,
            $clientPrivateKey,
            $policy,
        );

        if ($policy->isEcc()) {
            $coordinateSize = $policy->getEphemeralKeyLength() / 2;
            $signature = $secureChannel->getMessageSecurity()->ecdsaDerToRaw($signature, $coordinateSize);
        }

        $encoder->writeString($policy->getAsymmetricSignatureUri());
        $encoder->writeByteString($signature);
    }

    /**
     * @param BinaryEncoder $encoder
     * @param ?string $username
     * @param ?string $password
     * @param ?string $userCertDer
     * @param ?string $serverNonce
     */
    private function writeIdentityToken(
        BinaryEncoder $encoder,
        ?string $username,
        #[SensitiveParameter]
        ?string $password,
        ?string $userCertDer,
        ?string $serverNonce,
    ): void {
        if ($username !== null && $password !== null) {
            $this->writeUsernameIdentityToken($encoder, $username, $password, $serverNonce);
        } elseif ($userCertDer !== null) {
            $this->writeX509IdentityToken($encoder, $userCertDer);
        } else {
            $this->writeAnonymousIdentityToken($encoder);
        }
    }

    /**
     * @param BinaryEncoder $encoder
     */
    private function writeAnonymousIdentityToken(BinaryEncoder $encoder): void
    {
        $encoder->writeNodeId(NodeId::numeric(0, ServiceTypeId::ANONYMOUS_IDENTITY_TOKEN));
        $encoder->writeByte(0x01);

        $tokenBody = new BinaryEncoder();
        $tokenBody->writeString($this->anonymousPolicyId);
        $tokenBodyBytes = $tokenBody->getBuffer();
        $encoder->writeInt32(strlen($tokenBodyBytes));
        $encoder->writeRawBytes($tokenBodyBytes);
    }

    /**
     * @param BinaryEncoder $encoder
     * @param string $username
     * @param string $password
     * @param ?string $serverNonce
     */
    private function writeUsernameIdentityToken(
        BinaryEncoder $encoder,
        string $username,
        #[SensitiveParameter]
        string $password,
        ?string $serverNonce,
    ): void {
        $encoder->writeNodeId(NodeId::numeric(0, ServiceTypeId::USERNAME_IDENTITY_TOKEN));
        $encoder->writeByte(0x01);

        $tokenBody = new BinaryEncoder();
        $tokenBody->writeString($this->usernamePolicyId);
        $tokenBody->writeString($username);

        $effectivePolicy = $this->resolveUserTokenEncryptionPolicy();
        $serverCertDer = $this->resolveUserTokenServerCertDer();
        $messageSecurity = $this->resolveUserTokenMessageSecurity();

        if ($effectivePolicy !== SecurityPolicy::None) {
            if ($serverNonce === null || $serverCertDer === null || $messageSecurity === null) {
                throw new SecurityException(
                    "The password must be encrypted with {$effectivePolicy->name}, but the server did not provide its certificate or nonce",
                );
            }

            $passwordBytes = $password;
            $nonceBytes = $serverNonce;

            if ($effectivePolicy->isEcc()) {
                $encryptedSecret = $this->buildEccEncryptedSecret($passwordBytes, $nonceBytes, $effectivePolicy);
                $tokenBody->writeByteString($encryptedSecret);
                $tokenBody->writeString(null);
            } else {
                $plaintext = pack('V', strlen($passwordBytes) + strlen($nonceBytes))
                    . $passwordBytes
                    . $nonceBytes;
                $encrypted = $messageSecurity->asymmetricEncrypt($plaintext, $serverCertDer, $effectivePolicy);

                $tokenBody->writeByteString($encrypted);
                $tokenBody->writeString($effectivePolicy->getAsymmetricEncryptionUri());
            }
        } else {
            $tokenBody->writeByteString($password);
            $tokenBody->writeString(null);
        }

        $tokenBodyBytes = $tokenBody->getBuffer();
        $encoder->writeInt32(strlen($tokenBodyBytes));
        $encoder->writeRawBytes($tokenBodyBytes);
    }

    /**
     * @param string $password Raw UTF-8 password bytes.
     * @param string $receiverNonce Server session nonce (contains server ephemeral public key).
     * @param SecurityPolicy $policy
     * @return string Complete EccEncryptedSecret blob for the Password ByteString field.
     */
    private function buildEccEncryptedSecret(#[SensitiveParameter] string $password, string $receiverNonce, SecurityPolicy $policy): string
    {
        $secureChannel = $this->requireSecureChannel();
        $ms = $secureChannel->getMessageSecurity();
        $clientPrivateKey = $secureChannel->getClientPrivateKey();
        if ($clientPrivateKey === null) {
            throw new SecurityException('Client private key required to sign the ECC encrypted secret');
        }
        $clientCertDer = $secureChannel->getClientCertDer();
        $curveName = $policy->getEcdhCurveName();
        $algorithm = $policy->getKeyDerivationAlgorithm();
        if ($algorithm === '') {
            throw new SecurityException("Security policy {$policy->name} has no key derivation algorithm");
        }
        $coordinateSize = $policy->getEphemeralKeyLength() / 2;
        $signatureSize = $coordinateSize * 2;

        $ephemeral = $ms->generateEphemeralKeyPair($curveName);
        $senderNonce = substr($ephemeral['publicKeyBytes'], 1);

        $eccReceiverNonce = $this->currentEccServerEphemeralKey ?? $receiverNonce;
        $ephemeralKeyLen = $policy->getEphemeralKeyLength();
        $receiverEphemeralRawKey = substr($eccReceiverNonce, 0, $ephemeralKeyLen);
        $receiverEphemeralPub = $ms->loadEcPublicKeyFromBytes("\x04" . $receiverEphemeralRawKey, $curveName);

        $sharedSecret = $ms->computeEcdhSharedSecret($ephemeral['privateKey'], $receiverEphemeralPub);

        $encKeyLen = $policy->getDerivedKeyLength();
        $blockSize = $policy->getSymmetricBlockSize();
        $salt = pack('v', $encKeyLen + $blockSize) . 'opcua-secret' . $senderNonce . $eccReceiverNonce;
        $keyData = hash_hkdf($algorithm, $sharedSecret, $encKeyLen + $blockSize, $salt, $salt);
        $encKey = substr($keyData, 0, $encKeyLen);
        $iv = substr($keyData, $encKeyLen, $blockSize);

        $secretEncoder = new BinaryEncoder();
        $secretEncoder->writeByteString($receiverNonce);
        $secretEncoder->writeByteString($password);
        $pos = strlen($secretEncoder->getBuffer());
        $paddingSize = $blockSize - (($pos + 2) % $blockSize);
        $paddingSize %= $blockSize;
        if (strlen($password) + $paddingSize < $blockSize) {
            $paddingSize += $blockSize;
        }
        for ($i = 0; $i < $paddingSize; $i++) {
            $secretEncoder->writeByte($paddingSize & 0xFF);
        }
        $secretEncoder->writeUInt16($paddingSize);
        $dataToEncrypt = $secretEncoder->getBuffer();

        $cipher = $policy->getSymmetricEncryptionAlgorithm();
        $encryptedData = openssl_encrypt($dataToEncrypt, $cipher, $encKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
        if ($encryptedData === false) {
            throw new SecurityException('Failed to encrypt ECC user token secret');
        }

        $headerLen = strlen($senderNonce) + strlen($eccReceiverNonce) + 8;

        $body = new BinaryEncoder();
        $body->writeString($policy->value);
        $body->writeByteString($clientCertDer);
        $body->writeDateTime(new \DateTimeImmutable());
        $body->writeUInt16($headerLen);
        $body->writeByteString($senderNonce);
        $body->writeByteString($eccReceiverNonce);
        $body->writeRawBytes($encryptedData);
        $body->writeRawBytes(str_repeat("\x00", $signatureSize));
        $bodyBytes = $body->getBuffer();

        $ext = new BinaryEncoder();
        $ext->writeNodeId(NodeId::numeric(0, 17546));
        $ext->writeByte(0x01);
        $ext->writeInt32(strlen($bodyBytes));
        $ext->writeRawBytes($bodyBytes);
        $fullBlob = $ext->getBuffer();

        $dataToSign = substr($fullBlob, 0, strlen($fullBlob) - $signatureSize);
        $derSig = $ms->asymmetricSign($dataToSign, $clientPrivateKey, $policy);
        $rawSig = $ms->ecdsaDerToRaw($derSig, $coordinateSize);

        return $dataToSign . $rawSig;
    }

    /**
     * @param BinaryEncoder $encoder
     * @param string $userCertDer
     */
    private function writeX509IdentityToken(BinaryEncoder $encoder, string $userCertDer): void
    {
        $encoder->writeNodeId(NodeId::numeric(0, ServiceTypeId::X509_IDENTITY_TOKEN));
        $encoder->writeByte(0x01);

        $tokenBody = new BinaryEncoder();
        $tokenBody->writeString($this->certificatePolicyId);
        $tokenBody->writeByteString($userCertDer);

        $tokenBodyBytes = $tokenBody->getBuffer();
        $encoder->writeInt32(strlen($tokenBodyBytes));
        $encoder->writeRawBytes($tokenBodyBytes);
    }

    /**
     * @param BinaryEncoder $encoder
     * @param OpenSSLAsymmetricKey $userPrivateKey
     * @param string $serverNonce
     */
    private function writeUserTokenSignature(
        BinaryEncoder $encoder,
        OpenSSLAsymmetricKey $userPrivateKey,
        string $serverNonce,
    ): void {
        $policy = $this->secureChannel?->getPolicy() ?? SecurityPolicy::None;
        $serverCertDer = $this->secureChannel?->getServerCertDer();

        if ($serverCertDer === null || $policy === SecurityPolicy::None) {
            $encoder->writeString(null);
            $encoder->writeByteString(null);

            return;
        }

        $serverLeafCert = $this->extractLeafCertificate($serverCertDer);
        $dataToSign = $serverLeafCert . $serverNonce;
        $messageSecurity = $this->secureChannel->getMessageSecurity();
        $signature = $messageSecurity->asymmetricSign($dataToSign, $userPrivateKey, $policy);

        if ($policy->isEcc()) {
            $signature = $messageSecurity->ecdsaDerToRaw($signature, intdiv($policy->getEphemeralKeyLength(), 2));
        }

        $encoder->writeString($policy->getAsymmetricSignatureUri());
        $encoder->writeByteString($signature);
    }

    /**
     * @param BinaryEncoder $body
     * @param string $endpointUrl
     * @param float $requestedSessionTimeout
     */
    private function writeCreateSessionBody(BinaryEncoder $body, string $endpointUrl, float $requestedSessionTimeout): void
    {
        $body->writeString('urn:opcua-client:client');
        $body->writeString(null);
        $body->writeLocalizedText(new LocalizedText(null, 'opcua-client'));
        $body->writeUInt32(1);
        $body->writeString(null);
        $body->writeString(null);
        $body->writeInt32(0);

        $body->writeString(null);
        $body->writeString($endpointUrl);

        $body->writeString('opcua-client-session');

        $nonce = random_bytes(32);
        $this->lastClientNonce = $nonce;
        $body->writeByteString($nonce);

        $body->writeByteString(null);

        $body->writeDouble($requestedSessionTimeout);
        $body->writeUInt32(0);
    }

    /**
     * @param BinaryDecoder $decoder
     */
    private function skipEndpointDescription(BinaryDecoder $decoder): void
    {
        $decoder->readString();
        $decoder->readString();
        $decoder->readString();
        $decoder->readLocalizedText();
        $decoder->readUInt32();
        $decoder->readString();
        $decoder->readString();
        $discoveryUrlCount = $decoder->readInt32();
        for ($i = 0; $i < $discoveryUrlCount; $i++) {
            $decoder->readString();
        }
        $decoder->readByteString();
        $decoder->readUInt32();
        $decoder->readString();
        $tokenCount = $decoder->readInt32();
        for ($i = 0; $i < $tokenCount; $i++) {
            $decoder->readString();
            $decoder->readUInt32();
            $decoder->readString();
            $decoder->readString();
            $decoder->readString();
        }
        $decoder->readString();
        $decoder->readByte();
    }

    /**
     * @param BinaryDecoder $decoder
     */
    private function skipSignedSoftwareCertificate(BinaryDecoder $decoder): void
    {
        $decoder->readByteString();
        $decoder->readByteString();
    }

    /**
     * @param string $chainDer
     */
    private function extractLeafCertificate(string $chainDer): string
    {
        if (strlen($chainDer) < 4 || ord($chainDer[0]) !== 0x30) {
            return $chainDer;
        }

        $pos = 1;
        $lenByte = ord($chainDer[$pos]);
        $pos++;

        if ($lenByte & 0x80) {
            $numLenBytes = $lenByte & 0x7F;
            $length = 0;
            for ($i = 0; $i < $numLenBytes; $i++) {
                $length = ($length << 8) | ord($chainDer[$pos]);
                $pos++;
            }
        } else {
            $length = $lenByte;
        }

        return substr($chainDer, 0, $pos + $length);
    }

    /**
     * Resolve the policy that encrypts the password.
     *
     * The token policy comes from discovery, which is not authenticated: it must not be able to make the
     * client send a readable password when encryption was requested.
     *
     * @return SecurityPolicy
     * @throws SecurityException If the password would be readable on the network against the configured security.
     */
    private function resolveUserTokenEncryptionPolicy(): SecurityPolicy
    {
        $channelPolicy = $this->secureChannel !== null && $this->secureChannel->isSecurityActive()
            ? $this->secureChannel->getPolicy()
            : SecurityPolicy::None;

        if ($this->usernameTokenSecurityPolicyUri === null
            || $this->usernameTokenSecurityPolicyUri === ''
        ) {
            return $channelPolicy;
        }

        $tokenPolicy = SecurityPolicy::tryFrom($this->usernameTokenSecurityPolicyUri) ?? $channelPolicy;

        if ($tokenPolicy !== SecurityPolicy::None) {
            return $tokenPolicy;
        }

        if ($this->usernameTokenSecurityPolicyUri !== SecurityPolicy::None->value) {
            throw new SecurityException(
                "Refusing to send the password in clear text: unsupported user token policy {$this->usernameTokenSecurityPolicyUri}",
            );
        }

        if ($channelPolicy !== SecurityPolicy::None && $this->secureChannel?->getMode() !== SecurityMode::SignAndEncrypt) {
            throw new SecurityException(
                'Refusing to send the password in clear text: the server asks for an unencrypted password on a channel that is only signed',
            );
        }

        return SecurityPolicy::None;
    }

    /**
     * @return string|null
     */
    private function resolveUserTokenServerCertDer(): ?string
    {
        return $this->secureChannel?->getServerCertDer() ?? $this->userTokenServerCertDer;
    }

    /**
     * @return MessageSecurity|null
     */
    private function resolveUserTokenMessageSecurity(): ?MessageSecurity
    {
        return $this->secureChannel?->getMessageSecurity() ?? $this->userTokenMessageSecurity;
    }
}
