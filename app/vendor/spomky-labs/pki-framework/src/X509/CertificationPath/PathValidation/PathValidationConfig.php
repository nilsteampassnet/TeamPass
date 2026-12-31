<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\CertificationPath\PathValidation;

use function array_values;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\X509\Certificate\Certificate;
use SpomkyLabs\Pki\X509\Certificate\Extension\CertificatePolicy\PolicyInformation;

/**
 * Configuration for the certification path validation process.
 *
 * @see https://tools.ietf.org/html/rfc5280#section-6.1.1
 */
final class PathValidationConfig
{
    /**
     * Signature algorithm OIDs accepted by default.
     *
     * MD2, MD4 and MD5 are left out. Chosen prefix collisions against MD5 have been practical since 2009, which
     * is enough to forge a certificate that verifies, and no certificate authority in service still signs with
     * them: refusing them costs nothing and an opt-in API would protect only those who already knew to ask.
     *
     * SHA-1 is still in, despite chosen prefix collisions against it being practical since 2020. Legacy
     * enterprise and device PKIs continue to rely on it, and cutting them off silently is not this library's
     * call to make. Use HARDENED_ALLOWED_SIGNATURE_ALGORITHMS to refuse it.
     *
     * RSASSA-PSS names its hash in its parameters. With SHA-1 as that hash, it is only accepted along with
     * sha1WithRSAEncryption, so that a set that refuses SHA-1 refuses it under RSASSA-PSS too.
     *
     * Whether Ed25519 and Ed448 can actually be checked depends on the runtime: the OpenSSL extension only grew
     * EdDSA recently, and ext-sodium covers Ed25519 alone. Validation fails closed where it cannot, and
     * OpenSSLCrypto::supportsSignatureAlgorithm() answers the question up front for an application that would
     * rather narrow this set than have a chain refused later.
     *
     * The same goes for ML-DSA, which needs PHP 8.4 and OpenSSL 3.5 or later.
     *
     * @var string[]
     */
    public const DEFAULT_ALLOWED_SIGNATURE_ALGORITHMS = [
        AlgorithmIdentifier::OID_SHA1_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA224_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA256_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA384_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA512_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_RSASSA_PSS_ENCRYPTION,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA1,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA224,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA256,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA384,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA512,
        AlgorithmIdentifier::OID_ED25519,
        AlgorithmIdentifier::OID_ED448,
        AlgorithmIdentifier::OID_ML_DSA_44,
        AlgorithmIdentifier::OID_ML_DSA_65,
        AlgorithmIdentifier::OID_ML_DSA_87,
    ];

    /**
     * Signature algorithm OIDs for deployments that can refuse SHA-1.
     *
     * Pass it to withAllowedSignatureAlgorithms(). This is the set the default will narrow to in a future major
     * release.
     *
     * @var string[]
     */
    public const HARDENED_ALLOWED_SIGNATURE_ALGORITHMS = [
        AlgorithmIdentifier::OID_SHA224_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA256_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA384_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_SHA512_WITH_RSA_ENCRYPTION,
        AlgorithmIdentifier::OID_RSASSA_PSS_ENCRYPTION,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA224,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA256,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA384,
        AlgorithmIdentifier::OID_ECDSA_WITH_SHA512,
        AlgorithmIdentifier::OID_ED25519,
        AlgorithmIdentifier::OID_ED448,
        AlgorithmIdentifier::OID_ML_DSA_44,
        AlgorithmIdentifier::OID_ML_DSA_65,
        AlgorithmIdentifier::OID_ML_DSA_87,
    ];

    /**
     * Minimum RSA modulus size, in bits, accepted by default.
     *
     * RSA-512 has been factorable for decades and RSA-768 was factored in 2009, so a signature made with such a
     * key proves nothing; the default refuses them. It stops at 1024 rather than at the 2048 bits the CA/Browser
     * Forum has required since 2014, because raising the floor that far in a patch release would cut off legacy
     * enterprise and device PKIs, the same reasoning that keeps SHA-1 in the default algorithm set.
     */
    public const DEFAULT_MINIMUM_RSA_KEY_SIZE = 1024;

