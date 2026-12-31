<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use function array_key_exists;
use function is_array;
use function is_bool;
use function is_string;
use function str_starts_with;
use Webauthn\AuthenticationExtensions\AuthenticationExtension;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredentialDescriptor;

/**
 * The transaction terms issued by the relying party. Optional members retain their presence on serialization.
 * Supply international host names in ASCII IDNA form. Image paths and parameters can contain UTF-8.
 *
 * @phpstan-type Total array{currency: string, value: string}
 * @phpstan-type Instrument array{displayName: string, icon: string, iconMustBeShown: bool, details?: string}
 * @phpstan-type Logos list<array{url: string, label: string}>
 * @phpstan-type Algorithms list<array{type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, alg: int}>
 */
final readonly class SpcPaymentInput
{
    /**
     * @param Total $total
     * @param Instrument $instrument
     * @param Logos|null $paymentEntitiesLogos
     * @param Algorithms|null $browserBoundPubKeyCredParams
     */
    private function __construct(
        public string $rpId,
        public string $topOrigin,
        public array $total,
        public array $instrument,
        public ?string $payeeName,
        public ?string $payeeOrigin,
        public ?array $paymentEntitiesLogos,
        public ?array $browserBoundPubKeyCredParams,
    ) {
    }

    /**
     * Accepts the server's transaction map, or revalidates the map already attached to stored options.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        SpcInputValidation::checkFields($data, [
            'isPayment',
            'rpId',
            'topOrigin',
            'total',
            'instrument',
            'payeeName',
            'payeeOrigin',
            'paymentEntitiesLogos',
            'browserBoundPubKeyCredParams',
        ], 'payment input');
        if (array_key_exists('isPayment', $data) && $data['isPayment'] !== true) {
            throw InvalidDataException::create(null, 'The SPC payment input must be enabled.');
        }

        $payeeName = array_key_exists('payeeName', $data)
            ? SpcInputValidation::nonEmptyString($data['payeeName'], 'payeeName')
            : null;
        $payeeOrigin = array_key_exists('payeeOrigin', $data)
            ? SpcInputValidation::origin($data['payeeOrigin'], 'payeeOrigin')
            : null;
        ($payeeName !== null || $payeeOrigin !== null)
            || throw InvalidDataException::create(null, 'SPC requires a payee name or origin.');

        return new self(
            SpcInputValidation::rpId($data['rpId'] ?? null),
            SpcInputValidation::origin($data['topOrigin'] ?? null, 'topOrigin'),
            self::total($data['total'] ?? null),
            self::instrument($data['instrument'] ?? null),
            $payeeName,
            $payeeOrigin,
            array_key_exists('paymentEntitiesLogos', $data) ? self::logos($data['paymentEntitiesLogos']) : null,
            array_key_exists('browserBoundPubKeyCredParams', $data)
                ? SpcInputValidation::algorithmParameters($data['browserBoundPubKeyCredParams'])
                : null,
        );
    }

    public function toExtension(): AuthenticationExtension
    {
        $value = [
            'isPayment' => true,
            'rpId' => $this->rpId,
            'topOrigin' => $this->topOrigin,
            'total' => $this->total,
            'instrument' => $this->instrument,
        ];
        foreach (['payeeName', 'payeeOrigin', 'paymentEntitiesLogos', 'browserBoundPubKeyCredParams'] as $member) {
            if ($this->{$member} !== null) {
                $value[$member] = $this->{$member};
            }
        }

        return AuthenticationExtension::create('payment', $value);
    }

    /**
     * @return Total
     */
    private static function total(mixed $total): array
    {
        if ($total instanceof PaymentCurrencyAmount) {
            $total = [
                'currency' => $total->currency,
                'value' => $total->value,
            ];
        }
        is_array($total) || throw InvalidDataException::create(null, 'Expected an SPC total.');
        SpcInputValidation::checkFields($total, ['currency', 'value'], 'total');
        $currency = $total['currency'] ?? null;
        $value = $total['value'] ?? null;
        (is_string($currency) && preg_match('/\A[A-Za-z]{3}\z/', $currency) === 1)
            || throw InvalidDataException::create(null, 'Invalid SPC currency.');
        (is_string($value) && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $value) === 1)
            || throw InvalidDataException::create(null, 'Invalid SPC total value.');

        return [
            'currency' => strtoupper($currency),
            'value' => $value,
        ];
    }

    /**
     * @return Instrument
     */
    private static function instrument(mixed $instrument): array
    {
        if ($instrument instanceof PaymentCredentialInstrument) {
            $fields = [
                'displayName' => $instrument->displayName,
                'icon' => $instrument->icon,
                'iconMustBeShown' => $instrument->iconMustBeShown,
            ];
            if ($instrument->details !== null) {
                $fields['details'] = $instrument->details;
            }
            $instrument = $fields;
        }
        is_array($instrument) || throw InvalidDataException::create(null, 'Expected an SPC instrument.');
        SpcInputValidation::checkFields($instrument, ['displayName', 'icon', 'iconMustBeShown', 'details'], 'instrument');
        $showIcon = array_key_exists('iconMustBeShown', $instrument) ? $instrument['iconMustBeShown'] : true;
        is_bool($showIcon) || throw InvalidDataException::create(null, 'Invalid SPC instrument icon policy.');
        $result = [
            'displayName' => SpcInputValidation::nonEmptyString($instrument['displayName'] ?? null, 'instrument.displayName'),
            'icon' => SpcInputValidation::imageUrl($instrument['icon'] ?? null, 'instrument.icon'),
            'iconMustBeShown' => $showIcon,
        ];
        if (array_key_exists('details', $instrument)) {
            $result['details'] = SpcInputValidation::nonEmptyString($instrument['details'], 'instrument.details');
        }

        return $result;
    }

    /**
     * @return Logos
     */
    private static function logos(mixed $logos): array
    {
        (is_array($logos) && array_is_list($logos))
            || throw InvalidDataException::create(null, 'Expected a list of SPC logos.');
        $result = [];
        foreach ($logos as $logo) {
            if ($logo instanceof PaymentEntityLogo) {
                $logo = [
                    'url' => $logo->url,
                    'label' => $logo->label,
                ];
            }
            is_array($logo) || throw InvalidDataException::create(null, 'Invalid SPC logo.');
            SpcInputValidation::checkFields($logo, ['url', 'label'], 'logo');
            $url = SpcInputValidation::imageUrl($logo['url'] ?? null, 'logo.url');
            (str_starts_with($url, 'https://') || str_starts_with($url, 'data:'))
                || throw InvalidDataException::create(null, 'SPC logo URLs must use HTTPS or data URLs.');
            $result[] = [
                'url' => $url,
                'label' => SpcInputValidation::nonEmptyString($logo['label'] ?? null, 'logo.label'),
            ];
        }

        return $result;
    }
}
