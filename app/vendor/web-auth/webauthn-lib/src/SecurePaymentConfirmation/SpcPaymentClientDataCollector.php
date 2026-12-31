<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use function array_key_exists;
use function is_array;
use Webauthn\AuthenticatorResponse;
use Webauthn\ClientDataCollector\ClientDataCollector;
use Webauthn\CollectedClientData;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Compares already parsed signed fields before applying any output defaults.
 *
 * @internal
 */
final readonly class SpcPaymentClientDataCollector implements ClientDataCollector
{
    public const TYPE = 'payment.get';

    public function __construct(
        private SpcPaymentInput $expected
    ) {
    }

    public function supportedTypes(): array
    {
        return [self::TYPE];
    }

    public function verifyCollectedClientData(
        CollectedClientData $collectedClientData,
        PublicKeyCredentialOptions $publicKeyCredentialOptions,
        AuthenticatorResponse $authenticatorResponse,
        string $host,
    ): void {
        ($publicKeyCredentialOptions instanceof PublicKeyCredentialRequestOptions
            && $collectedClientData->type === self::TYPE
            && $collectedClientData->has('payment'))
            || throw AuthenticatorResponseVerificationException::create('Expected signed SPC payment data.');

        $payment = $collectedClientData->get('payment');
        (is_array($payment)
            && ($payment['rpId'] ?? null) === $this->expected->rpId
            && (! array_key_exists('rp', $payment) || $payment['rp'] === $this->expected->rpId)
            && ($payment['topOrigin'] ?? null) === $this->expected->topOrigin)
            || throw AuthenticatorResponseVerificationException::create('The SPC payment scope does not match.');

        self::matchOptional($payment, 'payeeName', $this->expected->payeeName);
        self::matchOptional($payment, 'payeeOrigin', $this->expected->payeeOrigin);

        $total = $payment['total'] ?? null;
        (is_array($total)
            && ($total['currency'] ?? null) === $this->expected->total['currency']
            && ($total['value'] ?? null) === $this->expected->total['value'])
            || throw AuthenticatorResponseVerificationException::create('The SPC payment total does not match.');

        $this->verifyInstrument($payment['instrument'] ?? null);
        $this->verifyLogos(array_key_exists('paymentEntitiesLogos', $payment) ? $payment['paymentEntitiesLogos'] : []);
    }

    /**
     * @param array<array-key, mixed> $signed
     */
    private static function matchOptional(array $signed, string $field, ?string $expected): void
    {
        $matches = $expected === null
            ? ! array_key_exists($field, $signed)
            : ($signed[$field] ?? null) === $expected;
        $matches || throw AuthenticatorResponseVerificationException::create('The SPC ' . $field . ' does not match.');
    }

    private function verifyInstrument(mixed $instrument): void
    {
        $expected = $this->expected->instrument;
        (is_array($instrument) && ($instrument['displayName'] ?? null) === $expected['displayName'])
            || throw AuthenticatorResponseVerificationException::create('The SPC instrument name does not match.');

        self::matchOptional($instrument, 'details', $expected['details'] ?? null);
        (! array_key_exists('iconMustBeShown', $instrument)
            || $instrument['iconMustBeShown'] === $expected['iconMustBeShown'])
            || throw AuthenticatorResponseVerificationException::create('The SPC icon policy does not match.');

        $icon = $instrument['icon'] ?? null;
        ($icon === $expected['icon'] || ($icon === '' && ! $expected['iconMustBeShown']))
            || throw AuthenticatorResponseVerificationException::create('The SPC instrument icon does not match.');
    }

    private function verifyLogos(mixed $logos): void
    {
        (is_array($logos) && array_is_list($logos))
            || throw AuthenticatorResponseVerificationException::create('Expected a list of signed SPC payment logos.');
        $expected = $this->expected->paymentEntitiesLogos ?? [];
        foreach ($logos as $index => $logo) {
            $url = is_array($logo) ? ($logo['url'] ?? null) : null;
            (is_array($logo) && isset($expected[$index])
                && ($logo['label'] ?? null) === $expected[$index]['label']
                && ($url === '' || $url === $expected[$index]['url']))
                || throw AuthenticatorResponseVerificationException::create('The SPC payment logos do not match.');
        }
    }
}