    /**
     * Minimum RSA modulus size, in bits, for deployments that can require 2048 bits.
     *
     * Pass it to withMinimumRSAKeySize(). This is the floor the default will rise to in a future major release.
     */
    public const HARDENED_MINIMUM_RSA_KEY_SIZE = 2048;

    /**
     * Minimum size, in bits, of the group order of an EC key's curve accepted by default.
     *
     * The strength of an EC key is fixed by its curve, and OpenSSL verifies signatures on curves such as secp112r1,
     * on which a discrete logarithm was computed in 2009. A 160 bit order gives about 80 bits of security, as much as
     * the 1024 bit RSA floor: the default refuses the curves below it, which no certificate authority in service
     * uses, and keeps the 160 to 223 bit curves for the same reason it keeps RSA-1024.
     */
    public const DEFAULT_MINIMUM_EC_KEY_SIZE = 160;

    /**
     * Minimum size, in bits, of the group order of an EC key's curve for deployments that can require 112 bits of
     * security.
     *
     * Pass it to withMinimumECKeySize(). A 224 bit order matches the strength of a 2048 bit RSA modulus, so it goes
     * with HARDENED_MINIMUM_RSA_KEY_SIZE. This is the floor the default will rise to in a future major release.
     */
    public const HARDENED_MINIMUM_EC_KEY_SIZE = 224;

    /**
     * List of acceptable policy identifiers.
     *
     * @var string[]
     */
    private array $policySet;

    /**
     * Trust anchor certificate.
     *
     * If not set, path validation uses the first certificate of the path.
     */
    private ?Certificate $trustAnchor = null;

    /**
     * Whether the constraints of the trust anchor certificate apply to every path, or null when the application has
     * not chosen.
     */
    private ?bool $trustAnchorConstraintsEnforced = null;

    /**
     * Signature algorithm OIDs accepted when verifying certificate signatures.
     *
     * @var string[]
     */
    private array $allowedSignatureAlgorithms;

    /**
     * Minimum RSA modulus size, in bits, accepted when verifying certificate signatures.
     */
    private int $minimumRSAKeySize;

    /**
     * Minimum size, in bits, of the group order of an EC key's curve accepted when verifying certificate signatures.
     */
    private int $minimumECKeySize;

    /**
     * Whether policy mapping in inhibited.
     *
     * Setting this to true disallows policy mapping.
     */
    private bool $policyMappingInhibit;

    /**
     * Whether the path must be valid for at least one policy in the initial policy set.
     */
    private bool $explicitPolicy;

    /**
     * Whether anyPolicy OID processing should be inhibited.
     *
     * Setting this to true disallows the usage of anyPolicy.
     */
    private bool $anyPolicyInhibit;

    /**
     * OID's of the critical certificate extensions the application processes by its own means.
     *
     * They are accepted by the validator in addition to the ones it processes itself.
     *
     * @var list<string>
     */
    private array $additionalCriticalExtensions;

    /**
     * Whether the emailAddress attributes of a subject are checked against the rfc822Name constraints when the
     * certificate has a subjectAltName, or null when the application has not chosen.
     */
    private ?bool $subjectEmailAddressesConstrained = null;

    /**
     * Whether the common names of the end-entity subject that are host names are checked against the dNSName
     * constraints, or null when the application has not chosen.
     */
    private ?bool $commonNameHostsConstrained = null;

    /**
     * Whether version 1 and version 2 certificates may act as CA certificates in the path.
     *
     * RFC 5280 section 6.1.4 (k) allows such a certificate only once the application has confirmed it is a CA
     * certificate through out-of-band means. This flag is how the application states that it did.
     */
    private bool $legacyV1IntermediatesTrusted;

