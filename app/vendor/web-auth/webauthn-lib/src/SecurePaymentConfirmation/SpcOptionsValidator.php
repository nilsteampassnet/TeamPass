<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use function array_key_exists;
use function count;
use function in_array;
use function is_array;
use const PHP_URL_HOST;
use Psr\Clock\ClockInterface;
use function strlen;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Validates issued SPC options consistently before Symfony stores them and when the library verifies a response.
 *
 * @internal
 */
final class SpcOptionsValidator
{
    public static function checkDeadline(SpcContext $context, ClockInterface $clock): void
    {
        $clock->now()->getTimestamp() < $context->expiresAt
            || throw AuthenticatorResponseVerificationException::create('The issued SPC ceremony has expired.');
    }

    public static function checkCommonOptions(PublicKeyCredentialOptions $options): void
    {
        strlen($options->challenge) >= 16
            || throw AuthenticatorResponseVerificationException::create('The SPC challenge is missing or too short.');
        ($options->timeout === null || ($options->timeout >= 1 && $options->timeout <= 3600000))
            || throw AuthenticatorResponseVerificationException::create('The issued SPC timeout is invalid.');
        (! $options->extensions->has('appid') && ! $options->extensions->has('appidExclude'))
            || throw AuthenticatorResponseVerificationException::create('SPC does not use AppID extensions.');
    }

    public static function checkRegistrationOptions(
        PublicKeyCredentialCreationOptions $options,
        string $host,
        SpcContext $context,
    ): string {
        $payment = self::paymentExtension($options);
        array_diff(array_keys($payment), ['isPayment', 'browserBoundPubKeyCredParams']) === []
            || throw AuthenticatorResponseVerificationException::create('Invalid SPC registration payment input.');
        if (array_key_exists('browserBoundPubKeyCredParams', $payment)) {
            SpcInputValidation::algorithmParameters($payment['browserBoundPubKeyCredParams']);
        }
        $selection = $options->authenticatorSelection;
        ($selection instanceof AuthenticatorSelectionCriteria
            && $selection->authenticatorAttachment === AuthenticatorSelectionCriteria::AUTHENTICATOR_ATTACHMENT_PLATFORM
            && $selection->userVerification === AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED
            && in_array($selection->residentKey, ['required', 'preferred'], true))
            || throw AuthenticatorResponseVerificationException::create('Invalid SPC registration authenticator selection.');
        ($options->mediation === null || in_array($options->mediation, PublicKeyCredentialCreationOptions::MEDIATIONS, true))
            || throw AuthenticatorResponseVerificationException::create('Invalid SPC registration mediation.');
        (! $context->crossOrigin || $options->mediation !== PublicKeyCredentialCreationOptions::MEDIATION_CONDITIONAL)
            || throw AuthenticatorResponseVerificationException::create('Conditional SPC registration must be same-origin.');

        $rpId = SpcInputValidation::rpId($options->rp->id ?? $host);
        ($options->rp->id !== null || parse_url($context->origin, PHP_URL_HOST) === $host)
            || throw AuthenticatorResponseVerificationException::create('The implicit registration RP ID does not match.');
        ($options->user->id !== '' && strlen($options->user->id) <= 64
            && $options->user->name !== '' && $options->user->displayName !== '')
            || throw AuthenticatorResponseVerificationException::create('Invalid SPC registration user entity.');

        return $rpId;
    }

    public static function paymentTerms(PublicKeyCredentialRequestOptions $options, SpcContext $context): SpcPaymentInput
    {
        $terms = SpcPaymentInput::fromArray(self::paymentExtension($options));
        ($terms->rpId === $options->rpId && $terms->topOrigin === $context->topOrigin
            && $options->userVerification === PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED)
            || throw AuthenticatorResponseVerificationException::create('The issued SPC scope or UV policy is invalid.');
        ($context->origin === 'https://' . $terms->rpId || count($options->extensions) === 1)
            || throw AuthenticatorResponseVerificationException::create('Third-party SPC requests cannot use extra extensions.');
        $options->allowCredentials !== []
            || throw AuthenticatorResponseVerificationException::create('The issued SPC credential list is empty.');
        foreach ($options->allowCredentials as $descriptor) {
            ($descriptor instanceof PublicKeyCredentialDescriptor
                && $descriptor->type === PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
                && $descriptor->id !== '')
                || throw AuthenticatorResponseVerificationException::create('The issued SPC credential list is invalid.');
        }

        return $terms;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function paymentExtension(PublicKeyCredentialOptions $options): array
    {
        if (! $options->extensions->has('payment')) {
            throw AuthenticatorResponseVerificationException::create('The issued options must enable SPC.');
        }
        $payment = $options->extensions->get('payment')->value;
        (is_array($payment) && ($payment['isPayment'] ?? null) === true)
            || throw InvalidDataException::create(null, 'Invalid issued SPC options.');

        return $payment;
    }
}
