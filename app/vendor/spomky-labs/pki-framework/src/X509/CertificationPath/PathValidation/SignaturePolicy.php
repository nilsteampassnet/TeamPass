<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\CertificationPath\PathValidation;

use Brick\Math\BigInteger;
use function in_array;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\AlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Asymmetric\ECPublicKeyAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Feature\SignatureAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\AlgorithmIdentifier\Signature\RSASSAPSSAlgorithmIdentifier;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\PublicKeyInfo;
use SpomkyLabs\Pki\CryptoTypes\Asymmetric\RSA\RSAPublicKey;
use function sprintf;

/**
 * The parts of a validation policy that apply to any signature, wherever it is verified.
 *
 * Both the certification path validation and the attribute certificate validation answer the same two questions
 * before trusting a signature: is the algorithm one the caller accepts, and is the key that made it strong enough to
 * be worth verifying. They are asked here so that a single implementation answers them.
 *
 * @internal
 */
final class SignaturePolicy
{
    /**
     * Size of the group order, in bits, of every named curve OpenSSL can verify a signature on.
     *
     * The order, not the field, is what bounds the work of solving a discrete logarithm on the curve, and it is the
     * size OpenSSL reports for an EC key. The two differ by a bit or two on some curves, and by more on the binary
     * curves whose cofactor is large.
     *
     * @var array<string, int>
     */
    private const EC_CURVE_ORDER_BITS = [
        // X9.62 prime curves
        '1.2.840.10045.3.1.1' => 192, // prime192v1, P-192
        '1.2.840.10045.3.1.2' => 192, // prime192v2
        '1.2.840.10045.3.1.3' => 192, // prime192v3
        '1.2.840.10045.3.1.4' => 239, // prime239v1
        '1.2.840.10045.3.1.5' => 239, // prime239v2
        '1.2.840.10045.3.1.6' => 239, // prime239v3
        '1.2.840.10045.3.1.7' => 256, // prime256v1, P-256
        // X9.62 binary curves
        '1.2.840.10045.3.0.1' => 163, // c2pnb163v1
        '1.2.840.10045.3.0.2' => 162, // c2pnb163v2
        '1.2.840.10045.3.0.3' => 162, // c2pnb163v3
        '1.2.840.10045.3.0.4' => 161, // c2pnb176v1
        '1.2.840.10045.3.0.5' => 191, // c2tnb191v1
        '1.2.840.10045.3.0.6' => 190, // c2tnb191v2
        '1.2.840.10045.3.0.7' => 189, // c2tnb191v3
        '1.2.840.10045.3.0.10' => 193, // c2pnb208w1
        '1.2.840.10045.3.0.11' => 238, // c2tnb239v1
        '1.2.840.10045.3.0.12' => 237, // c2tnb239v2
        '1.2.840.10045.3.0.13' => 236, // c2tnb239v3
        '1.2.840.10045.3.0.16' => 257, // c2pnb272w1
        '1.2.840.10045.3.0.17' => 289, // c2pnb304w1
        '1.2.840.10045.3.0.18' => 353, // c2tnb359v1
        '1.2.840.10045.3.0.19' => 353, // c2pnb368w1
        '1.2.840.10045.3.0.20' => 418, // c2tnb431r1
        // SEC 2 prime curves
        '1.3.132.0.6' => 112, // secp112r1
        '1.3.132.0.7' => 110, // secp112r2
        '1.3.132.0.28' => 128, // secp128r1
        '1.3.132.0.29' => 126, // secp128r2
        '1.3.132.0.9' => 161, // secp160k1
        '1.3.132.0.8' => 161, // secp160r1
        '1.3.132.0.30' => 161, // secp160r2
        '1.3.132.0.31' => 192, // secp192k1
        '1.3.132.0.32' => 225, // secp224k1
        '1.3.132.0.33' => 224, // secp224r1, P-224
        '1.3.132.0.10' => 256, // secp256k1
        '1.3.132.0.34' => 384, // secp384r1, P-384
        '1.3.132.0.35' => 521, // secp521r1, P-521
        // SEC 2 binary curves
        '1.3.132.0.4' => 113, // sect113r1
        '1.3.132.0.5' => 113, // sect113r2
        '1.3.132.0.22' => 131, // sect131r1
        '1.3.132.0.23' => 131, // sect131r2
        '1.3.132.0.1' => 163, // sect163k1, K-163
        '1.3.132.0.2' => 162, // sect163r1
        '1.3.132.0.15' => 163, // sect163r2, B-163
        '1.3.132.0.24' => 193, // sect193r1
        '1.3.132.0.25' => 193, // sect193r2
        '1.3.132.0.26' => 232, // sect233k1, K-233
        '1.3.132.0.27' => 233, // sect233r1, B-233
        '1.3.132.0.3' => 238, // sect239k1
        '1.3.132.0.16' => 281, // sect283k1, K-283
        '1.3.132.0.17' => 282, // sect283r1, B-283
        '1.3.132.0.36' => 407, // sect409k1, K-409
        '1.3.132.0.37' => 409, // sect409r1, B-409
        '1.3.132.0.38' => 570, // sect571k1, K-571
        '1.3.132.0.39' => 570, // sect571r1, B-571
        // Brainpool
        '1.3.36.3.3.2.8.1.1.1' => 160, // brainpoolP160r1
        '1.3.36.3.3.2.8.1.1.2' => 160, // brainpoolP160t1
        '1.3.36.3.3.2.8.1.1.3' => 192, // brainpoolP192r1
        '1.3.36.3.3.2.8.1.1.4' => 192, // brainpoolP192t1
        '1.3.36.3.3.2.8.1.1.5' => 224, // brainpoolP224r1
        '1.3.36.3.3.2.8.1.1.6' => 224, // brainpoolP224t1
        '1.3.36.3.3.2.8.1.1.7' => 256, // brainpoolP256r1
        '1.3.36.3.3.2.8.1.1.8' => 256, // brainpoolP256t1
        '1.3.36.3.3.2.8.1.1.9' => 320, // brainpoolP320r1
        '1.3.36.3.3.2.8.1.1.10' => 320, // brainpoolP320t1
        '1.3.36.3.3.2.8.1.1.11' => 384, // brainpoolP384r1
        '1.3.36.3.3.2.8.1.1.12' => 384, // brainpoolP384t1
        '1.3.36.3.3.2.8.1.1.13' => 512, // brainpoolP512r1
        '1.3.36.3.3.2.8.1.1.14' => 512, // brainpoolP512t1
        // WAP WTLS
        '2.23.43.1.4.1' => 112, // wap-wsg-idm-ecid-wtls1
        '2.23.43.1.4.3' => 163, // wap-wsg-idm-ecid-wtls3
        '2.23.43.1.4.4' => 113, // wap-wsg-idm-ecid-wtls4
        '2.23.43.1.4.5' => 163, // wap-wsg-idm-ecid-wtls5
        '2.23.43.1.4.6' => 112, // wap-wsg-idm-ecid-wtls6
        '2.23.43.1.4.7' => 161, // wap-wsg-idm-ecid-wtls7
        '2.23.43.1.4.8' => 113, // wap-wsg-idm-ecid-wtls8
        '2.23.43.1.4.9' => 161, // wap-wsg-idm-ecid-wtls9
        '2.23.43.1.4.10' => 232, // wap-wsg-idm-ecid-wtls10
        '2.23.43.1.4.11' => 233, // wap-wsg-idm-ecid-wtls11
        '2.23.43.1.4.12' => 224, // wap-wsg-idm-ecid-wtls12
        // SM2
        '1.2.156.10197.1.301' => 256, // SM2
    ];