    /**
     * @param null|DateTimeImmutable $dateTime Reference date and time, or null to read the clock on every validation
     * @param int $maxLength Maximum certification path length
     */
    private function __construct(
        private ?DateTimeImmutable $dateTime,
        private int $maxLength
    ) {
        $this->policySet = [PolicyInformation::OID_ANY_POLICY];
        $this->allowedSignatureAlgorithms = self::DEFAULT_ALLOWED_SIGNATURE_ALGORITHMS;
        $this->minimumRSAKeySize = self::DEFAULT_MINIMUM_RSA_KEY_SIZE;
        $this->minimumECKeySize = self::DEFAULT_MINIMUM_EC_KEY_SIZE;
        $this->policyMappingInhibit = false;
        $this->explicitPolicy = false;
        $this->anyPolicyInhibit = false;
        $this->additionalCriticalExtensions = [];
        $this->legacyV1IntermediatesTrusted = false;
    }

    public static function create(DateTimeImmutable $dateTime, int $maxLength): self
    {
        return new self($dateTime, $maxLength);
    }

    /**
     * Get default configuration.
     *
     * The reference time is the instant each validation runs, until withDateTime() pins it, so that a configuration
     * built once and shared, by a DI container or across the requests of a worker, does not keep accepting
     * certificates that have expired since.
     */
    public static function defaultConfig(): self
    {
        return new self(null, 3);
    }

    /**
     * Get self with maximum path length.
     */
    public function withMaxLength(int $length): self
    {
        $obj = clone $this;
        $obj->maxLength = $length;
        return $obj;
    }

    /**
     * Get self with reference date and time.
     */
    public function withDateTime(DateTimeImmutable $dt): self
    {
        $obj = clone $this;
        $obj->dateTime = $dt;
        return $obj;
    }

    /**
     * Get self with trust anchor certificate.
     */
    public function withTrustAnchor(Certificate $ca): self
    {
        $obj = clone $this;
        $obj->trustAnchor = $ca;
        return $obj;
    }

    /**
     * Get self with the constraints of the trust anchor certificate applied to every path, or ignored for every path.
     *
     * Either way, the anchor is not processed as a certificate of the path: its signature is not verified, it may be
     * a version 1 certificate, and a path that starts with it is validated from the next certificate.
     *
     * With true, the constraints of the anchor apply as RFC 5937 describes. Its name constraints and pathLenConstraint
     * restrict the whole path. Its certificatePolicies narrow the policy set of withPolicySet(), and a
     * requireExplicitPolicy or inhibitPolicyMapping field of its policyConstraints, or an inhibitAnyPolicy extension,
     * sets withExplicitPolicy(), withPolicyMappingInhibit() or withAnyPolicyInhibit() for the path. The anchor is
     * refused when it has no subject name, when it carries a critical extension that the validator does not process,
     * and, as OpenSSL and Go refuse a root, when it is outside its validity period or when its basicConstraints or
     * keyUsage deny that it is a CA. With false, only its subject name and public key are used.
     *
     * Without a choice, the anchor's constraints apply only when the path starts with the anchor certificate, which
     * is the case of a path built by CertificationPath::toTarget(), and then as those of a certificate of the path. A
     * path that validates only because they did not apply as the constraints of the anchor triggers a deprecation
     * notice: they apply to every path by default in 2.0.0.
     *
     * @see https://tools.ietf.org/html/rfc5937#section-3.2
     */
    public function withTrustAnchorConstraintsEnforced(bool $flag): self
    {
        $obj = clone $this;
        $obj->trustAnchorConstraintsEnforced = $flag;
        return $obj;
    }

    /**
     * Get self with initial-policy-mapping-inhibit set.
     */
    public function withPolicyMappingInhibit(bool $flag): self
    {
        $obj = clone $this;
        $obj->policyMappingInhibit = $flag;
        return $obj;
    }

    /**
     * Get self with initial-explicit-policy set.
     */
    public function withExplicitPolicy(bool $flag): self
    {
        $obj = clone $this;
        $obj->explicitPolicy = $flag;
        return $obj;
    }

    /**
     * Get self with initial-any-policy-inhibit set.
     */
    public function withAnyPolicyInhibit(bool $flag): self
    {
        $obj = clone $this;
        $obj->anyPolicyInhibit = $flag;
        return $obj;
    }

