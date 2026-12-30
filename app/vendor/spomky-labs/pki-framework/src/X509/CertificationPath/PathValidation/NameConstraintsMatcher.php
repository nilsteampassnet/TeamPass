<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X509\CertificationPath\PathValidation;

use function count;
use function in_array;
use function mb_strlen;
use function mb_strtolower;
use function preg_match;
use function sort;
use const SORT_STRING;
use SpomkyLabs\Pki\X501\ASN1\RDN;
use SpomkyLabs\Pki\X501\StringPrep\SpaceHandlingDeprecation;
use SpomkyLabs\Pki\X509\Certificate\Extension\NameConstraints\GeneralSubtree;
use SpomkyLabs\Pki\X509\CertificationPath\Exception\PathValidationException;
use SpomkyLabs\Pki\X509\GeneralName\DirectoryName;
use SpomkyLabs\Pki\X509\GeneralName\GeneralName;
use SpomkyLabs\Pki\X509\GeneralName\IPAddress;
use function strpos;
use WeakMap;

/**
 * Matches general names against the subtrees of a 'Name Constraints' certificate extension.
 *
 * Only the name forms for which RFC 5280 defines matching rules are supported. Constraints of any other form, as well
 * as constraints using the `minimum` and `maximum` fields, cannot be evaluated and are therefore rejected rather than
 * silently ignored.
 *
 * @see https://tools.ietf.org/html/rfc5280#section-4.2.1.10
 */
final class NameConstraintsMatcher
{
    /**
     * General name types for which a matching rule is implemented.
     *
     * @var list<int>
     */
    private const SUPPORTED_TAGS = [
        GeneralName::TAG_RFC822_NAME,
        GeneralName::TAG_DNS_NAME,
        GeneralName::TAG_DIRECTORY_NAME,
        GeneralName::TAG_URI,
        GeneralName::TAG_IP_ADDRESS,
    ];

    /**
     * The comparison key of each RDN compared so far, or false for an RDN whose attributes do not all have one.
     *
     * A directoryName is compared with every directoryName subtree in force, and comparing two RDNs prepares the
     * strings of both. Keeping the key of each RDN prepares an attribute once, rather than once per comparison. The
     * map lets go of an RDN as soon as nothing else holds it.
     *
     * @var null|WeakMap<RDN, false|string>
     */
    private static ?WeakMap $rdnKeys = null;

    /**
     * Assert that every subtree of the set can be evaluated.
     *
     * @throws PathValidationException If a subtree uses an unsupported name form or a non-default range.
     */
    public static function assertSupported(GeneralSubtree $subtree): void
    {
        $base = $subtree->base();
        if (! in_array($base->tag(), self::SUPPORTED_TAGS, true)) {
            throw new PathValidationException(
                'Name constraint of type ' . $base->tag() . ' is not supported.'
            );
        }
        // RFC 5280 4.2.1.10: within this profile, the minimum field is always zero and the maximum field is absent.
        if ($subtree->getMin() !== 0 || $subtree->getMax() !== null) {
            throw new PathValidationException('Name constraint with minimum or maximum is not supported.');
        }
    }

    /**
     * Whether the given name falls within the subtree.
     *
     * The name and the subtree base are expected to be of the same type.
     *
     * @throws PathValidationException If the name cannot be evaluated against the constraint.
     */
    public static function matches(GeneralSubtree $subtree, GeneralName $name): bool
    {
        self::assertSupported($subtree);
        $base = $subtree->base();
        if ($base->tag() !== $name->tag()) {
            return false;
        }
        return match ($base->tag()) {
            GeneralName::TAG_RFC822_NAME => self::matchesEmail($base->string(), $name->string()),
            GeneralName::TAG_DNS_NAME => self::matchesDNS($base->string(), $name->string()),
            GeneralName::TAG_DIRECTORY_NAME => self::matchesDirectoryName($base, $name),
            GeneralName::TAG_URI => self::matchesURI($base->string(), $name->string()),
            GeneralName::TAG_IP_ADDRESS => self::matchesIPAddress($base, $name),
            default => throw new PathValidationException(
                'Name constraint of type ' . $base->tag() . ' is not supported.'
            ),
        };
    }

