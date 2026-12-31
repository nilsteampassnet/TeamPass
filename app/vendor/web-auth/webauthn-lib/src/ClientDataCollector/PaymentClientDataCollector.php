<?php

declare(strict_types=1);

namespace Webauthn\ClientDataCollector;

use function array_filter;
use const ARRAY_FILTER_USE_BOTH;
use function in_array;
use function is_array;
use Webauthn\AuthenticatorResponse;
use Webauthn\CollectedClientData;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\SecurePaymentConfirmation\SpcPaymentClientDataCollector;
use Webauthn\SecurePaymentConfirmation\SpcPaymentInput;

/**
 * Verifies the `clientDataJSON` of an SPC assertion checked by the ordinary assertion validator, against the
 * transaction of the `payment` extension input of the request options (W3C Secure Payment Confirmation §9.1).
 *
 * The comparison is the one of SpcVerifier: the input is read as an SpcPaymentInput and the signed `payment` member is
 * handed to SpcPaymentClientDataCollector, which compares the RP ID, the top origin, the payee, the total, the whole
 * instrument and the logos. A payee the input does not carry must not be signed. `PaymentExtension::authenticate()`
 * leaves an omitted payee name or origin empty: an empty one is no payee. An input that describes no transaction,
 * such as the registration input of `PaymentExtension::register()`, is refused.
 *
 * SpcVerifier also binds the ceremony to the origins, the deadline and the credential the payment was issued for; an
 * application that needs these guarantees uses it instead of the ordinary validator.
 */
final readonly class PaymentClientDataCollector implements ClientDataCollector
{
    public const CLIENT_DATA_TYPE = 'payment.get';

    public function supportedTypes(): array
    {
        return [self::CLIENT_DATA_TYPE];
    }

    public function verifyCollectedClientData(
        CollectedClientData $collectedClientData,
        PublicKeyCredentialOptions $publicKeyCredentialOptions,
        AuthenticatorResponse $authenticatorResponse,
        string $host
    ): void {
        $publicKeyCredentialOptions instanceof PublicKeyCredentialRequestOptions
            || throw AuthenticatorResponseVerificationException::create(
                'The "payment.get" client data type can only appear in an assertion ceremony.',
            );
        $publicKeyCredentialOptions->extensions->has('payment')
            || throw AuthenticatorResponseVerificationException::create(
                'The request options must include a "payment" extension to validate an SPC assertion.',
            );
        $input = $publicKeyCredentialOptions->extensions->get('payment')
            ->value;
        is_array($input) || throw AuthenticatorResponseVerificationException::create(
            'Invalid "payment" extension input format.'
        );

        (new SpcPaymentClientDataCollector(self::transaction($input)))->verifyCollectedClientData(
            $collectedClientData,
            $publicKeyCredentialOptions,
            $authenticatorResponse,
            $host,
        );
    }

    /**
     * @param array<array-key, mixed> $input
     */
    private static function transaction(array $input): SpcPaymentInput
    {
        $withoutEmptyPayee = array_filter(
            $input,
            static fn (mixed $value, int|string $key): bool => $value !== ''
                || ! in_array($key, ['payeeName', 'payeeOrigin'], true),
            ARRAY_FILTER_USE_BOTH,
        );

        try {
            return SpcPaymentInput::fromArray($withoutEmptyPayee);
        } catch (InvalidDataException $exception) {
            throw AuthenticatorResponseVerificationException::create(
                'The "payment" extension input of the request options describes no transaction.',
                $exception,
            );
        }
    }
}
