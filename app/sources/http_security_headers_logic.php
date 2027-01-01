<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * DB-free decisions on the security headers of the web interface.
 *
 * @file      http_security_headers_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * Headers sent with every page of the web interface, whatever the web server adds.
 *
 * The referrer policy is the default one: a page that must send nothing (Secure Send, password
 * reset) sets its own after this. No feature listed in the permissions policy is used.
 *
 * @return array<string, string>
 */
function tpWebSecurityHeaders(): array
{
    return [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
    ];
}

/**
 * Value of the Strict-Transport-Security header, null when it must not be sent.
 *
 * It is sent on an HTTPS request once the administrator enabled HSTS. The certificate is only
 * known when the web server exports it (Apache "SSLOptions +ExportCertData"): a self-signed one
 * then keeps the header off, as before. Without it the header is sent all the same, so that
 * Nginx, PHP-FPM and TLS-terminating proxies are covered; a browser ignores the header of a
 * connection whose certificate it does not trust.
 *
 * @param bool        $enabled           Setting enable_sts
 * @param bool        $isHttps           The request reached TeamPass, or its trusted proxy, over HTTPS
 * @param string|null $serverCertificate PEM certificate exported by the web server, if any
 */
function tpHstsHeaderValue(bool $enabled, bool $isHttps, ?string $serverCertificate): ?string
{
    if ($enabled === false || $isHttps === false) {
        return null;
    }

    if ($serverCertificate !== null && trim($serverCertificate) !== '') {
        $certificate = @openssl_x509_parse($serverCertificate);
        if (is_array($certificate) === true
            && isset($certificate['subject'], $certificate['issuer']) === true
            && $certificate['subject'] == $certificate['issuer']
        ) {
            return null;
        }
    }

    return 'max-age=31536000';
}