    /**
     * Whether the algorithm is one the caller accepts.
     *
     * A signature is only as good as its digest. Without this check MD5 is accepted, against which chosen prefix
     * collisions are practical, and the application has no way to say no.
     *
     * RSASSA-PSS names its digest in its parameters, not in its OID. With SHA-1 it is only allowed along with
     * sha1WithRSAEncryption, so that a set without SHA-1 refuses it under RSASSA-PSS too.
     *
     * @param list<string>|string[] $allowed Accepted algorithm OID's
     */
    public static function isAlgorithmAllowed(SignatureAlgorithmIdentifier $algo, array $allowed): bool
    {
        if ($algo instanceof RSASSAPSSAlgorithmIdentifier
            && $algo->hashAlgorithm()->oid() === AlgorithmIdentifier::OID_SHA1
            && ! in_array(AlgorithmIdentifier::OID_SHA1_WITH_RSA_ENCRYPTION, $allowed, true)) {
            return false;
        }
        return in_array($algo->oid(), $allowed, true);
    }

    /**
     * Why the key that made a signature is not worth verifying, null when it is.
     *
     * A signature proves nothing when anyone could have made it, however well OpenSSL verifies it:
     * - an RSA public exponent of 1 turns verification into the identity, so the padded digest of any content is
     *   a valid signature under that key. RFC 8017 section 3.1 requires an exponent of at least 3 that is coprime
     *   with the even lambda(n), so an even one has no matching private key. Such an exponent is always refused,
     *   whatever the floors;
     * - an RSA modulus below the floor can be factored;
     * - an EC key on a curve whose group order is below the floor gives way to a discrete logarithm computation:
     *   one on secp112r1 was solved in 2009. A curve this class has no size for is refused while the floor is set,
     *   since its strength cannot be compared with it.
     *
     * The key is decoded to be measured, so a key that does not decode makes this method throw. The caller turns it
     * into a refusal of the signature.
     *
     * @param int $minimumRSA Minimum modulus size in bits, zero to disable the check
     * @param int $minimumEC Minimum group order size in bits, zero to disable the check
     */
    public static function keyRefusal(PublicKeyInfo $pubkey_info, int $minimumRSA, int $minimumEC): ?string
    {
        $algo = $pubkey_info->algorithmIdentifier();
        switch ($algo->oid()) {
            case AlgorithmIdentifier::OID_RSA_ENCRYPTION:
            case AlgorithmIdentifier::OID_RSASSA_PSS_ENCRYPTION:
                $pubkey = RSAPublicKey::fromDER($pubkey_info->publicKeyData()->string());
                $exponent = BigInteger::of($pubkey->publicExponent());
                if ($exponent->isLessThan(3) || $exponent->remainder(2)->isZero()) {
                    return sprintf('RSA public exponent %s is not an odd number of at least 3.', (string) $exponent);
                }
                if ($minimumRSA === 0) {
                    return null;
                }
                $bits = BigInteger::of($pubkey->modulus())->getBitLength();
                if ($bits < $minimumRSA) {
                    return sprintf('RSA key size %d is below the minimum of %d bits.', $bits, $minimumRSA);
                }
                return null;
            case AlgorithmIdentifier::OID_EC_PUBLIC_KEY:
                if ($minimumEC === 0) {
                    return null;
                }
                $curve = $algo instanceof ECPublicKeyAlgorithmIdentifier ? $algo->namedCurve() : 'without a name';
                $bits = self::EC_CURVE_ORDER_BITS[$curve] ?? null;
                if ($bits === null) {
                    return sprintf(
                        'EC curve %s has no known key size to compare with the minimum of %d bits.',
                        $curve,
                        $minimumEC
                    );
                }
                if ($bits < $minimumEC) {
                    return sprintf(
                        'EC key size %d of curve %s is below the minimum of %d bits.',
                        $bits,
                        $curve,
                        $minimumEC
                    );
                }
                return null;
        }
        return null;
    }
}
