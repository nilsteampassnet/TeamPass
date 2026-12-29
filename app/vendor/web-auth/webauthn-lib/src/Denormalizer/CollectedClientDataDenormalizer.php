<?php

declare(strict_types=1);

namespace Webauthn\Denormalizer;

use function is_array;
use const JSON_THROW_ON_ERROR;
use JsonException;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Webauthn\CollectedClientData;
use Webauthn\Exception\InvalidDataException;

final class CollectedClientDataDenormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use DenormalizerAwareTrait;

    /**
     * @internal Pass the earlier SPC parse alongside the exact signed bytes.
     */
    public const SPC_CLIENT_DATA = 'webauthn_spc_client_data';

    /**
     * @throws JsonException
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        /** @var string $data */
        if (isset($context[self::SPC_CLIENT_DATA])) {
            $parsed = $context[self::SPC_CLIENT_DATA];
            (is_array($parsed) && ($parsed[0] ?? null) === $data && is_array($parsed[1] ?? null))
                || throw InvalidDataException::create(null, 'SPC client data bytes do not match.');

            return CollectedClientData::create($data, $parsed[1]);
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($data, true, flags: JSON_THROW_ON_ERROR);

        return CollectedClientData::create($data, $decoded);
    }

    public function supportsDenormalization(
        mixed $data,
        string $type,
        ?string $format = null,
        array $context = []
    ): bool {
        return $type === CollectedClientData::class;
    }

    /**
     * @return array<class-string, bool>
     */
    public function getSupportedTypes(?string $format): array
    {
        return [
            CollectedClientData::class => true,
        ];
    }
}
