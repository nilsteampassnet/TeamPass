<?php

declare(strict_types=1);

namespace Webauthn\TrustPath;

final readonly class CertificateTrustPath implements TrustPath
{
    /**
     * @var list<string>
     */
    public array $certificates;

    /**
     * The certificates are kept as a list, in the order they are given: the attestation certificate, under the key 0,
     * is always the first entry, which is the one the validation of the certificate chain starts from. With the keys
     * of the given array, the two could be different certificates.
     *
     * @param string[] $certificates
     */
    public function __construct(array $certificates)
    {
        $this->certificates = array_values($certificates);
    }

    /**
     * @param string[] $certificates
     */
    public static function create(array $certificates): self
    {
        return new self($certificates);
    }
}
