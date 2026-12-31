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
 * @see https://www.w3.org/TR/webauthn/#authenticatorattestationresponse
 */
class AuthenticatorAttestationResponse extends AuthenticatorResponse
{
    /**
     * @param string[] $transports
     */
    public function __construct(
        CollectedClientData $clientDataJSON,
        public readonly AttestationObject $attestationObject,
        public readonly array $transports = [],
        null|AuthenticationExtensions $clientExtensionResults = null,
    ) {
        parent::__construct($clientDataJSON, $clientExtensionResults);
    }

    /**
     * The method also takes a fourth argument, the client extension results of the registration
     * ("null|AuthenticationExtensions $clientExtensionResults = null"). It is read with func_get_arg() so that a class
     * extending this one keeps overriding create() with the signature of 5.3.
     *
     * BC NOTE: in 6.0.0, the method declares "null|AuthenticationExtensions $clientExtensionResults = null" as its
     * fourth parameter, and a class overriding create() declares it too.
     *
     * @param string[] $transports
     */
    public static function create(
        CollectedClientData $clientDataJSON,
        AttestationObject $attestationObject,
        array $transports = [],
    ): self {
        $clientExtensionResults = func_num_args() > 3 ? func_get_arg(3) : null;
        $clientExtensionResults === null || $clientExtensionResults instanceof AuthenticationExtensions || throw new TypeError(
            sprintf(
                '%s(): Argument #4 ($clientExtensionResults) must be of type ?%s, %s given',
                __METHOD__,
                AuthenticationExtensions::class,
                get_debug_type($clientExtensionResults)
            )
        );

        return new self($clientDataJSON, $attestationObject, $transports, $clientExtensionResults);
    }
}
