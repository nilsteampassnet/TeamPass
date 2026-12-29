<?php

declare(strict_types=1);

namespace Webauthn;

use function func_get_arg;
use function func_num_args;
use function get_debug_type;
use function is_string;
use function sprintf;
use Symfony\Component\Uid\Uuid;
use TypeError;
use Webauthn\TrustPath\TrustPath;

/**
 * Credential Record represents a stored credential on the server side.
 * It contains all the necessary data for validating authentication assertions.
 *
 * The OPTIONAL rpId member holds the Relying Party identifier the credential was scoped to during the registration
 * ceremony. It is populated from the creation options and is mainly useful to Relying Parties relying on Related
 * Origin Requests. It is null for records created before version 5.4.
 *
 * @see https://www.w3.org/TR/webauthn-3/#credential-record
 */
class CredentialRecord
{
    /**
     * @param string[] $transports
     * @param array<string, mixed>|null $otherUI
     */
    public function __construct(
        public string $publicKeyCredentialId,
        public string $type,
        public array $transports,
        public string $attestationType,
        public TrustPath $trustPath,
        public Uuid $aaguid,
        public string $credentialPublicKey,
        public string $userHandle,
        public int $counter,
        public ?array $otherUI = null,
        public ?bool $backupEligible = null,
        public ?bool $backupStatus = null,
        public ?bool $uvInitialized = null,
        public ?string $rpId = null,
    ) {
    }

    /**
     * The method also takes a fourteenth argument, the identifier of the Relying Party the credential is scoped to
     * ("?string $rpId = null"). It is read with func_get_arg() so that a class extending this one, such as a Doctrine
     * entity, keeps overriding create() with the signature of 5.3.
     *
     * BC NOTE: in 6.0.0, the method declares "?string $rpId = null" as its fourteenth parameter, and a class overriding
     * create() declares it too.
     *
     * @param string[] $transports
     * @param array<string, mixed>|null $otherUI
     */
    public static function create(
        string $publicKeyCredentialId,
        string $type,
        array $transports,
        string $attestationType,
        TrustPath $trustPath,
        Uuid $aaguid,
        string $credentialPublicKey,
        string $userHandle,
        int $counter,
        ?array $otherUI = null,
        ?bool $backupEligible = null,
        ?bool $backupStatus = null,
        ?bool $uvInitialized = null,
    ): self {
        $rpId = func_num_args() > 13 ? func_get_arg(13) : null;
        $rpId === null || is_string($rpId) || throw new TypeError(
            sprintf('%s(): Argument #14 ($rpId) must be of type ?string, %s given', __METHOD__, get_debug_type($rpId))
        );

        return new self(
            $publicKeyCredentialId,
            $type,
            $transports,
            $attestationType,
            $trustPath,
            $aaguid,
            $credentialPublicKey,
            $userHandle,
            $counter,
            $otherUI,
            $backupEligible,
            $backupStatus,
            $uvInitialized,
            $rpId
        );
    }

    public function getPublicKeyCredentialDescriptor(): PublicKeyCredentialDescriptor
    {
        return PublicKeyCredentialDescriptor::create($this->type, $this->publicKeyCredentialId, $this->transports);
    }

    public function getAttestedCredentialData(): AttestedCredentialData
    {
        return AttestedCredentialData::create($this->aaguid, $this->publicKeyCredentialId, $this->credentialPublicKey);
    }
}