    /**
     * Get self with the OID's of the critical extensions the application processes by its own means.
     *
     * The path validation rejects any certificate carrying a critical extension it cannot process. Use this method to
     * declare the extensions handled outside of the validator, so that they no longer cause a rejection.
     *
     * @param string ...$oids List of extension OID's
     */
    public function withAdditionalCriticalExtensions(string ...$oids): self
    {
        $obj = clone $this;
        $obj->additionalCriticalExtensions = array_values($oids);
        return $obj;
    }

    /**
     * Get self with the emailAddress attributes of the subject checked against the rfc822Name constraints, or not,
     * when the certificate has a subjectAltName, as OpenSSL does; without one they are always checked.
     *
     * Unset, they are not checked and a path the check would refuse raises a deprecation notice.
     */
    public function withSubjectEmailAddressesConstrained(bool $flag): self
    {
        $obj = clone $this;
        $obj->subjectEmailAddressesConstrained = $flag;
        return $obj;
    }

    /**
     * Get self with the host names in the common names of the end-entity certificate checked against the dNSName
     * constraints, or not, when its subjectAltName holds no dNSName. OpenSSL does the same, but skips a name with a
     * wildcard or a trailing dot, which a client may still match: such names are checked here. A single label, such as
     * "intranet", is no host name to either, although a client may match it too.
     *
     * Unset, they are not checked and a path the check would refuse raises a deprecation notice.
     *
     * @see https://tools.ietf.org/html/rfc6125#section-6.4.4
     */
    public function withCommonNameHostsConstrained(bool $flag): self
    {
        $obj = clone $this;
        $obj->commonNameHostsConstrained = $flag;
        return $obj;
    }

    /**
     * Get self with version 1 and version 2 certificates allowed to act as CA certificates.
     *
     * Such a certificate carries no extensions, hence neither basicConstraints nor keyUsage, so nothing in it states
     * that it may sign certificates. RFC 5280 section 6.1.4 (k) requires the application to either confirm this
     * out-of-band or reject the certificate; the default is to reject.
     *
     * Only enable this if the certificates in question have been vouched for by other means. Any end-entity
     * certificate a trusted CA ever issued in version 1 becomes usable as an intermediate CA for any identity.
     *
     * Trusting this way a certificate whose version is neither 1 nor 2, or one carrying extensions, is deprecated
     * and will be refused in 2.0.0.
     */
    public function withLegacyV1IntermediatesTrusted(bool $flag): self
    {
        $obj = clone $this;
        $obj->legacyV1IntermediatesTrusted = $flag;
        return $obj;
    }

    /**
     * Get self with user-initial-policy-set set to policy OIDs.
     *
     * @param string ...$policies List of policy OIDs
     */
    public function withPolicySet(string ...$policies): self
    {
        $obj = clone $this;
        $obj->policySet = $policies;
        return $obj;
    }

    /**
     * Get self with the set of accepted signature algorithms.
     *
     * Replaces the default set entirely. Pass HARDENED_ALLOWED_SIGNATURE_ALGORITHMS to also refuse SHA-1.
     *
     * @param string ...$oids Signature algorithm OIDs
     */
    public function withAllowedSignatureAlgorithms(string ...$oids): self
    {
        $obj = clone $this;
        $obj->allowedSignatureAlgorithms = $oids;
        return $obj;
    }

    /**
     * Get the signature algorithm OIDs accepted when verifying certificate signatures.
     *
     * @return string[]
     */
    public function allowedSignatureAlgorithms(): array
    {
        return $this->allowedSignatureAlgorithms;
    }

