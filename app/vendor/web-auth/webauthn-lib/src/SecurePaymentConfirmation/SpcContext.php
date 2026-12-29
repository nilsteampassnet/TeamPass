<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use Webauthn\Exception\InvalidDataException;

/**
 * Server-owned origin and expiry for one issued SPC ceremony.
 *
 * A top-origin validator receives the browser's serialized origin. Use the canonical topOrigin when configuring
 * HostTopOriginValidator or supplying a static allowlist to a custom validator.
 */
final readonly class SpcContext
{
    public string $origin;

    public string $topOrigin;

    public function __construct(
        string $origin,
        string $topOrigin,
        public bool $crossOrigin,
        public int $expiresAt,
    ) {
        $this->origin = SpcInputValidation::origin($origin, 'origin');
        $this->topOrigin = SpcInputValidation::origin($topOrigin, 'topOrigin');
        ($crossOrigin || $this->origin === $this->topOrigin) || throw InvalidDataException::create(
            null,
            'Same-origin SPC ceremonies must have matching caller and top origins.'
        );
    }
}
