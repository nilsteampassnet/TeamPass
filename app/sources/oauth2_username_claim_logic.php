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
 * DB-free validation of the two settings that let a generic OpenID Connect provider without
 * a preferred_username claim, such as Google, sign users in: the username claim and the
 * allowed e-mail domains. The sign-in itself checks them in OAuth2Controller.
 *
 * @file      oauth2_username_claim_logic.php
 * @author    Teampass Community
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\OAuth2Controller\OAuth2Controller;

/**
 * Value to store for oauth2_username_claim or oauth2_allowed_email_domains.
 *
 * - oauth2_username_claim: one of OAuth2Controller::USERNAME_CLAIMS;
 * - oauth2_allowed_email_domains: a list of domain names, stored lowercased and separated by
 *   commas.
 *
 * Deriving the login from an e-mail address is only safe for the domains the organization
 * controls, so `email` cannot be chosen while the domain list is empty, and the list cannot be
 * emptied while `email` is chosen.
 *
 * @param string               $field    Name of the setting
 * @param mixed                $value    Value received from the browser
 * @param array<string, mixed> $settings Current settings
 *
 * @return string The value to store
 *
 * @throws InvalidArgumentException With the language key of the message to show
 */
function tpOauth2UsernameSettingValue(string $field, mixed $value, array $settings): string
{
    if (is_string($value) === false) {
        throw new InvalidArgumentException('oauth2_setting_invalid');
    }

    if ($field === 'oauth2_username_claim') {
        $claim = trim($value);
        if (in_array($claim, OAuth2Controller::USERNAME_CLAIMS, true) === false) {
            throw new InvalidArgumentException('oauth2_setting_invalid');
        }
        if ($claim === 'email'
            && OAuth2Controller::parseEmailDomains((string) ($settings['oauth2_allowed_email_domains'] ?? '')) === []
        ) {
            throw new InvalidArgumentException('oauth2_username_claim_requires_domains');
        }

        return $claim;
    }

    if ($field === 'oauth2_allowed_email_domains') {
        $domains = OAuth2Controller::parseEmailDomains($value);
        foreach ($domains as $domain) {
            if (tpOauth2IsDomainName($domain) === false) {
                throw new InvalidArgumentException('oauth2_allowed_email_domains_invalid');
            }
        }
        if ($domains === []
            && OAuth2Controller::usernameClaim((string) ($settings['oauth2_username_claim'] ?? '')) === 'email'
        ) {
            throw new InvalidArgumentException('oauth2_username_claim_requires_domains');
        }

        return implode(',', $domains);
    }

    throw new InvalidArgumentException('oauth2_setting_invalid');
}

/**
 * Whether a lowercased value is a domain name of at least two labels (IDN in punycode form).
 *
 * @param string $domain Lowercased domain
 *
 * @return bool
 */
function tpOauth2IsDomainName(string $domain): bool
{
    return strlen($domain) <= 253
        && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $domain) === 1;
}
