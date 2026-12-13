<?php

declare(strict_types=1);

namespace OTPHP;

use function array_key_exists;
use function count;
use Exception;
use function in_array;
use function is_int;
use function is_string;
use function ltrim;
use function ord;
use OTPHP\Exception\InvalidLabelException;
use OTPHP\Exception\InvalidParameterException;
use OTPHP\Exception\ParameterNotFoundException;
use OTPHP\Exception\SecretDecodingException;
use ParagonIE\ConstantTime\Base32;
use function sprintf;
use const STR_PAD_LEFT;
use function strlen;

/**
 * @readonly
 */
abstract class OTP implements OTPInterface
{
    private const DEFAULT_SECRET_SIZE = 64;

    /**
     * Minimum digest size, in bytes, required by the RFC 4226 dynamic truncation.
     *
     * The truncation reads four bytes starting at an offset taken from the low
     * nibble of the last digest byte, i.e. an offset in the range [0, 15]. It
     * therefore reads up to index "offset + 3" = 18 and needs at least 19 bytes.
     * A shorter digest (e.g. MD5, 16 bytes) makes the truncation read past the
     * end of the hash, collapsing the output to a small, secret-independent set
     * of values. Such algorithms are also outside RFC 4226/6238 and are not
     * interoperable with authenticator apps. See {@see self::generateOTP()}.
     */
    private const MINIMUM_DIGEST_SIZE = 19;

    /**
     * @var array<non-empty-string, mixed>
     */
    private array $parameters = [];

    /**
     * @var non-empty-string|null
     */
    private null|string $issuer = null;

    /**
     * @var non-empty-string|null
     */
    private null|string $label = null;

    private bool $issuer_included_as_parameter = true;

    /**
     * @param non-empty-string $secret
     */
    protected function __construct(string $secret)
    {
        $this->setSecret($secret);
    }

    public function getQrCodeUri(string $uri, string $placeholder): string
    {
        $provisioning_uri = urlencode($this->getProvisioningUri());

        return str_replace($placeholder, $provisioning_uri, $uri);
    }

    /**
     * @param 0|positive-int $input
     */
    public function at(int $input): string
    {
        return $this->generateOTP($input);
    }

    /**
     * @return array<non-empty-string, mixed>
     */
    public function getParameters(): array
    {
        $parameters = $this->parameters;

        if ($this->getIssuer() !== null && $this->isIssuerIncludedAsParameter()) {
            $parameters['issuer'] = $this->getIssuer();
        }

        return $parameters;
    }

    public function getSecret(): string
    {
        $value = $this->getParameter('secret');
        (is_string($value) && $value !== '') || throw new InvalidParameterException(
            'Invalid "secret" parameter.',
            'secret',
            $value
        );

        return $value;
    }

    public function getLabel(): null|string
    {
        return $this->label;
    }

    public function setLabel(string $label): void
    {
        $this->setParameter('label', $label);
    }

    public function withLabel(string $label): static
    {
        $otp = clone $this;
        $otp->setParameter('label', $label);

        return $otp;
    }

    public function getIssuer(): null|string
    {
        return $this->issuer;
    }

    public function setIssuer(string $issuer): void
    {
        $this->setParameter('issuer', $issuer);
    }

    public function withIssuer(string $issuer): static
    {
        $otp = clone $this;
        $otp->setParameter('issuer', $issuer);

        return $otp;
    }

    public function isIssuerIncludedAsParameter(): bool
    {
        return $this->issuer_included_as_parameter;
    }

    public function setIssuerIncludedAsParameter(bool $issuer_included_as_parameter): void
    {
        $this->issuer_included_as_parameter = $issuer_included_as_parameter;
    }

    public function withIssuerIncludedAsParameter(bool $issuer_included_as_parameter): static
    {
        $otp = clone $this;
        $otp->issuer_included_as_parameter = $issuer_included_as_parameter;

        return $otp;
    }

