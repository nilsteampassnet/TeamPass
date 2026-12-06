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
 * @file      otp.functions.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

require_once __DIR__ . '/../config/include.php';

/**
 * Strip the separators services use when they display a Base32 secret.
 *
 * Authenticator setup pages usually show the secret in readable groups
 * ("JBSW Y3DP EHPK 3PXP" or "JBSWY3DP-EHPK-3PXP"). Those separators carry no
 * meaning, so they are removed instead of making the value invalid. Only
 * spaces and hyphens are dropped: anything else outside the Base32 alphabet
 * must still be rejected by the decoder.
 *
 * @param string $secret Raw secret as typed or as stored
 *
 * @return string Secret ready to be handed to the Base32 decoder
 */
function normalizeItemTotpSecret(string $secret): string
{
    return strtoupper(trim((string) preg_replace('/[\s-]+/', '', $secret), '='));
}

/**
 * Validate a TOTP profile against the supported values.
 *
 * @param string $algorithm HMAC algorithm
 * @param int $digits Code length
 * @param int $period Validity period in seconds
 *
 * @return array{algorithm:string, digits:int, period:int} Normalized profile
 *
 * @throws InvalidArgumentException When a value is outside the supported set
 */
function validateItemTotpProfile(string $algorithm, int $digits, int $period): array
{
    $algorithm = strtolower(trim($algorithm));
    if (in_array($algorithm, ['sha1', 'sha256', 'sha512'], true) === false) {
        throw new InvalidArgumentException('The TOTP algorithm must be SHA-1, SHA-256, or SHA-512.');
    }
    if (in_array($digits, [6, 8], true) === false) {
        throw new InvalidArgumentException('The TOTP code length must be 6 or 8 digits.');
    }
    if ($period < 1 || $period > ITEM_TOTP_MAX_PERIOD) {
        throw new InvalidArgumentException('The TOTP period must be between 1 and 86400 seconds.');
    }

    return [
        'algorithm' => $algorithm,
        'digits' => $digits,
        'period' => $period,
    ];
}

/**
 * Normalize and validate a TOTP secret or otpauth provisioning URI.
 *
 * This is the write path: it is the only place that accepts free-form user
 * input, so it rejects impossible Base32 lengths and checks that OTPHP can
 * decode the secret before it reaches the database.
 *
 * Provisioning URI parameters take precedence over the separately supplied
 * profile values. Bare Base32 secrets cannot identify their algorithm, so
 * they use the explicit profile values, which default to the historical
 * Teampass SHA-1/6-digit/30-second profile.
 *
 * @param string $input Base32 secret or otpauth://totp provisioning URI
 * @param string $algorithm Requested HMAC algorithm for a bare secret
 * @param int $digits Requested code length for a bare secret
 * @param int $period Requested validity period for a bare secret
 *
 * @return array{secret:string, algorithm:string, digits:int, period:int}
 *
 * @throws InvalidArgumentException When the secret, the URI or the profile is unusable
 */
function normalizeItemTotpConfiguration(
    string $input,
    string $algorithm = ITEM_TOTP_DEFAULT_ALGORITHM,
    int $digits = ITEM_TOTP_DEFAULT_DIGITS,
    int $period = ITEM_TOTP_DEFAULT_PERIOD
): array {
    $input = trim($input);
    if ($input === '') {
        throw new InvalidArgumentException('The TOTP secret cannot be empty.');
    }

    try {
        if (str_starts_with(strtolower($input), 'otpauth://')) {
            $otp = \OTPHP\Factory::loadFromProvisioningUri($input, new \Carbon\FactoryImmutable());
            if (($otp instanceof \OTPHP\TOTPInterface) === false) {
                throw new InvalidArgumentException('Only TOTP provisioning URIs are supported.');
            }

            $secret = $otp->getSecret();
            $algorithm = $otp->getDigest();
            $digits = $otp->getDigits();
            $period = $otp->getPeriod();
        } else {
            $secret = $input;
        }

        $profile = validateItemTotpProfile($algorithm, $digits, $period);

        $secret = normalizeItemTotpSecret($secret);
        if (in_array(strlen($secret) % 8, [1, 3, 6], true)) {
            throw new InvalidArgumentException('The TOTP secret has an invalid Base32 length.');
        }

        $totp = \OTPHP\TOTP::create(
            $secret,
            $profile['period'],
            $profile['algorithm'],
            $profile['digits'],
            0,
            new \Carbon\FactoryImmutable()
        );
        // OTPHP checks the alphabet and accepts secrets with non-zero trailing bits.
        $totp->at(0);
    } catch (InvalidArgumentException $exception) {
        throw $exception;
    } catch (Throwable $exception) {
        throw new InvalidArgumentException('The TOTP secret or provisioning URI is invalid.', 0, $exception);
    }

    return [
        'secret' => $totp->getSecret(),
        'algorithm' => $totp->getDigest(),
        'digits' => $totp->getDigits(),
        'period' => $totp->getPeriod(),
    ];
}

