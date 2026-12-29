<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use InvalidArgumentException;
use function is_array;
use function is_bool;
use const JSON_THROW_ON_ERROR;
use JsonException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use RangeException;
use stdClass;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\Denormalizer\CollectedClientDataDenormalizer;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialDescriptor;

/**
 * @internal
 */
final class SpcCredentialParser
{
    public static function parse(string $json, SerializerInterface $serializer): PublicKeyCredential
    {
        $serializer instanceof DenormalizerInterface || throw InvalidDataException::create(
            null,
            'SPC requires the WebAuthn serializer with denormalization support.'
        );
        try {
            $envelope = self::object(json_decode($json, flags: JSON_THROW_ON_ERROR), 'credential');
            ($envelope->type ?? null) === PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
                || throw InvalidDataException::create(null, 'Invalid SPC credential type.');
            $id = self::binary($envelope->id ?? null, 'id');
            hash_equals($id, self::binary($envelope->rawId ?? null, 'rawId'))
                || throw InvalidDataException::create(null, 'SPC credential IDs do not match.');

            $response = self::object($envelope->response ?? null, 'response');
            $rawClientData = self::binary($response->clientDataJSON ?? null, 'response.clientDataJSON');
            $clientData = self::clientData($rawClientData);
            $assertion = property_exists($response, 'signature')
                || ! property_exists($response, 'attestationObject');
            self::response($response, $assertion);
            $extensions = self::object($envelope->clientExtensionResults ?? null, 'clientExtensionResults');
            self::proof($clientData, $extensions);
            $clientDataFields = self::array($clientData);

            $credential = $serializer->denormalize(self::array($envelope), PublicKeyCredential::class, 'json', [
                CollectedClientDataDenormalizer::SPC_CLIENT_DATA => [$rawClientData, $clientDataFields],
            ]);
            ($credential instanceof PublicKeyCredential
                && $credential->type === PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
                && hash_equals($id, $credential->rawId)
                && $credential->response->clientExtensionResults !== null
                && $credential->response->clientDataJSON->rawData === $rawClientData
                && $credential->response->clientDataJSON->data === $clientDataFields)
                || throw InvalidDataException::create(null, 'SPC credential does not match the parsed response.');

            return $credential;
        } catch (InvalidDataException $exception) {
            if ($exception->data === null) {
                throw $exception;
            }
            throw InvalidDataException::create(null, 'Invalid SPC credential.', $exception);
        } catch (JsonException $exception) {
            throw InvalidDataException::create(null, 'Invalid SPC credential JSON.', $exception);
        } catch (Throwable $exception) {
            throw InvalidDataException::create(null, 'Invalid SPC credential.', $exception);
        }
    }

    private static function clientData(string $raw): stdClass
    {
        $json = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $data = self::object(json_decode($json, flags: JSON_THROW_ON_ERROR), 'clientDataJSON');
        self::binary($data->challenge ?? null, 'challenge');
        SpcInputValidation::nonEmptyString($data->type ?? null, 'type');
        SpcInputValidation::nonEmptyString($data->origin ?? null, 'origin');
        if (property_exists($data, 'crossOrigin') && ! is_bool($data->crossOrigin)) {
            throw InvalidDataException::create(null, 'Invalid SPC client data crossOrigin.');
        }
        if (property_exists($data, 'topOrigin')) {
            SpcInputValidation::nonEmptyString($data->topOrigin, 'topOrigin');
        }
        if (property_exists($data, 'tokenBinding')) {
            self::object($data->tokenBinding, 'tokenBinding');
        }
        if (property_exists($data, 'payment')) {
            self::object($data->payment, 'payment');
        }
        if ($data->type === 'payment.get') {
            self::payment(self::object($data->payment ?? null, 'payment'));
        }

        return $data;
    }