    public function getDigits(): int
    {
        $value = $this->getParameter('digits');
        (is_int($value) && $value >= 1 && $value <= self::MAX_DIGITS) || throw new InvalidParameterException(
            'Invalid "digits" parameter.',
            'digits',
            $value
        );

        return $value;
    }

    public function getDigest(): string
    {
        $value = $this->getParameter('algorithm');
        (is_string($value) && $value !== '') || throw new InvalidParameterException(
            'Invalid "algorithm" parameter.',
            'algorithm',
            $value
        );

        return $value;
    }

    public function hasParameter(string $parameter): bool
    {
        return array_key_exists($parameter, $this->parameters);
    }

    public function getParameter(string $parameter): mixed
    {
        if ($this->hasParameter($parameter)) {
            return $this->parameters[$parameter];
        }

        throw new ParameterNotFoundException(sprintf('Parameter "%s" does not exist', $parameter), $parameter);
    }

    public function setParameter(string $parameter, mixed $value): void
    {
        $map = $this->getParameterMap();

        if (array_key_exists($parameter, $map)) {
            $callback = $map[$parameter];
            $value = $callback($value);
        }

        if (in_array($parameter, ['label', 'issuer'], true)) {
            $this->{$parameter} = $value;
        } else {
            $this->parameters[$parameter] = $value;
        }
    }

    public function withParameter(string $parameter, mixed $value): static
    {
        $otp = clone $this;
        $otp->setParameter($parameter, $value);

        return $otp;
    }

    public function setSecret(string $secret): void
    {
        $this->setParameter('secret', $secret);
    }

    public function withSecret(string $secret): static
    {
        $otp = clone $this;
        $otp->setParameter('secret', $secret);

        return $otp;
    }

    public function setDigits(int $digits): void
    {
        $this->setParameter('digits', $digits);
    }

    public function withDigits(int $digits): static
    {
        $otp = clone $this;
        $otp->setParameter('digits', $digits);

        return $otp;
    }

    public function setDigest(string $digest): void
    {
        $this->setParameter('algorithm', $digest);
    }

    public function withDigest(string $digest): static
    {
        $otp = clone $this;
        $otp->setParameter('algorithm', $digest);

        return $otp;
    }

    /**
     * @param positive-int|null $secretSize
     *
     * @return non-empty-string
     */
    final protected static function generateSecret(?int $secretSize = null): string
    {
        $secretSize ??= self::DEFAULT_SECRET_SIZE;
        $secretSize > 0 || throw new InvalidParameterException(
            'Secret size must be at least 1.',
            'secretSize',
            $secretSize
        );

        return Base32::encodeUpper(random_bytes($secretSize));
    }

    /**
     * The OTP at the specified input.
     *
     * @param 0|positive-int $input
     *
     * @return non-empty-string
     */
    protected function generateOTP(int $input): string
    {
        // RFC 4226 counters are unsigned: pack() would encode a negative input as its two's complement, a counter above
        // PHP_INT_MAX, instead of failing.
        $input >= 0 || throw new InvalidParameterException('The input must be at least 0.', 'input', $input);
        // The counter is 8 bytes, big-endian. pack('J') throws on 32-bit PHP, so each half is packed with 'N', which keeps
        // the low 32 bits of its value; on 32-bit PHP, $input >> 32 is 0.
        $hash = hash_hmac($this->getDigest(), pack('NN', $input >> 32, $input), $this->getDecodedSecret(), true);

        $offset = ord($hash[strlen($hash) - 1]) & 0xF;
        $code = (ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF);
        // $code fits in 31 bits, so it is below 10^10 and the modulo changes nothing from 10 digits on. Skipping it keeps
        // 10 ** 10, a float on 32-bit PHP, out of the modulo, which truncated it to 10^10 mod 2^32 and corrupted the code.
        $digits = $this->getDigits();
        $otp = $digits >= 10 ? $code : $code % (10 ** $digits);

        return str_pad((string) $otp, $digits, '0', STR_PAD_LEFT);
    }