/**
 * Resolve the OTP values submitted by the item form before writing any changes.
 * A missing field leaves OTP intact. An explicitly empty field clears the secret.
 *
 * @param array<string, mixed> $data Submitted item form data
 * @param array{secret:string, algorithm:string, digits:int, period:int, enabled:int, phone_number:string}|null $current Current configuration with its decrypted secret
 * @return array{secret:string, algorithm:string, digits:int, period:int, enabled:int, phone_number:string}|null
 * @throws InvalidArgumentException When a submitted value is invalid
 */
function prepareItemOtpForm(#[SensitiveParameter] array $data, #[SensitiveParameter] ?array $current = null): ?array
{
    if (array_key_exists('otp_secret', $data) === false) {
        return null;
    }
    if (is_string($data['otp_secret']) === false) {
        throw new InvalidArgumentException('The TOTP secret must be a string.');
    }

    $secret = trim($data['otp_secret']);
    $phone = (string) filter_var($data['otp_phone_number'] ?? $current['phone_number'] ?? '', FILTER_SANITIZE_NUMBER_INT);
    if (strlen($phone) > 25) {
        throw new InvalidArgumentException('The recovery phone number is too long.');
    }
    $enabled = $secret !== '' && (int) ($data['otp_is_enabled'] ?? $current['enabled'] ?? 0) === 1 ? 1 : 0;
    $profile = [
        'secret' => $secret,
        'algorithm' => ITEM_TOTP_DEFAULT_ALGORITHM,
        'digits' => ITEM_TOTP_DEFAULT_DIGITS,
        'period' => ITEM_TOTP_DEFAULT_PERIOD,
    ];
    if ($secret !== '') {
        $algorithm = $data['otp_algorithm'] ?? $current['algorithm'] ?? ITEM_TOTP_DEFAULT_ALGORITHM;
        $profile['algorithm'] = is_string($algorithm) ? strtolower(trim($algorithm)) : '';
        $profile['digits'] = (int) filter_var($data['otp_digits'] ?? $current['digits'] ?? ITEM_TOTP_DEFAULT_DIGITS, FILTER_VALIDATE_INT);
        $profile['period'] = (int) filter_var($data['otp_period'] ?? $current['period'] ?? ITEM_TOTP_DEFAULT_PERIOD, FILTER_VALIDATE_INT);

        // An existing profile can be left alone or disabled. Validate it when enabling
        // it or when changing the secret or profile, even if it will remain disabled.
        if ($current === null || array_intersect_key($current, $profile) !== $profile || $enabled > $current['enabled']) {
            $profile = normalizeItemTotpConfiguration($secret, $profile['algorithm'], $profile['digits'], $profile['period']);
        }
    }

    return $profile + ['enabled' => $enabled, 'phone_number' => normalizeItemOtpPhoneNumber($phone)];
}

/** Treat the sentinel saved by older item forms as an empty recovery number. */
function normalizeItemOtpPhoneNumber(string $phone): string
{
    return $phone === '0' ? '' : $phone;
}

/**
 * Encrypt a non-empty item OTP secret before persisting it.
 *
 * @throws RuntimeException When encryption produces no ciphertext
 */
function encryptItemOtpSecret(#[SensitiveParameter] string $secret): string
{
    if ($secret === '') {
        return '';
    }

    $result = cryption($secret, '', 'encrypt');
    if ($result['error'] !== false || $result['string'] === '') {
        throw new RuntimeException('Unable to encrypt the item OTP secret.');
    }

    return $result['string'];
}

/**
 * Read the TOTP configuration of a KeePass XML entry.
 *
 * Recognized layouts, first match wins:
 * - "otp": otpauth:// provisioning URI (KeePassXC, KeeWeb)
 * - "TimeOtp-Secret-Base32" with optional "TimeOtp-Length", "TimeOtp-Period" and
 *   "TimeOtp-Algorithm" (KeePass 2.47+ native TOTP)
 * - "TOTPSecret" with optional "TOTPDigits" and "TOTPPeriod" (Pleasant Password Server)
 *
 * @param array<string, mixed> $fields Entry strings, keyed by their KeePass name
 *
 * @return array{secret:string, algorithm:string, digits:int, period:int}|null Null when the entry has no TOTP
 *
 * @throws InvalidArgumentException When the entry has a TOTP that TeamPass cannot use
 */
function keepassEntryTotpConfiguration(array $fields): ?array
{
    $read = static function (string $key) use ($fields): string {
        return is_scalar($fields[$key] ?? null) ? trim((string) $fields[$key]) : '';
    };
    $number = static function (string $key, int $default) use ($read): int {
        $value = $read($key);
        return $value === '' ? $default : (ctype_digit($value) ? (int) $value : 0);
    };

    if ($read('otp') !== '') {
        return normalizeItemTotpConfiguration($read('otp'));
    }

    if ($read('TimeOtp-Secret-Base32') !== '') {
        // KeePass names the algorithm HMAC-SHA-1, HMAC-SHA-256 or HMAC-SHA-512.
        $algorithm = $read('TimeOtp-Algorithm');
        $algorithm = $algorithm === ''
            ? ITEM_TOTP_DEFAULT_ALGORITHM
            : str_replace(['hmac-', '-'], '', strtolower($algorithm));

        return normalizeItemTotpConfiguration(
            $read('TimeOtp-Secret-Base32'),
            $algorithm,
            $number('TimeOtp-Length', ITEM_TOTP_DEFAULT_DIGITS),
            $number('TimeOtp-Period', ITEM_TOTP_DEFAULT_PERIOD)
        );
    }

    if ($read('TOTPSecret') !== '') {
        return normalizeItemTotpConfiguration(
            $read('TOTPSecret'),
            ITEM_TOTP_DEFAULT_ALGORITHM,
            $number('TOTPDigits', ITEM_TOTP_DEFAULT_DIGITS),
            $number('TOTPPeriod', ITEM_TOTP_DEFAULT_PERIOD)
        );
    }

    return null;
}

/**
 * Create a configured TOTP generator from values already stored on the item.
 *
 * This is the read path, called every time a code is displayed or refreshed.
 * The secret and the profile went through normalizeItemTotpConfiguration()
 * before being stored, so only the cheap checks are repeated here: no
 * provisioning URI parsing and no throw-away code generation. An unusable
 * secret still surfaces on the first at()/now() call, which every caller
 * already wraps in a try/catch.
 *
 * @param string $secret Base32-encoded shared secret
 * @param string $algorithm HMAC algorithm
 * @param int $digits Code length
 * @param int $period Validity period in seconds
 *
 * @return \OTPHP\TOTP
 *
 * @throws InvalidArgumentException When the stored profile is unusable
 */
function createItemTotp(
    string $secret,
    string $algorithm = ITEM_TOTP_DEFAULT_ALGORITHM,
    int $digits = ITEM_TOTP_DEFAULT_DIGITS,
    int $period = ITEM_TOTP_DEFAULT_PERIOD
): \OTPHP\TOTP {
    $profile = validateItemTotpProfile($algorithm, $digits, $period);

    return \OTPHP\TOTP::create(
        normalizeItemTotpSecret($secret),
        $profile['period'],
        $profile['algorithm'],
        $profile['digits'],
        0,
        new \Carbon\FactoryImmutable()
    );
}

/**
 * Format a stored item TOTP profile for a plain-text export.
 *
 * The historical SHA-1/6-digit/30-second profile is exported as the bare
 * Base32 secret, which every password manager accepts. Any other profile is
 * exported as an otpauth:// provisioning URI: a bare secret cannot carry its
 * algorithm, code length or period, and would silently generate wrong codes
 * once imported elsewhere. normalizeItemTotpConfiguration() accepts both forms.
 *
 * @param string $secret Decrypted Base32 secret
 * @param string $algorithm HMAC algorithm
 * @param int $digits Code length
 * @param int $period Validity period in seconds
 * @param string $label Item label, used as the provisioning URI label
 *
 * @return string Bare secret or provisioning URI, '' when the profile is unusable
 */
function formatItemTotpForExport(
    string $secret,
    string $algorithm = ITEM_TOTP_DEFAULT_ALGORITHM,
    int $digits = ITEM_TOTP_DEFAULT_DIGITS,
    int $period = ITEM_TOTP_DEFAULT_PERIOD,
    string $label = ''
): string {
    if (trim($secret) === '') {
        return '';
    }

    try {
        $totp = createItemTotp($secret, $algorithm, $digits, $period);
        // Force Base32 decoding: an unusable secret must not be exported.
        $totp->at(0);

        if ($totp->getDigest() === ITEM_TOTP_DEFAULT_ALGORITHM
            && $totp->getDigits() === ITEM_TOTP_DEFAULT_DIGITS
            && $totp->getPeriod() === ITEM_TOTP_DEFAULT_PERIOD
        ) {
            return $totp->getSecret();
        }

        // A colon separates issuer and account in a provisioning URI label.
        $label = trim(str_ireplace([':', '%3A'], ' ', $label));
        $totp->setLabel($label !== '' ? $label : 'TeamPass');

        return $totp->getProvisioningUri();
    } catch (Throwable $e) {
        return '';
    }
}
