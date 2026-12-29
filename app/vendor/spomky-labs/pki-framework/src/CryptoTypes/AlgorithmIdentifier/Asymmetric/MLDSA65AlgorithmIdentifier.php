<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric;

use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\SpecificAlgorithmIdentifier;

/**
 * Algorithm identifier for ML-DSA-65.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9881#section-2
 */
final class MLDSA65AlgorithmIdentifier extends MLDSAAlgorithmIdentifier
{
    protected function __construct(?UnspecifiedType $params = null)
    {
        parent::__construct(self::OID_ML_DSA_65, $params);
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * @return self
     */
    public static function fromASN1Params(?UnspecifiedType $params = null): SpecificAlgorithmIdentifier
    {
        return new self($params);
    }

    public function name(): string
    {
        return 'id-ml-dsa-65';
    }
}