    /**
     * @param array<non-empty-string, mixed> $options
     */
    protected function filterOptions(array &$options): void
    {
        foreach ([
            'algorithm' => 'sha1',
            'period' => 30,
            'digits' => 6,
        ] as $key => $default) {
            if (isset($options[$key]) && $default === $options[$key]) {
                unset($options[$key]);
            }
        }

        ksort($options);
    }

    /**
     * @param non-empty-string $type
     * @param array<non-empty-string, mixed> $options
     *
     * @return non-empty-string
     */
    protected function generateURI(string $type, array $options): string
    {
        $options = [...$options, ...$this->getParameters()];
        $this->filterOptions($options);
        $params = str_replace(['+', '%7E'], ['%20', '~'], http_build_query($options, '', '&'));

        return sprintf('otpauth://%s/%s?%s', $type, rawurlencode($this->buildProvisioningUriLabel()), $params);
    }

    /**
     * @param non-empty-string $safe
     * @param non-empty-string $user
     */
    protected function compareOTP(string $safe, string $user): bool
    {
        return hash_equals($safe, $user);
    }

    /**
     * @return array<non-empty-string, callable>
     */
    protected function getParameterMap(): array
    {
        return [
            'label' => function (string $value): string {
                $value !== '' || throw new InvalidLabelException('Label must not be empty.', 'label', $value);
                $this->validateLabel($value);

                return $value;
            },
            'secret' => static function (string $value): string {
                $value = strtoupper(trim($value, '='));
                $value !== '' || throw new InvalidParameterException('Secret must not be empty.', 'secret', $value);

                return $value;
            },
            'algorithm' => static function (string $value): string {
                $value = strtolower($value);
                in_array($value, hash_hmac_algos(), true) || throw new InvalidParameterException(
                    sprintf('The "%s" digest is not supported.', $value),
                    'algorithm',
                    $value
                );
                $size = strlen(hash($value, '', true));
                $size >= self::MINIMUM_DIGEST_SIZE || throw new InvalidParameterException(
                    sprintf(
                        'The "%s" digest produces a %d-byte hash which is too short for the RFC 4226 dynamic truncation; at least %d bytes are required.',
                        $value,
                        $size,
                        self::MINIMUM_DIGEST_SIZE
                    ),
                    'algorithm',
                    $value
                );

                return $value;
            },
            'digits' => static function (mixed $value): int {
                $value = self::toInt('digits', $value);
                ($value >= 1 && $value <= self::MAX_DIGITS) || throw new InvalidParameterException(
                    sprintf('Digits must be between 1 and %d.', self::MAX_DIGITS),
                    'digits',
                    $value
                );

                return $value;
            },
            'issuer' => function (string $value): string {
                $value !== '' || throw new InvalidLabelException('Issuer must not be empty.', 'issuer', $value);
                $this->hasColon($value) === false || throw new InvalidLabelException(
                    'Issuer must not contain a colon.',
                    'issuer',
                    $value
                );

                return $value;
            },
        ];
    }

    /**
     * Converts the value of a numeric parameter (digits, period, epoch, counter) to an integer.
     *
     * The typed setters pass an int, a provisioning URI passes a string. A string is accepted when it holds a decimal
     * integer that fits in an int, possibly signed, zero-padded or surrounded by whitespace. A plain (int) cast would
     * turn the array of "digits[]=8" into 1, drop the trailing characters of "8abc" or "6.9" and saturate "1e30" to
     * PHP_INT_MAX, so a malformed value would pass the range checks as another value.
     */
    final protected static function toInt(string $parameter, mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        // One quantifier matches the digits and the zero padding is stripped afterwards: with "0*(\d+)", the regex
        // engine tries every split of a run of zeros, which takes a time quadratic in the length of the value.
        if (is_string($value) && preg_match('/^\s*([+-]?)(\d+)\s*$/', $value, $matches) === 1) {
            $digits = ltrim($matches[2], '0');
            $integer = $digits === '' ? '0' : ($matches[1] === '-' ? '-' : '') . $digits;
            if ((string) (int) $integer === $integer) {
                return (int) $integer;
            }
        }

        throw new InvalidParameterException(
            sprintf('The "%s" parameter must be an integer.', $parameter),
            $parameter,
            $value
        );
    }

