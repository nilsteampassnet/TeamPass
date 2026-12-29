<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use Webauthn\CredentialRecord;

final readonly class SpcResult
{
    /**
     * On registration, registrationPaymentPresent describes the client data shape. registrationPaymentVerified
     * records that the successful ceremony bound a present payment dictionary to a verified attestation
     * (including accepted self attestation) or browser-bound signature. It conveys evidence of that binding.
     * Browser provenance, hardware trust and enrollment authorization require separate RP policy.
     * Both fields are null for a verified payment assertion.
     */
    public function __construct(
        public CredentialRecord $credentialRecord,
        public ?bool $registrationPaymentPresent = null,
        public ?bool $registrationPaymentVerified = null,
    ) {
    }
}