    /**
     * Whether some name that the given name stands for falls within the subtree.
     *
     * This is what an excluded subtree asks, where matches() answers for a permitted one. The two differ for a dNSName
     * holding a wildcard, which a TLS client accepts for every host its pattern covers: "*.example.com" is not within
     * "bank.example.com", yet it stands for bank.example.com, so an exclusion of that host has to catch it.
     *
     * @throws PathValidationException If the name cannot be evaluated against the constraint.
     */
    public static function intersects(GeneralSubtree $subtree, GeneralName $name): bool
    {
        $base = $subtree->base();
        if ($base->tag() !== GeneralName::TAG_DNS_NAME || $name->tag() !== GeneralName::TAG_DNS_NAME
            || ! str_contains($name->string(), '*')) {
            return self::matches($subtree, $name);
        }
        self::assertSupported($subtree);

        return self::intersectsDNS($base->string(), $name->string());
    }

    /**
     * A host name that this matcher is able to compare byte for byte.
     *
     * Letters, digits, hyphen, underscore and the wildcard label, in non-empty labels, with no trailing dot. Anything
     * else has a spelling this comparison would miss, so it is refused rather than let through.
     *
     * @var string
     */
    private const HOST_SYNTAX = '/^[A-Za-z0-9_*](?:[A-Za-z0-9_*-]*[A-Za-z0-9_*])?'
        . '(?:\.[A-Za-z0-9_*](?:[A-Za-z0-9_*-]*[A-Za-z0-9_*])?)*$/';

    /**
     * Match a domain name against a dNSName constraint.
     *
     * A constraint matches the host itself and any host below it. A constraint starting with a dot matches subdomains
     * only.
     */
    private static function matchesDNS(string $base, string $name): bool
    {
        // an empty constraint matches every name of the type
        if ($base === '') {
            return true;
        }
        $base = self::assertBaseHost($base, 'dNSName constraint');
        $name = self::assertHost($name, 'dNSName');
        if (str_starts_with($base, '.')) {
            return str_ends_with($name, $base);
        }
        return $name === $base || str_ends_with($name, '.' . $base);
    }