    /**
     * @return non-empty-string
     */
    private function getDecodedSecret(): string
    {
        try {
            $decoded = Base32::decodeUpper($this->getSecret());
        } catch (Exception) {
            throw new SecretDecodingException('Unable to decode the secret. Is it correctly base32 encoded?');
        }
        $decoded !== '' || throw new SecretDecodingException('The decoded secret must not be empty.');

        return $decoded;
    }

    /**
     * @return non-empty-string
     */
    private function buildProvisioningUriLabel(): string
    {
        $issuer = $this->getIssuer();
        $label = $this->getLabel();

        return match (true) {
            $issuer === null && $label === null => throw new InvalidLabelException(
                'The label is not set. Either label or issuer must be set.',
                'label'
            ),
            // A label in issuer:account form names its issuer already; prefixing another one would add a second colon
            $issuer !== null && $label !== null && $this->hasColon($label) => throw new InvalidLabelException(
                'Label must not contain a colon when an issuer is set.',
                'label',
                $label
            ),
            $issuer !== null && $label !== null => $issuer . ':' . $label,
            $issuer !== null => $issuer,
            default => $label,
        };
    }

    /**
     * Validates a label according to Google Authenticator spec:
     * label = accountname / issuer (":" / "%3A") *"%20" accountname
     * Neither issuer nor account name may themselves contain a colon.
     *
     * Valid examples:
     * - alice@gmail.com
     * - Provider1:Alice%20Smith
     * - Big%20Corporation%3A%20alice%40bigco.com
     *
     * @param non-empty-string $value
     */
    private function validateLabel(string $value): void
    {
        // Check for colon separators (literal or URL-encoded)
        $hasLiteralColon = str_contains($value, ':');
        $hasEncodedColon = str_contains($value, '%3A') || str_contains($value, '%3a');

        if (! $hasLiteralColon && ! $hasEncodedColon) {
            // Simple label (account name only) - no colons allowed anywhere
            return;
        }

        // Label contains a separator - validate issuer:account format
        // Split by literal or encoded colon
        $parts = match (true) {
            $hasLiteralColon => explode(':', $value, 2),
            default => preg_split('/%3[Aa]/', $value, 2),
        };

        if ($parts === false || count($parts) !== 2) {
            throw new InvalidLabelException('Label must not contain a colon.', 'label', $value);
        }

        [$issuerPart, $accountPart] = $parts;

        // Neither part may be empty: issuer ":" *"%20" accountname, so the account name is what follows the spaces
        if ($issuerPart === '' || $accountPart === '' || preg_replace('/^(?:%20)+/', '', $accountPart) === '') {
            throw new InvalidLabelException(
                'Neither issuer nor account name in label may be empty.',
                'label',
                $value
            );
        }

        // Validate that neither part contains additional colons. The optional leading *"%20" of the account name
        // holds no colon, so the account part is checked as is: trimming it would also strip the "%" of a "%3A".
        if ($this->hasColon($issuerPart) || $this->hasColon($accountPart)) {
            throw new InvalidLabelException(
                'Neither issuer nor account name in label may contain a colon.',
                'label',
                $value
            );
        }
    }

    /**
     * @param non-empty-string $value
     */
    private function hasColon(string $value): bool
    {
        $colons = [':', '%3A', '%3a'];
        foreach ($colons as $colon) {
            if (str_contains($value, $colon)) {
                return true;
            }
        }

        return false;
    }
}
