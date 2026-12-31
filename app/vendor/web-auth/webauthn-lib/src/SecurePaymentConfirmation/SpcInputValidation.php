<?php

declare(strict_types=1);

namespace Webauthn\SecurePaymentConfirmation;

use function array_key_exists;
use function array_slice;
use function count;
use const FILTER_FLAG_HOSTNAME;
use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_DOMAIN;
use const FILTER_VALIDATE_IP;
use const FILTER_VALIDATE_URL;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use Webauthn\Exception\InvalidDataException;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;

/**
 * @internal
 */
final class SpcInputValidation
{
    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $fields
     */
    public static function checkFields(array $data, array $fields, string $input): void
    {
        array_diff(array_keys($data), $fields) === []
            || throw InvalidDataException::create(null, 'Unknown field in SPC ' . $input . '.');
    }

    public static function rpId(mixed $value): string
    {
        $domain = self::nonEmptyString($value, 'rpId');
        ($domain === strtolower($domain) && filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            && preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)\.?\z/i', $domain) === 0)
            || throw InvalidDataException::create(null, 'The SPC RP ID must be a lowercase domain.');

        return $domain;
    }

    public static function origin(mixed $value, string $field): string
    {
        $origin = self::nonEmptyString($value, $field);
        // Only an HTTPS origin is accepted. Store it in the form signed by the browser.
        preg_match('~\Ahttps://(\[[0-9a-f:.]+\]|[a-z0-9.-]+)(?::([0-9]{1,5}))?\z~i', $origin, $parts) === 1
            || throw InvalidDataException::create(null, 'Invalid HTTPS origin for SPC ' . $field . '.');
        $port = isset($parts[2]) ? (int) $parts[2] : 443;
        $port <= 65535 || throw InvalidDataException::create(null, 'Invalid HTTPS port for SPC ' . $field . '.');

        return 'https://' . self::host($parts[1]) . ($port === 443 ? '' : ':' . $port);
    }

    public static function allowedOrigin(string $origin): string
    {
        if (str_starts_with(strtolower($origin), 'https://')) {
            return self::origin(rtrim($origin, '/'), 'allowed origin');
        }

        return str_contains($origin, ':') ? $origin : strtolower($origin);
    }

    public static function imageUrl(mixed $value, string $field): string
    {
        $url = self::nonEmptyString($value, $field);
        if (self::isDataUrl($url)) {
            $parts = explode('#', substr($url, 5), 2);
            $opaquePath = explode('?', $parts[0], 2);

            return 'data:' . self::encodeUrlPart($opaquePath[0], '/[\x7f-\xff]/')
                . self::query($opaquePath[1] ?? null, special: false) . self::fragment($parts[1] ?? null);
        }

        $parts = parse_url($url);
        (preg_match('/[\x00-\x1f\x7f]/', $url) === 0 && is_array($parts)
            && isset($parts['scheme'], $parts['host']) && ! array_key_exists('user', $parts))
            || throw InvalidDataException::create(null, 'Invalid image URL for SPC ' . $field . '.');
        $scheme = strtolower($parts['scheme']);
        in_array($scheme, ['http', 'https'], true)
            || throw InvalidDataException::create(null, 'Invalid image URL for SPC ' . $field . '.');
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;
        $path = self::encodeUrlPart(self::networkPath($parts['path'] ?? '/'), '/[\x00-\x20\x7f-\xff"<>#?^\x60{}]/');
        $canonical = $scheme . '://' . self::host($parts['host']) . ($port === $defaultPort ? '' : ':' . $port)
            . $path . self::query($parts['query'] ?? null, special: true) . self::fragment($parts['fragment'] ?? null);
        filter_var($canonical, FILTER_VALIDATE_URL) !== false
            || throw InvalidDataException::create(null, 'Invalid image URL for SPC ' . $field . '.');

        return $canonical;
    }