    private static function response(stdClass $response, bool $assertion): void
    {
        if ($assertion) {
            ! property_exists($response, 'attestationObject')
                || throw InvalidDataException::create(null, 'SPC responses cannot contain both response.signature and response.attestationObject.');
            self::binary($response->authenticatorData ?? null, 'response.authenticatorData');
            self::binary($response->signature ?? null, 'response.signature');
            if (isset($response->userHandle)) {
                self::binary($response->userHandle, 'response.userHandle');
            }
        } else {
            self::binary($response->attestationObject ?? null, 'response.attestationObject');
            if (property_exists($response, 'publicKey')) {
                self::binary($response->publicKey, 'response.publicKey');
            }
            if (property_exists($response, 'authenticatorData')) {
                self::binary($response->authenticatorData, 'response.authenticatorData');
            }
            if (property_exists($response, 'transports')) {
                is_array($response->transports) || throw InvalidDataException::create(null, 'Invalid SPC transports.');
                foreach ($response->transports as $transport) {
                    SpcInputValidation::nonEmptyString($transport, 'response.transports');
                }
            }
        }
    }

    private static function payment(stdClass $payment): void
    {
        $rpId = SpcInputValidation::nonEmptyString($payment->rpId ?? null, 'payment.rpId');
        (! property_exists($payment, 'rp') || $payment->rp === $rpId)
            || throw InvalidDataException::create(null, 'Conflicting SPC RP ID fields.');
        SpcInputValidation::nonEmptyString($payment->topOrigin ?? null, 'payment.topOrigin');
        self::object($payment->total ?? null, 'payment.total');
        self::object($payment->instrument ?? null, 'payment.instrument');
        if (property_exists($payment, 'paymentEntitiesLogos')) {
            is_array($payment->paymentEntitiesLogos)
                || throw InvalidDataException::create(null, 'Expected a list of signed SPC payment logos.');
            foreach ($payment->paymentEntitiesLogos as $logo) {
                self::object($logo, 'payment.paymentEntitiesLogos entry');
            }
        }
    }

    private static function proof(stdClass $data, stdClass $extensions): void
    {
        $signedPayment = $data->payment ?? null;
        $hasKey = false;
        if ($signedPayment instanceof stdClass && property_exists($signedPayment, 'browserBoundPublicKey')) {
            self::binary($signedPayment->browserBoundPublicKey, 'browserBoundPublicKey');
            $hasKey = true;
        }

        $hasSignature = false;
        if (property_exists($extensions, 'payment')) {
            $payment = self::object($extensions->payment, 'clientExtensionResults.payment');
            $hasSignature = property_exists($payment, 'browserBoundSignature');
            if ($hasSignature) {
                $proof = self::object($payment->browserBoundSignature, 'browserBoundSignature');
                self::binary($proof->signature ?? null, 'browserBoundSignature.signature');
            }
        }
        $hasKey === $hasSignature || throw InvalidDataException::create(null, 'Incomplete SPC browser-bound proof.');
    }

    private static function object(mixed $value, string $field): stdClass
    {
        $value instanceof stdClass || throw InvalidDataException::create(null, 'Expected an SPC object for ' . $field . '.');

        return $value;
    }

    private static function binary(mixed $value, string $field): string
    {
        $encoded = SpcInputValidation::nonEmptyString($value, $field);
        try {
            $decoded = Base64UrlSafe::decodeNoPadding($encoded);
        } catch (InvalidArgumentException|RangeException $exception) {
            throw InvalidDataException::create(null, 'Invalid SPC base64url for ' . $field . '.', $exception);
        }
        ($decoded !== '' && Base64UrlSafe::encodeUnpadded($decoded) === $encoded)
            || throw InvalidDataException::create(null, 'Invalid SPC base64url for ' . $field . '.');

        return $decoded;
    }

    /**
     * @param stdClass|array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function array(stdClass|array $value): array
    {
        return array_map(
            static fn (mixed $member): mixed => $member instanceof stdClass || is_array($member)
                ? self::array($member)
                : $member,
            (array) $value,
        );
    }
}