    /**
     * Get self with the minimum RSA modulus size, in bits, accepted when verifying certificate signatures.
     *
     * Pass HARDENED_MINIMUM_RSA_KEY_SIZE to require 2048 bits. A size of zero disables the check.
     *
     * Whatever the size, a key whose public exponent is even or below 3 is refused: with an exponent of 1 anyone can
     * produce a signature that verifies, and RFC 8017 allows neither.
     *
     * @param int $bits Minimum modulus size in bits
     */
    public function withMinimumRSAKeySize(int $bits): self
    {
        if ($bits < 0) {
            throw new InvalidArgumentException('Minimum RSA key size must not be negative.');
        }
        $obj = clone $this;
        $obj->minimumRSAKeySize = $bits;
        return $obj;
    }

    /**
     * Get the minimum RSA modulus size, in bits, accepted when verifying certificate signatures.
     */
    public function minimumRSAKeySize(): int
    {
        return $this->minimumRSAKeySize;
    }

    /**
     * Get self with the minimum size, in bits, of the group order of an EC key's curve accepted when verifying
     * certificate signatures.
     *
     * Pass HARDENED_MINIMUM_EC_KEY_SIZE to require 224 bits. While a minimum is set, a key on a curve whose size is
     * not known is refused. A size of zero disables the check.
     *
     * @param int $bits Minimum group order size in bits
     */
    public function withMinimumECKeySize(int $bits): self
    {
        if ($bits < 0) {
            throw new InvalidArgumentException('Minimum EC key size must not be negative.');
        }
        $obj = clone $this;
        $obj->minimumECKeySize = $bits;
        return $obj;
    }

    /**
     * Get the minimum size, in bits, of the group order of an EC key's curve accepted when verifying certificate
     * signatures.
     */
    public function minimumECKeySize(): int
    {
        return $this->minimumECKeySize;
    }

    /**
     * Get maximum certification path length.
     */
    public function maxLength(): int
    {
        return $this->maxLength;
    }

    /**
     * Get reference date and time.
     *
     * Unless create() or withDateTime() pinned it, this is the instant of the call.
     */
    public function dateTime(): DateTimeImmutable
    {
        return $this->dateTime ?? new DateTimeImmutable();
    }

    /**
     * Get user-initial-policy-set.
     *
     * @return string[] Array of OID's
     */
    public function policySet(): array
    {
        return $this->policySet;
    }

    /**
     * Check whether trust anchor certificate is set.
     */
    public function hasTrustAnchor(): bool
    {
        return isset($this->trustAnchor);
    }

    /**
     * Get trust anchor certificate.
     */
    public function trustAnchor(): Certificate
    {
        if (! $this->hasTrustAnchor()) {
            throw new LogicException('No trust anchor.');
        }
        return $this->trustAnchor;
    }

    /**
     * Whether the constraints of the trust anchor certificate apply to every path, or null when the application has
     * not chosen.
     */
    public function trustAnchorConstraintsEnforced(): ?bool
    {
        return $this->trustAnchorConstraintsEnforced;
    }

    public function policyMappingInhibit(): bool
    {
        return $this->policyMappingInhibit;
    }

    public function explicitPolicy(): bool
    {
        return $this->explicitPolicy;
    }

    public function anyPolicyInhibit(): bool
    {
        return $this->anyPolicyInhibit;
    }

    /**
     * Get the OID's of the critical extensions the application processes by its own means.
     *
     * @return list<string> Array of OID's
     */
    public function additionalCriticalExtensions(): array
    {
        return $this->additionalCriticalExtensions;
    }

    /**
     * Whether the emailAddress attributes of a subject are checked against the rfc822Name constraints when the
     * certificate has a subjectAltName, or null when the application has not chosen.
     */
    public function subjectEmailAddressesConstrained(): ?bool
    {
        return $this->subjectEmailAddressesConstrained;
    }

    /**
     * Whether the common names of the end-entity subject that are host names are checked against the dNSName
     * constraints, or null when the application has not chosen.
     */
    public function commonNameHostsConstrained(): ?bool
    {
        return $this->commonNameHostsConstrained;
    }

    /**
     * Whether version 1 and version 2 certificates may act as CA certificates in the path.
     */
    public function legacyV1IntermediatesTrusted(): bool
    {
        return $this->legacyV1IntermediatesTrusted;
    }
}