    /**
     * Whether a dNSName holding a wildcard covers a host within a dNSName constraint.
     *
     * A "*" stands for any run of characters inside its label, never for a dot: RFC 6125 section 6.4.3 lets a client
     * match "*.example.com" with foo.example.com but not with bar.foo.example.com, and match "b*z" with buzz, which
     * OpenSSL and PHP's stream wrapper both do. The name covers a host within the constraint when each label of the
     * constraint, from the right, is covered by the label of the name in the same place.
     */
    private static function intersectsDNS(string $base, string $name): bool
    {
        if ($base === '') {
            return true;
        }
        $base = self::assertBaseHost($base, 'dNSName constraint');
        $name = self::assertHost($name, 'dNSName');
        $below = str_starts_with($base, '.');
        $baseLabels = array_reverse(explode('.', $below ? substr($base, 1) : $base));
        $nameLabels = array_reverse(explode('.', $name));
        // a constraint starting with a dot covers the hosts below it, so the name needs one label more
        if (count($nameLabels) < count($baseLabels) + ($below ? 1 : 0)) {
            return false;
        }
        foreach ($baseLabels as $i => $label) {
            if (! self::labelCovers($nameLabels[$i], $label)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a label, a "*" in it standing for any run of characters, covers another label.
     *
     * Only what comes before the first "*" and after the last one is checked. That can only make the pattern cover
     * more labels, never fewer, and it takes no backtracking.
     */
    private static function labelCovers(string $pattern, string $label): bool
    {
        $first = strpos($pattern, '*');
        if ($first === false) {
            return $pattern === $label;
        }
        $prefix = substr($pattern, 0, $first);
        $suffix = substr($pattern, (int) strrpos($pattern, '*') + 1);

        return mb_strlen($label, '8bit') >= mb_strlen($prefix, '8bit') + mb_strlen($suffix, '8bit')
            && str_starts_with($label, $prefix)
            && str_ends_with($label, $suffix);
    }

    /**
     * Match a mailbox against an rfc822Name constraint.
     *
     * The constraint is either a complete mailbox, a host name matching every mailbox on that host, or a name starting
     * with a dot matching every mailbox below that domain.
     */
    private static function matchesEmail(string $base, string $name): bool
    {
        if ($base === '') {
            return true;
        }
        $namePos = strrpos($name, '@');
        if ($namePos === false) {
            return false;
        }
        $nameLocal = substr($name, 0, $namePos);
        $nameHost = self::assertHost(substr($name, $namePos + 1), 'rfc822Name host');
        $basePos = strrpos($base, '@');
        // complete mailbox: the local part is case sensitive, the host part is not
        if ($basePos !== false) {
            return substr($base, 0, $basePos) === $nameLocal
                && self::assertHost(substr($base, $basePos + 1), 'rfc822Name constraint host') === $nameHost;
        }
        $base = self::assertBaseHost($base, 'rfc822Name constraint');
        if (str_starts_with($base, '.')) {
            return str_ends_with($nameHost, $base);
        }
        return $nameHost === $base;
    }

    /**
     * Match a URI against a uniformResourceIdentifier constraint.
     *
     * The constraint applies to the host part of the authority component.
     *
     * @throws PathValidationException If the URI has no host that can be compared, in which case RFC 5280 mandates a
     * rejection.
     */
    private static function matchesURI(string $base, string $name): bool
    {
        $host = self::assertHost(self::uriHost($name), 'URI host');
        if ($base === '') {
            return true;
        }
        $base = self::assertBaseHost($base, 'uniformResourceIdentifier constraint');
        if (str_starts_with($base, '.')) {
            return str_ends_with($host, $base);
        }
        return $host === $base;
    }

    /**
     * The start of a URI that has an authority: a scheme, "://", then the authority, which ends at the first "/", "?"
     * or "#" (RFC 3986 sections 3.1 and 3.2).
     *
     * @var string
     */
    private const URI_AUTHORITY = '/^[A-Za-z][A-Za-z0-9+.\-]*:\/\/([^\/?#]*)/';

    /**
     * The host and the optional port of an authority, the port being digits only (RFC 3986 section 3.2.3).
     *
     * @var string
     */
    private const URI_HOST_PORT = '/^([^:]*)(?::[0-9]*)?$/';

    /**
     * A host that a URL parser reads as an IPv4 address: the WHATWG URL standard does so whenever the last label is a
     * number, decimal or hexadecimal, as in "10.1.2.3", "127.1", "0x7f.1" or "2130706433".
     *
     * @var string
     */
    private const IPV4_HOST = '/(?:^|\.)(?:[0-9]+|0[xX][0-9A-Fa-f]*)$/';

    /**
     * Extract the host of a URI's authority component.
     *
     * parse_url() is not used. It follows neither RFC 3986 nor the WHATWG URL standard that consumers of these names
     * implement, and a name matched on one host and resolved on another defeats the constraint entirely. A URI is
     * therefore read the way RFC 3986 writes it, and refused wherever the parsers part ways:
     *
     * - the scheme starts the string and "//" follows its colon. WHATWG needs no "//" after a special scheme, so it
     *   reads "https:evil.example.com://good.tld/" as a URI on evil.example.com;
     * - a backslash is refused anywhere. RFC 3986 has none, WHATWG reads it as a "/" for the special schemes only, and
     *   parse_url() never ends the authority at it, so no reading agrees with every parser;
     * - the userinfo holds no "@", and the port is digits only;
     * - RFC 5280 section 4.2.1.10 rejects a URI whose host is an IP address. A bracketed literal is one, and so is,
     *   to a WHATWG parser, any host whose last label is a number.
     *
     * @throws PathValidationException If the URI has no host that every parser reads alike.
     */
    private static function uriHost(string $uri): string
    {
        if (preg_match(self::URI_AUTHORITY, $uri, $match) !== 1) {
            throw new PathValidationException(
                "URI '{$uri}' has no authority and cannot be matched against a name constraint."
            );
        }
        $userinfo = explode('@', $match[1]);
        $hostPort = $userinfo[count($userinfo) - 1];
        if (str_starts_with($hostPort, '[')) {
            throw new PathValidationException(
                "URI '{$uri}' names its host by an IP address and cannot be matched against a name constraint."
            );
        }
        if (str_contains($uri, '\\') || count($userinfo) > 2
            || preg_match(self::URI_HOST_PORT, $hostPort, $host) !== 1) {
            throw new PathValidationException(
                "URI '{$uri}' is not read alike by every URL parser and cannot be matched against a name constraint."
            );
        }
        if (preg_match(self::IPV4_HOST, $host[1]) === 1) {
            throw new PathValidationException(
                "URI '{$uri}' names its host by an IP address and cannot be matched against a name constraint."
            );
        }

        return $host[1];
    }

    /**
     * Assert that a host name has a spelling this matcher can compare, and return it folded to lower case.
     *
     * @throws PathValidationException If the name has any other spelling.
     */
    private static function assertHost(string $host, string $what): string
    {
        // no DNS name is longer, and a host is compared once per subtree: its length must not multiply that cost
        if ($host === '' || mb_strlen($host, '8bit') > GeneralName::MAX_DNS_NAME_LENGTH
            || preg_match(self::HOST_SYNTAX, $host) !== 1) {
            throw new PathValidationException(
                "{$what} '{$host}' is not a host name that can be matched against a name constraint."
            );
        }

        return mb_strtolower($host, '8bit');
    }

    /**
     * Assert the same of a constraint base, which may additionally start with a dot to mean "below this domain".
     *
     * @throws PathValidationException If the base has any other spelling.
     */
    private static function assertBaseHost(string $base, string $what): string
    {
        if (str_starts_with($base, '.')) {
            return '.' . self::assertHost(substr($base, 1), $what);
        }

        return self::assertHost($base, $what);
    }

    /**
     * Match a distinguished name against a directoryName constraint.
     *
     * The constraint matches whenever it is a prefix of the name, an empty constraint therefore matching every name.
     */
    private static function matchesDirectoryName(GeneralName $base, GeneralName $name): bool
    {
        if (! $base instanceof DirectoryName || ! $name instanceof DirectoryName) {
            return false;
        }
        $baseRDNs = $base->dn()
            ->all();
        $nameRDNs = $name->dn()
            ->all();
        if (count($baseRDNs) > count($nameRDNs)) {
            return false;
        }

        return SpaceHandlingDeprecation::deferUntilEqual(static function () use ($baseRDNs, $nameRDNs): bool {
            foreach ($baseRDNs as $i => $rdn) {
                if (! self::rdnEquals($rdn, $nameRDNs[$i])) {
                    return false;
                }
            }
            return true;
        });
    }

    /**
     * Whether two RDNs are equal, as RDN::equals() tells, from keys prepared once per RDN.
     */
    private static function rdnEquals(RDN $base, RDN $name): bool
    {
        if (count($base) !== count($name)) {
            return false;
        }
        $baseKey = self::rdnKey($base);
        $nameKey = self::rdnKey($name);
        if ($baseKey === false || $nameKey === false) {
            return $base->equals($name);
        }
        if ($baseKey !== $nameKey) {
            return false;
        }
        $strictKey = $base->strictComparisonKey();
        if ($strictKey !== null && $strictKey !== $name->strictComparisonKey()) {
            SpaceHandlingDeprecation::trigger();
        }

        return true;
    }

    /**
     * Get a key that two RDNs share exactly when they are equal, or false if an attribute has no key.
     *
     * Two attributes are equal exactly when their comparison keys are identical. An RDN is a set, so the keys of its
     * attributes are sorted before they are joined, each behind its length so that two sets never join into the same
     * string.
     */
    private static function rdnKey(RDN $rdn): false|string
    {
        self::$rdnKeys ??= new WeakMap();
        if (! isset(self::$rdnKeys[$rdn])) {
            $keys = [];
            foreach ($rdn->all() as $attribute) {
                $key = $attribute->comparisonKey();
                if ($key === null) {
                    return self::$rdnKeys[$rdn] = false;
                }
                $keys[] = $key;
            }
            sort($keys, SORT_STRING);
            $joined = '';
            foreach ($keys as $key) {
                $joined .= mb_strlen($key, '8bit') . ':' . $key;
            }
            self::$rdnKeys[$rdn] = $joined;
        }

        return self::$rdnKeys[$rdn];
    }

    /**
     * Match an IP address against an iPAddress constraint.
     *
     * The constraint carries a subnet mask of the same length as the address itself.
     *
     * @throws PathValidationException If an address cannot be decoded.
     */
    private static function matchesIPAddress(GeneralName $base, GeneralName $name): bool
    {
        if (! $base instanceof IPAddress || ! $name instanceof IPAddress) {
            return false;
        }
        $baseAddress = self::toOctets($base->address());
        $nameAddress = self::toOctets($name->address());
        // an IPv4 constraint never matches an IPv6 address and vice versa
        if (mb_strlen($baseAddress, '8bit') !== mb_strlen($nameAddress, '8bit')) {
            return false;
        }
        if (! $base->hasMask()) {
            return $baseAddress === $nameAddress;
        }
        $mask = self::toOctets($base->mask());
        if (mb_strlen($mask, '8bit') !== mb_strlen($baseAddress, '8bit')) {
            throw new PathValidationException('Invalid subnet mask in iPAddress name constraint.');
        }
        return ($baseAddress & $mask) === ($nameAddress & $mask);
    }

    /**
     * @throws PathValidationException If the address is not a valid IPv4 or IPv6 address.
     */
    private static function toOctets(string $address): string
    {
        $octets = inet_pton($address);
        if ($octets === false) {
            throw new PathValidationException("Invalid IP address '{$address}' in certification path.");
        }
        return $octets;
    }
}
