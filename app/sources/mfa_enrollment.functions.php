<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use RobThree\Auth\TwoFactorAuth;
use TeampassClasses\Language\Language;

require_once __DIR__ . '/emails_transport_logic.php';

/**
 * Next step for Google Authenticator. Older accounts with a secret and no
 * enrolment marker already use their app. A displayed QR still needs proof.
 *
 * @param array{ga?: string|null, ga_temporary_code?: string|null} $user Authenticator fields from the user row
 *
 * @return 'new'|'temporary'|'pending_validation'|'active' Current enrollment state
 */
function totpEnrollmentState(array $user): string
{
    if (trim((string) ($user['ga'] ?? '')) === '') {
        return 'new';
    }

    return match (trim((string) ($user['ga_temporary_code'] ?? ''))) {
        '', 'none', 'done' => 'active',
        'pending_validation' => 'pending_validation',
        default => 'temporary',
    };
}

/**
 * Save the new authenticator and its queued invitation together. A failed reset must
 * leave the previous authenticator working. The caller has already checked the demand.
 *
 * @param array<string, mixed> $settings Instance settings, including the selected email transport
 * @param array{id: int|string, email: string|null, ga: string|null, ga_temporary_code: string|null} $user Account before enrollment
 * @param string   $login Login for the audit entry
 * @param Language $lang  Language for the invitation and response
 * @param string   $token Replay token for self-service requests, empty otherwise
 *
 * @return array{error: bool, message: string, email_result?: string}
 */
function queueTotpEnrollment(
    array $settings,
    array $user,
    string $login,
    Language $lang,
    string $token = ''
): array
{
    $email = trim((string) ($user['email'] ?? ''));
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['error' => true, 'message' => $lang->get('no_email_set')];
    }
    if (!emailTransportIsConfigured($settings)) {
        return ['error' => true, 'message' => $lang->get('mfa_email_unavailable')];
    }

    $secret = (new TwoFactorAuth($settings['ga_website_name']))->createSecret();
    $code = GenerateCryptKey(12, false, true, true, false, true);
    DB::startTransaction();
    try {
        // A second tab may have completed enrolment or requested a new code in the meantime.
        $current = DB::queryFirstRow(
            'SELECT ga, ga_temporary_code, email FROM ' . prefixTable('users') . ' WHERE id = %i FOR UPDATE',
            $user['id']
        );
        if (!$current || $current['email'] !== $user['email']
            || !hash_equals((string) $current['ga'], (string) $user['ga'])
            || !hash_equals((string) $current['ga_temporary_code'], (string) $user['ga_temporary_code'])
        ) {
            DB::rollback();
            return ['error' => true, 'message' => $lang->get('mfa_enrollment_changed')];
        }

        // Consume a self-service replay token under the same lock, only on success.
        // Automatic enrolment and authenticated admin actions have no such token.
        if ($token !== '') {
            $used = DB::queryFirstField(
                'SELECT id FROM ' . prefixTable('tokens') . '
                WHERE token = %s AND user_id = %i AND reason = %s AND end_timestamp IS NOT NULL',
                $token,
                $user['id'],
                'auth_qr_code'
            );
            if ($used !== null) {
                DB::rollback();
                return ['error' => true, 'message' => $lang->get('mfa_enrollment_changed')];
            }
            DB::insert(prefixTable('tokens'), [
                'user_id' => $user['id'],
                'token' => $token,
                'reason' => 'auth_qr_code',
                'creation_timestamp' => time(),
                'end_timestamp' => time(),
            ]);
        }

        if (!prepareSendingEmail(
            $lang->get('email_ga_subject'),
            str_replace('#2FACode#', $code, $lang->get('email_ga_text')),
            $email,
            notifyHandler: false
        )) {
            DB::rollback();
            return ['error' => true, 'message' => $lang->get('email_queue_failed')];
        }
        DB::update(prefixTable('users'), ['ga' => $secret, 'ga_temporary_code' => $code], 'id = %i', $user['id']);
        logEvents($settings, 'user_connection', 'at_2fa_google_code_send_by_email', (string) $user['id'], stripslashes($login), stripslashes($login));
        DB::commit();
    } catch (Throwable $error) {
        DB::rollback();
        throw $error;
    }

    // A worker can only see committed tasks.
    try {
        triggerBackgroundHandler();
    } catch (Throwable) {
        // The next run can still deliver the queued email. Retrying here would replace the code.
    }

    return [
        'error' => false,
        'message' => $lang->get('mfa_email_queued'),
        'email_result' => $lang->get('mfa_email_queued'),
    ];
}
