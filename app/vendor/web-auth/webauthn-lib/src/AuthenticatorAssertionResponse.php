<?php

declare(strict_types=1);

namespace Webauthn;

use function func_get_arg;
use function func_num_args;
use function get_debug_type;
use function sprintf;
use TypeError;
use Webauthn\AttestationStatement\AttestationObject;
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;

/**
 * @see https://www.w3.org/TR/webauthn/#authenticatorassertionresponse
 */
class AuthenticatorAssertionResponse extends AuthenticatorResponse
{
    public function __construct(
        CollectedClientData $clientDataJSON,
        public readonly AuthenticatorData $authenticatorData,
        public readonly string $signature,
        public readonly ?string $userHandle,
        public readonly null|AttestationObject $attestationObject = null,
        null|AuthenticationExtensions $clientExtensionResults = null,
    ) {
        parent::__construct($clientDataJSON, $clientExtensionResults);
    }

    /**
     * The method also takes a sixth argument, the client extension results of the assertion
     * ("null|AuthenticationExtensions $clientExtensionResults = null"). It is read with func_get_arg() so that a class
     * extending this one keeps overriding create() with the signature of 5.3.
     *
     * BC NOTE: in 6.0.0, the method declares "null|AuthenticationExtensions $clientExtensionResults = null" as its
     * sixth parameter, and a class overriding create() declares it too.
     */
    public static function create(
        CollectedClientData $clientDataJSON,
        AuthenticatorData $authenticatorData,
        string $signature,
        ?string $userHandle = null,
        null|AttestationObject $attestationObject = null,
    ): self {
        $clientExtensionResults = func_num_args() > 5 ? func_get_arg(5) : null;
        $clientExtensionResults === null || $clientExtensionResults instanceof AuthenticationExtensions || throw new TypeError(
            sprintf(
                '%s(): Argument #6 ($clientExtensionResults) must be of type ?%s, %s given',
                __METHOD__,
                AuthenticationExtensions::class,
                get_debug_type($clientExtensionResults)
            )
        );

        return new self(
            $clientDataJSON,
            $authenticatorData,
            $signature,
            $userHandle,
            $attestationObject,
            $clientExtensionResults
        );
    }
}
