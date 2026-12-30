<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\Certificate;

use function in_array;
use function inet_pton;
use InvalidArgumentException;
use function mb_strlen;
use function mb_strtolower;
use function preg_match;
use SpomkyLabs\Pki\X501\ASN1\AttributeType;
use SpomkyLabs\Pki\X509\GeneralName\DNSName;
use SpomkyLabs\Pki\X509\GeneralName\GeneralName;
use SpomkyLabs\Pki\X509\GeneralName\IPv4Address;
use SpomkyLabs\Pki\X509\GeneralName\IPv6Address;
use SpomkyLabs\Pki\X509\GeneralName\OtherName;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strpos;
use function substr;
use function substr_count;

/**
 * Checks that a certificate identifies the host a client connects to.
 *
 * The rules are those of RFC 9525. A host name is a DNS-ID: it is matched against the dNSName entries of the subject
 * alternative name extension, label by label and without regard to ASCII case. A wildcard is honoured only as the
 * whole left-most label, it stands for exactly one label, and at least two labels must follow it. An IP address is an
 * IP-ID: it is matched octet for octet against the iPAddress entries, never against a dNSName. The common name of the
 * subject is not consulted, unless the legacy fallback is enabled.
 *
 * No public suffix list is applied: "*.co.uk" matches "example.co.uk", as RFC 9525 section 7.1 leaves this check out.
 *
 * @see https://www.rfc-editor.org/rfc/rfc9525#section-6
 */
final class HostNameMatcher
{
    /**
     * Longest host name, without its trailing dot.
     *
     * @var int
     */
    private const MAX_HOST_NAME_LENGTH = 253;

    /**
     * Labels of letters, digits, hyphens and underscores, at most 63 characters long, neither starting nor ending with
     * a hyphen.
     *
     * @var string
     */
    private const HOST_NAME = '/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?'
        . '(?:\.[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?)*$/D';

    /**
     * A last label that a URL parser reads as a number, making the whole name an IPv4 address in its eyes. No top-level
     * domain is numeric (RFC 1123 section 2.1).
     *
     * @var string
     */
    private const NUMERIC_LAST_LABEL = '/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)$/D';

    /**
     * The otherName form of an SRV-ID (RFC 4985).
     *
     * @var string
     */
    private const OID_SRV_NAME = '1.3.6.1.5.5.7.8.7';

    private bool $legacyCommonNameFallback = false;

    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    /**
     * Get self with the common name fallback of RFC 6125 section 6.4.4 enabled or disabled; it is disabled by default.
     *
     * A host name is then also matched against the common names of the subject, when the subject alternative name
     * extension presents no dNSName, iPAddress, uniformResourceIdentifier nor SRV name. RFC 9525 removed this fallback:
     * only enable it for certificates issued before the extension was required.
     *
     * A common name is read as text in its string type, and only one that has the syntax of a host name of two labels
     * or more is matched: the common names that PathValidationConfig::withCommonNameHostsConstrained(true) checks
     * against the name constraints, and no other. A single-label name such as "localhost" is never matched this way.
     */
    public function withLegacyCommonNameFallback(bool $flag): self
    {
        $obj = clone $this;
        $obj->legacyCommonNameFallback = $flag;
        return $obj;
    }

    /**
     * Whether the certificate identifies the host.
     *
     * One trailing dot is ignored, on the host as on the names of the certificate. An internationalized host name must
     * be given in its ASCII form, as idn_to_ascii() returns it: A-labels are compared, U-labels never are.
     *
     * @param string $host Host name, or IPv4 or IPv6 address without brackets
     *
     * @throws InvalidArgumentException If the host is neither a host name nor an IP address.
     */
    public function matches(Certificate $certificate, string $host): bool
    {
        if ($host === '' || preg_match('/[^\x21-\x7e]/', $host) === 1) {
            throw new InvalidArgumentException(
                preg_match('/[\x80-\xff]/', $host) === 1
                    ? 'An internationalized host name must be given in its ASCII form.'
                    : 'The host must be a host name or an IP address.'
            );
        }
        $extensions = $certificate->tbsCertificate()
            ->extensions();
        $names = $extensions->hasSubjectAlternativeName() ? $extensions->subjectAlternativeName()
            ->names()
            ->all() : [];
        $octets = inet_pton($host);
        if ($octets !== false) {
            $address = mb_strlen($octets, '8bit') === 4 ? IPv4Address::create($host) : IPv6Address::create($host);

            return self::matchesAddress($names, $address);
        }
        $host = self::fold($host);
        if (mb_strlen($host, '8bit') > self::MAX_HOST_NAME_LENGTH || preg_match(self::HOST_NAME, $host) !== 1
            || preg_match(self::NUMERIC_LAST_LABEL, $host) === 1) {
            throw new InvalidArgumentException('The host must be a host name or an IP address.');
        }
        foreach ($names as $name) {
            if ($name instanceof DNSName && self::matchesDNSName($name->name(), $host)) {
                return true;
            }
        }

        return $this->legacyCommonNameFallback && ! self::presentsIdentifier($names)
            && self::matchesCommonName($certificate, $host);
    }

    /**
     * @param GeneralName[] $names
     */
    private static function matchesAddress(array $names, GeneralName $address): bool
    {
        foreach ($names as $name) {
            if ($name->equals($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match a presented name, possibly a wildcard, against a host name already folded and checked.
     */
    private static function matchesDNSName(string $presented, string $host): bool
    {
        $presented = self::fold($presented);
        if ($presented === $host) {
            return true;
        }
        if (! str_starts_with($presented, '*.')) {
            return false;
        }
        $suffix = substr($presented, 1);
        $dot = strpos($host, '.');

        return $dot !== false && substr_count($suffix, '.') >= 2 && substr($host, $dot) === $suffix;
    }

    private static function matchesCommonName(Certificate $certificate, string $host): bool
    {
        foreach ($certificate->tbsCertificate()->subject()->all() as $rdn) {
            foreach ($rdn->allOf(AttributeType::OID_COMMON_NAME) as $commonName) {
                $text = CommonNameHost::text($commonName);
                $presented = $text === null || str_contains($text, "\0") ? null : CommonNameHost::host($text);
                if ($presented !== null && self::matchesDNSName($presented, $host)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the subject alternative names hold an identifier that rules the common name out (RFC 6125 section 6.4.4).
     *
     * @param GeneralName[] $names
     */
    private static function presentsIdentifier(array $names): bool
    {
        foreach ($names as $name) {
            if (in_array(
                $name->tag(),
                [GeneralName::TAG_DNS_NAME, GeneralName::TAG_IP_ADDRESS, GeneralName::TAG_URI],
                true
            ) || ($name instanceof OtherName && $name->type() === self::OID_SRV_NAME)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop one trailing dot and fold ASCII letters to lower case.
     */
    private static function fold(string $name): string
    {
        return mb_strtolower(str_ends_with($name, '.') ? substr($name, 0, -1) : $name, '8bit');
    }
}
