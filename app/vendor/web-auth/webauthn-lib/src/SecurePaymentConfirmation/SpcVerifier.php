<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use function array_key_exists;
use function is_array;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use function strlen;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CollectedClientData;
use Webauthn\CredentialRecord;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\Exception\CounterException;
use Webauthn\MetadataService\CanLogData;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialRequestOptions;

final class SpcVerifier implements CanLogData
{
    private LoggerInterface $logger;

    /**
     * @internal Use CeremonyStepManagerFactory::spcVerifier() with the relying party's WebAuthn configuration.
     */
    public function __construct(
        private readonly CeremonyStepManagerFactory $factory,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ClockInterface $clock,
    ) {
        $this->logger = new NullLogger();
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    /**
     * Validate one claimed, server-issued registration. The application controls enrollment, credential uniqueness,
     * account inventory and challenge consumption. Only a confirmed result may establish SPC eligibility.
     */
    public function register(
        SpcCredential $credential,
        PublicKeyCredentialCreationOptions $options,
        string $host,
        SpcContext $context,
    ): SpcResult {
        try {
            SpcOptionsValidator::checkDeadline($context, $this->clock);
            SpcOptionsValidator::checkCommonOptions($options);
            $parsed = $credential->checkedCredential();
            $response = $parsed->response;
            ($response instanceof AuthenticatorAttestationResponse && $response->clientDataJSON->type === 'webauthn.create')
                || throw AuthenticatorResponseVerificationException::create('Expected an SPC registration response.');
            self::checkContext($response->clientDataJSON, $context);
            $rpId = SpcOptionsValidator::checkRegistrationOptions($options, $host, $context);

            $id = $response->attestationObject->authData->attestedCredentialData?->credentialId;
            ($id !== null && $id !== '' && strlen($id) <= 1023 && hash_equals($id, $parsed->rawId))
                || throw AuthenticatorResponseVerificationException::create('Invalid SPC registration credential ID.');

            $paymentPresent = $response->clientDataJSON->has('payment');
            $payment = $paymentPresent ? $response->clientDataJSON->get('payment') : null;
            $hasBrowserBoundProof = is_array($payment) && array_key_exists('browserBoundPublicKey', $payment);
            $attestationBindsClientData = false;
            $ceremony = $this->factory->spcCeremony(
                $options,
                onClientDataBindingVerified: static function () use (&$attestationBindsClientData): void {
                    $attestationBindsClientData = true;
                },
            );
            $validator = AuthenticatorAttestationResponseValidator::create($ceremony);
            $validator->setEventDispatcher($this->eventDispatcher);
            $record = $validator->check($response, $options, $host);
            $record->rpId = $rpId;
        } catch (Throwable $exception) {
            $this->logger->notice('SPC registration rejected.', [
                'phase' => 'registration',
                'outcome' => 'rejected',
            ]);
            throw AuthenticatorResponseVerificationException::create('SPC registration verification failed.', $exception);
        }

        $paymentVerified = $paymentPresent && ($attestationBindsClientData || $hasBrowserBoundProof);
        $this->logger->info($paymentVerified ? 'SPC registration verified.' : 'SPC registration eligibility unconfirmed.', [
            'phase' => 'registration',
            'outcome' => $paymentVerified ? 'verified' : 'unconfirmed',
        ]);

        return new SpcResult($record, $paymentPresent, $paymentVerified);
    }

    /**
     * Validate one claimed payment. Supply only the pending transaction's eligible credentials and recheck
     * account, caller and instrument authorization before calling. The caller owns challenge consumption.
     */
    public function verifyPayment(
        CredentialRecord $record,
        SpcCredential $credential,
        PublicKeyCredentialRequestOptions $options,
        string $host,
        ?string $userHandle,
        SpcContext $context,
    ): SpcResult {
        try {
            SpcOptionsValidator::checkDeadline($context, $this->clock);
            SpcOptionsValidator::checkCommonOptions($options);
            $parsed = $credential->checkedCredential();
            $response = $parsed->response;
            ($response instanceof AuthenticatorAssertionResponse
                && $response->clientDataJSON->type === SpcPaymentClientDataCollector::TYPE)
                || throw AuthenticatorResponseVerificationException::create('Expected an SPC payment assertion.');
            self::checkContext($response->clientDataJSON, $context);

            $terms = SpcOptionsValidator::paymentTerms($options, $context);
            ($record->type === PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
                && ($record->rpId === null || $record->rpId === $terms->rpId)
                && hash_equals($record->publicKeyCredentialId, $parsed->rawId)
                && $record->userHandle !== ''
                && $userHandle !== ''
                && $response->userHandle !== '')
                || throw AuthenticatorResponseVerificationException::create('Invalid SPC payment credential or account.');

            $validator = AuthenticatorAssertionResponseValidator::create(
                $this->factory->spcCeremony($options, new SpcPaymentClientDataCollector($terms))
            );
            $validator->setEventDispatcher($this->eventDispatcher);
            $record = $validator->check($record, $response, $options, $host, $userHandle);
        } catch (CounterException $exception) {
            $this->logger->notice('SPC payment rejected.', [
                'phase' => 'payment',
                'outcome' => 'rejected',
            ]);
            throw $exception;
        } catch (Throwable $exception) {
            $this->logger->notice('SPC payment rejected.', [
                'phase' => 'payment',
                'outcome' => 'rejected',
            ]);
            throw AuthenticatorResponseVerificationException::create('SPC payment verification failed.', $exception);
        }

        $this->logger->info('SPC payment verified.', [
            'phase' => 'payment',
            'outcome' => 'verified',
        ]);

        return new SpcResult($record);
    }

    private static function checkContext(CollectedClientData $data, SpcContext $context): void
    {
        ($data->origin === $context->origin && $data->crossOrigin === $context->crossOrigin)
            || throw AuthenticatorResponseVerificationException::create('The SPC caller or framing does not match.');
        $topOriginMatches = $context->crossOrigin
            ? $data->topOrigin === $context->topOrigin
            : ! $data->has('topOrigin');
        $topOriginMatches || throw AuthenticatorResponseVerificationException::create('The SPC top origin does not match.');
    }
}