    public static function isDataUrl(string $url): bool
    {
        return preg_match('~\Adata:[^,?#\x00-\x20\x7f]*,[^\x00-\x20\x7f]*\z~i', $url) === 1
            && preg_match('/%(?![0-9a-f]{2})/i', $url) === 0;
    }

    public static function nonEmptyString(mixed $value, string $field): string
    {
        (is_string($value) && $value !== '')
            || throw InvalidDataException::create(null, 'Expected a non-empty string for SPC ' . $field . '.');

        return $value;
    }

    private static function host(string $host): string
    {
        $host = strtolower($host);
        if (str_starts_with($host, '[')) {
            $address = substr($host, 1, -1);
            $binary = inet_pton($address);
            ($binary !== false && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
                || throw InvalidDataException::create(null, 'Invalid IPv6 host for SPC.');
            $formatted = inet_ntop($binary);
            $formatted !== false || throw InvalidDataException::create(null, 'Invalid IPv6 host for SPC.');
            if (str_contains($formatted, '.')) {
                // WHATWG serializes the final 32 bits of IPv4-mapped addresses as hexadecimal.
                $hex = bin2hex(substr($binary, -4));
                $suffix = dechex((int) hexdec(substr($hex, 0, 4))) . ':' . dechex((int) hexdec(substr($hex, 4)));
                $formatted = preg_replace('/[0-9.]+\z/', $suffix, $formatted) ?? $formatted;
            }

            return '[' . $formatted . ']';
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $host : self::rpId($host);
    }

    private static function networkPath(string $path): string
    {
        // The browser removes dot segments, including the percent-encoded equivalents, from HTTP(S) URLs.
        $segments = explode('/', str_replace('\\', '/', $path));
        $last = count($segments) - 1;
        $result = [''];
        foreach (array_slice($segments, 1, preserve_keys: true) as $index => $segment) {
            $dotSegment = str_ireplace('%2e', '.', $segment);
            if ($dotSegment === '..' && count($result) > 1) {
                array_pop($result);
            }
            if ($dotSegment !== '.' && $dotSegment !== '..') {
                $result[] = $segment;
            } elseif ($index === $last) {
                $result[] = '';
            }
        }

        return implode('/', $result);
    }

    /**
     * Apply the WHATWG percent-encode set for this component without re-encoding existing percent escapes.
     *
     * @see https://url.spec.whatwg.org/#percent-encode-set
     */
    private static function encodeUrlPart(string $value, string $pattern): string
    {
        return preg_replace_callback($pattern, static fn (array $bytes): string => rawurlencode($bytes[0]), $value) ?? $value;
    }

    private static function query(?string $value, bool $special): string
    {
        return $value === null ? '' : '?' . self::encodeUrlPart(
            $value,
            $special ? '/[\x00-\x20\x7f-\xff"<>#\x27]/' : '/[\x00-\x20\x7f-\xff"<>#]/',
        );
    }

    private static function fragment(?string $value): string
    {
        return $value === null ? '' : '#' . self::encodeUrlPart($value, '/[\x00-\x20\x7f-\xff"<>\x60]/');
    }

    /**
     * @return list<array{type: PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, alg: int}>
     */
    public static function algorithmParameters(mixed $value): array
    {
        (is_array($value) && array_is_list($value))
            || throw InvalidDataException::create(null, 'Expected a list of SPC browser-bound algorithms.');
        $parameters = [];
        foreach ($value as $parameter) {
            if ($parameter instanceof PublicKeyCredentialParameters) {
                $parameter = [
                    'type' => $parameter->type,
                    'alg' => $parameter->alg,
                ];
            }
            (is_array($parameter)
                && ($parameter['type'] ?? null) === PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY
                && is_int($parameter['alg'] ?? null))
                || throw InvalidDataException::create(null, 'Invalid SPC browser-bound algorithm.');
            self::checkFields($parameter, ['type', 'alg'], 'browser-bound algorithm');
            $parameters[] = [
                'type' => PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                'alg' => $parameter['alg'],
            ];
        }

        return $parameters;
    }
}
