<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

require_once __DIR__ . '/mfa_enrollment.functions.php';
require_once __DIR__ . '/webauthn_login.functions.php';

/** Only changes to an enforced method, its prerequisites or the passkey scope can remove a route. */
const ADMIN_MFA_SETTINGS = [
    'admin_2fa_required', 'google_authentication', 'yubico_authentication', 'duo',
    'duo_host', 'duo_ikey', 'duo_skey', 'webauthn_login_mode', 'webauthn_rp_id', 'cpassman_url',
];

/**
 * Only risks the administrator can check outside TeamPass may be acknowledged.
 *
 * @param string $reason Message key returned by the MFA guard
 *
 * @return bool Whether both settings interfaces can offer confirmation
 */
function adminMfaCanConfirm(string $reason): bool
{
    return in_array($reason, ['mfa_admin_confirm', 'mfa_admin_confirm_duo'], true);
}

/**
 * What would the administrator need at the next sign-in? As in userNeedsMfa(),
 * neither the role filter nor the per-user switch exempts an administrator.
 * A method being listed in the selector does not prove that the account can use it.
 *
 * @param array{
 *     admin_2fa_required?: int|string|null, google_authentication?: int|string|null,
 *     yubico_authentication?: int|string|null, webauthn_login_mode?: int|string|null,
 *     duo?: int|string|null, duo_host?: string|null, duo_ikey?: string|null, duo_skey?: string|null,
 *     email_transport?: string|null, email_smtp_auth_mode?: string|null, email_smtp_auth?: int|string|null,
 *     email_smtp_server?: string|null, email_microsoft_mailbox?: string|null, email_google_sender?: string|null
 * } $settings MFA and email settings for the next sign-in
 * @param array{email?: string|null, ga?: string|null, ga_temporary_code?: string|null} $user Administrator account
 * @param bool $hasPasskey Whether this administrator has a passkey for the resulting relying party
 *
 * @return ''|'mfa_admin_confirm'|'mfa_admin_confirm_duo'|'mfa_admin_no_method'|'mfa_admin_no_address'|'mfa_admin_no_mail'
 *     Empty when no action is needed, otherwise the warning or refusal message key.
 */
function adminMfaRequirement(array $settings, array $user, bool $hasPasskey): string
{
    $google = (int) ($settings['google_authentication'] ?? 0) === 1;
    $duo = (int) ($settings['duo'] ?? 0) === 1;
    if ((int) ($settings['admin_2fa_required'] ?? 0) !== 1
        || (!$google && !$duo && (int) ($settings['yubico_authentication'] ?? 0) !== 1)
    ) {
        return '';
    }
    if (($hasPasskey && webauthnLoginMode($settings) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED)
        || ($google && totpEnrollmentState($user) === 'active')
    ) {
        return '';
    }
    if ($duo && trim((string) ($settings['duo_host'] ?? '')) !== ''
        && !empty($settings['duo_ikey']) && !empty($settings['duo_skey'])
    ) {
        // Only Duo knows whether this administrator can complete the challenge.
        return 'mfa_admin_confirm_duo';
    }
    if (!$google) {
        return 'mfa_admin_no_method';
    }
    if (filter_var(trim((string) ($user['email'] ?? '')), FILTER_VALIDATE_EMAIL) === false) {
        return 'mfa_admin_no_address';
    }

    return emailTransportIsConfigured($settings) ? 'mfa_admin_confirm' : 'mfa_admin_no_mail';
}

/**
 * Check the final settings of a whole save or undo, inside the caller's transaction.
 * Read the same rows under lock for both interfaces, independent of the settings cache.
 * An acknowledgment never replaces a missing prerequisite.
 *
 * @param array<string, string|null> $changes   Null removes a setting on undo
 * @param int                        $userId    Administrator making the change
 * @param bool                       $confirmed Whether the administrator acknowledged the warning
 *
 * @return string Empty to proceed, otherwise the message key to display
 */
function adminMfaRefusal(array $changes, int $userId, bool $confirmed): string
{
    $changes = array_intersect_key($changes, array_flip(ADMIN_MFA_SETTINGS));
    if ($changes === []) {
        return '';
    }

    $before = [];
    $fields = array_merge(ADMIN_MFA_SETTINGS, [
        'email_transport', 'email_smtp_auth_mode', 'email_smtp_auth', 'email_smtp_server',
        'email_microsoft_mailbox', 'email_google_sender',
    ]);
    foreach (DB::query(
        'SELECT intitule, valeur FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule IN %ls ORDER BY intitule FOR UPDATE',
        'admin',
        $fields
    ) as $row) {
        $before[$row['intitule']] = (string) $row['valeur'];
    }
    $after = $changes + $before;
    $user = DB::queryFirstRow(
        'SELECT email, ga, ga_temporary_code FROM ' . prefixTable('users') . '
        WHERE id = %i AND admin = 1 AND disabled = 0 AND deleted_at IS NULL FOR UPDATE',
        $userId
    );
    if (!is_array($user)) {
        return 'error_not_allowed_to';
    }
    $hasPasskey = static function (array $settings) use ($userId): bool {
        $rpId = webauthnLoginRpId($settings);
        return webauthnLoginMode($settings) !== TP_WEBAUTHN_LOGIN_MODE_DISABLED
            && $rpId !== '' && webauthnLoginUserHasPasskey($userId, $rpId);
    };

    $need = adminMfaRequirement($after, $user, $hasPasskey($after));
    if ($need === '' || ($confirmed && adminMfaCanConfirm($need))) {
        return '';
    }
    // Changing the Duo integration can invalidate access even when Duo was already required.
    if ($need === 'mfa_admin_confirm_duo') {
        foreach (['duo_host', 'duo_ikey', 'duo_skey'] as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                return $need;
            }
        }
    }
    // Leave existing policies alone when editing a different method or repairing a setup.
    return $need === adminMfaRequirement($before, $user, $hasPasskey($before)) ? '' : $need;
}
