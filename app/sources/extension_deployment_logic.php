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
 * DB-free decisions naming why an API authentication is refused.
 *
 * The API always answers a refusal with the same "Invalid credentials" message, so the client
 * cannot enumerate accounts. The exact cause only goes to log_system, for administrators: these
 * functions choose that log label.
 *
 * @file      extension_deployment_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

// Store identifiers of the TeamPass browser extension (see docs/misc/extension.md).
const TP_EXTENSION_CHROME_ID = 'cnlomomlocpdfojipnpkhhndpdbcolfn';
const TP_EXTENSION_EDGE_ID = 'adgkighfbpgjgoldhcdjjjhceicdemem';
const TP_EXTENSION_FIREFOX_ID = 'contact@teampass.net';

/**
 * The server address as it may be written into a policy file.
 *
 * It ends up in a registry file: anything that is not a plain printable web address is
 * rejected rather than escaped.
 *
 * @param string $url Value of cpassman_url
 *
 * @return string Empty when unusable
 */
function extensionDeploymentUrl(string $url): string
{
    $url = rtrim(trim($url), '/');
    if (preg_match('#^https?://[\x21-\x7E]+$#D', $url) !== 1 || strpbrk($url, '"\\<>') !== false) {
        return '';
    }
    $parts = parse_url($url);
    if (is_array($parts) === false || empty($parts['host']) === true
        || isset($parts['user']) === true || isset($parts['query']) === true || isset($parts['fragment']) === true
    ) {
        return '';
    }

    return $url;
}

/**
 * Files an administrator deploys to configure the extension on managed computers.
 *
 * None of them holds a secret: the personal credential comes from each user's own session.
 *
 * @param string $url    Server address, as returned by extensionDeploymentUrl()
 * @param bool   $silent Configure without the confirmation window (HTTPS only)
 *
 * @return array<string, string> File name => content, empty without a usable address
 */
function extensionDeploymentFiles(string $url, bool $silent): array
{
    if ($url === '') {
        return [];
    }
    $silent = $silent && str_starts_with($url, 'https://');
    $registry = static function (array $keys): string {
        $lines = ['Windows Registry Editor Version 5.00', ''];
        foreach ($keys as $key => $values) {
            $lines[] = '[HKEY_LOCAL_MACHINE\\SOFTWARE\\Policies\\' . $key . ']';
            foreach ($values as $name => $value) {
                $lines[] = '"' . $name . '"=' . $value;
            }
            $lines[] = '';
        }

        return implode("\r\n", $lines);
    };
    $policy = ['serverUrl' => '"' . $url . '"', 'silentAutoConfig' => 'dword:0000000' . ($silent ? '1' : '0')];

    return [
        'teampass-extension-policy.reg' => $registry([
            'Google\\Chrome\\3rdparty\\extensions\\' . TP_EXTENSION_CHROME_ID . '\\policy' => $policy,
            'Microsoft\\Edge\\3rdparty\\extensions\\' . TP_EXTENSION_EDGE_ID . '\\policy' => $policy,
        ]),
        // Value name 7301: a list policy reads every value, and "1" is likely taken already.
        'teampass-extension-install.reg' => $registry([
            'Google\\Chrome\\ExtensionInstallForcelist' => [
                '7301' => '"' . TP_EXTENSION_CHROME_ID . ';https://clients2.google.com/service/update2/crx"',
            ],
            'Microsoft\\Edge\\ExtensionInstallForcelist' => [
                '7301' => '"' . TP_EXTENSION_EDGE_ID . ';https://edge.microsoft.com/extensionwebstorebase/v1/crx"',
            ],
        ]),
        'policies.json' => (string) json_encode([
            'policies' => [
                'ExtensionSettings' => [
                    TP_EXTENSION_FIREFOX_ID => [
                        'installation_mode' => 'force_installed',
                        'install_url' => 'https://addons.mozilla.org/firefox/downloads/latest/teampass-password-manager/latest.xpi',
                    ],
                ],
                '3rdparty' => [
                    'Extensions' => [
                        TP_EXTENSION_FIREFOX_ID => ['serverUrl' => $url, 'silentAutoConfig' => $silent],
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
    ];
}
