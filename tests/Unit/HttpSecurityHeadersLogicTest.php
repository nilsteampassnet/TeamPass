<?php

declare(strict_types=1);

/**
 * TeamPass - a collaborative passwords manager.
 * Copyright (c) 2009-2026 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/http_security_headers_logic.php';

/** HSTS is sent for a year on every HTTPS request once enabled, whatever the web server. */
class HttpSecurityHeadersLogicTest extends TestCase
{
    public function testHstsNeedsTheSettingAndHttps(): void
    {
        self::assertNull(tpHstsHeaderValue(false, true, null));
        self::assertNull(tpHstsHeaderValue(true, false, null));
        self::assertSame('max-age=31536000', tpHstsHeaderValue(true, true, null));
        self::assertSame('max-age=31536000', tpHstsHeaderValue(true, true, ''));
    }

    public function testASelfSignedCertificateKeepsHstsOff(): void
    {
        if (function_exists('openssl_pkey_new') === false) {
            self::markTestSkipped('The openssl extension is required.');
        }

        [$rootKey, $root] = $this->certificate(['commonName' => 'teampass.test'], null, null);
        [, $issued] = $this->certificate(['commonName' => 'vault.teampass.test'], $root, $rootKey);

        self::assertNull(tpHstsHeaderValue(true, true, $root));
        self::assertSame('max-age=31536000', tpHstsHeaderValue(true, true, $issued));
        // An unreadable value is not a self-signed certificate
        self::assertSame('max-age=31536000', tpHstsHeaderValue(true, true, 'not a certificate'));
    }

    public function testDefaultHeadersOfTheWebInterface(): void
    {
        $headers = tpWebSecurityHeaders();

        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
        self::assertArrayHasKey('Permissions-Policy', $headers);
    }

    /** The server variables are upper case: a lower-case key reads nothing and the header is never sent. */
    public function testTheBootstrapReadsTheRealServerVariables(): void
    {
        $core = (string) file_get_contents(__DIR__ . '/../../app/sources/core.php');
        self::assertStringContainsString('tpHstsHeaderValue(', $core);
        self::assertDoesNotMatchRegularExpression('/server->get\(\'[a-z_]+\'\)/', $core);

        $index = (string) file_get_contents(__DIR__ . '/../../public/index.php');
        self::assertStringContainsString('tpWebSecurityHeaders()', $index);
    }

    /**
     * @param array<string, string> $subject
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private function certificate(array $subject, ?string $issuer, ?OpenSSLAsymmetricKey $issuerKey): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $request = openssl_csr_new($subject, $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(OpenSSLCertificateSigningRequest::class, $request);
        $certificate = openssl_csr_sign($request, $issuer, $issuerKey ?? $key, 1, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(OpenSSLCertificate::class, $certificate);
        openssl_x509_export($certificate, $pem);

        return [$key, (string) $pem];
    }
}
