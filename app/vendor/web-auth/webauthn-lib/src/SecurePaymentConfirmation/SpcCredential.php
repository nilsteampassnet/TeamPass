<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatement;
use Webauthn\AuthenticationExtensions\AuthenticationExtension;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorData;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredential;

final readonly class SpcCredential
{
    /**
     * @var array<string, AuthenticationExtension>
     */
    private array $clientExtensions;

    /**
     * @var array<string, AuthenticationExtension>
     */
    private array $authenticatorExtensions;

    private ?AttestationStatement $attestationStatement;

    private function __construct(
        public PublicKeyCredential $credential
    ) {
        $this->clientExtensions = $credential->response->clientExtensionResults->extensions ?? [];
        $this->authenticatorExtensions = $this->authenticatorData()->extensions->extensions ?? [];
        $this->attestationStatement = $this->attestationStatement();
    }

    public static function fromJson(string $json, SerializerInterface $serializer): self
    {
        return new self(SpcCredentialParser::parse($json, $serializer));
    }

    /**
     * The WebAuthn response exposes mutable extension containers and an attestation statement slot.
     *
     * @internal
     */
    public function checkedCredential(): PublicKeyCredential
    {
        ($this->clientExtensions === ($this->credential->response->clientExtensionResults->extensions ?? [])
            && $this->authenticatorExtensions === ($this->authenticatorData()->extensions->extensions ?? [])
            && $this->attestationStatement === $this->attestationStatement())
            || throw InvalidDataException::create(null, 'The parsed SPC credential was modified.');

        return $this->credential;
    }

    private function attestationStatement(): ?AttestationStatement
    {
        $response = $this->credential->response;

        return match (true) {
            $response instanceof AuthenticatorAttestationResponse => $response->attestationObject->attStmt,
            $response instanceof AuthenticatorAssertionResponse => $response->attestationObject?->attStmt,
            default => null,
        };
    }

    private function authenticatorData(): AuthenticatorData
    {
        $response = $this->credential->response;

        return match (true) {
            $response instanceof AuthenticatorAssertionResponse => $response->authenticatorData,
            $response instanceof AuthenticatorAttestationResponse => $response->attestationObject->authData,
            default => throw InvalidDataException::create(null, 'Unexpected SPC authenticator response.'),
        };
    }
}
