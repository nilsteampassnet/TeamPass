<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * Copyright (c) 2009-2027 Teampass.net
 * Licensed under the GNU General Public License, version 3 or later.
 * See <https://www.gnu.org/licenses/>.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/mfa_settings.functions.php';

final class AdminMfaSettingsTest extends TestCase
{
    private const REQUIRED = ['admin_2fa_required' => '1', 'google_authentication' => '1'];
    private const ADMIN = ['email' => 'admin@example.test', 'mfa_enabled' => 0];

    /** Enabling a method and imposing it on administrators are independent switches. */
    public function testTheFinalPolicyMattersRegardlessOfWhichSwitchIsLast(): void
    {
        self::assertSame('', adminMfaRequirement(['admin_2fa_required' => '1'], [], false));
        self::assertSame('', adminMfaRequirement(['google_authentication' => '1'], [], false));
        self::assertSame('mfa_admin_no_address', adminMfaRequirement(self::REQUIRED, ['email' => 'invalid'], false));
        self::assertSame('mfa_admin_no_mail', adminMfaRequirement(self::REQUIRED, self::ADMIN, false));
        self::assertSame('', adminMfaRefusal(['timezone' => 'UTC'], 1, false));
    }

    /** A configured destination warrants a warning even with a QR already issued. */
    public function testOnlyCompletedEnrollmentCanDispenseWithEmail(): void
    {
        $mail = self::REQUIRED + ['email_smtp_server' => 'smtp.example.test'];
        $admin = self::ADMIN + ['ga' => 'fixture'];
        foreach (['fixture-code', 'pending_validation'] as $state) {
            $pending = $admin + ['ga_temporary_code' => $state];
            self::assertSame('mfa_admin_no_mail', adminMfaRequirement(self::REQUIRED, $pending, false));
            self::assertSame('mfa_admin_confirm', adminMfaRequirement($mail, $pending, false));
        }
        self::assertSame('mfa_admin_confirm', adminMfaRequirement($mail, self::ADMIN, false));
        self::assertSame('', adminMfaRequirement(self::REQUIRED, $admin + ['ga_temporary_code' => 'done'], false));
        self::assertSame('', adminMfaRequirement(self::REQUIRED, $admin, false));
    }

    /** An account can use another enabled method without a TOTP invitation. */
    public function testAlternativesMustBeUsableByThisAccount(): void
    {
        $passkeys = self::REQUIRED + ['webauthn_login_mode' => '1'];
        self::assertSame('', adminMfaRequirement($passkeys, [], true));
        self::assertSame('mfa_admin_no_address', adminMfaRequirement($passkeys, [], false));
        self::assertSame('mfa_admin_no_address', adminMfaRequirement(self::REQUIRED, [], true));

        $duo = ['admin_2fa_required' => '1', 'duo' => '1', 'duo_host' => 'duo.example.test'];
        self::assertSame('mfa_admin_no_method', adminMfaRequirement($duo, [], false));
        self::assertSame('mfa_admin_no_mail', adminMfaRequirement($duo + self::REQUIRED, self::ADMIN, false));
    }

    /** Only a locally verifiable alternative removes the need to check Duo access. */
    public function testDuoRequiresConfirmationWhenTheAdministratorDependsOnIt(): void
    {
        $duo = [
            'admin_2fa_required' => '1', 'duo' => '1', 'duo_host' => 'duo.example.test',
            'duo_ikey' => 'fixture', 'duo_skey' => 'fixture',
        ];
        self::assertSame('mfa_admin_confirm_duo', adminMfaRequirement($duo, [], false));
        self::assertSame('mfa_admin_confirm_duo', adminMfaRequirement($duo + self::REQUIRED, self::ADMIN, false));
        self::assertSame('', adminMfaRequirement($duo + self::REQUIRED, ['ga' => 'fixture', 'ga_temporary_code' => 'done'], false));
        self::assertSame('', adminMfaRequirement($duo + ['webauthn_login_mode' => '1'], [], true));
        self::assertSame('', adminMfaRequirement(['admin_2fa_required' => '0'] + $duo, [], false));
        foreach (['duo_host', 'duo_ikey', 'duo_skey'] as $field) {
            self::assertSame('mfa_admin_no_method', adminMfaRequirement([$field => ''] + $duo, [], false));
        }
    }

    /** A confirmation must never override missing prerequisites. */
    public function testOnlyDuoAndEmailWarningsCanBeConfirmed(): void
    {
        self::assertTrue(adminMfaCanConfirm('mfa_admin_confirm'));
        self::assertTrue(adminMfaCanConfirm('mfa_admin_confirm_duo'));
        foreach (['', 'mfa_admin_no_method', 'mfa_admin_no_address', 'mfa_admin_no_mail', 'error_not_allowed_to'] as $reason) {
            self::assertFalse(adminMfaCanConfirm($reason));
        }
    }

    /** The selected email transport takes precedence over leftover SMTP settings. */
    public function testSelectedTransportDeterminesWhetherConfirmationIsPossible(): void
    {
        foreach (['gmail_api' => 'email_google_sender', 'microsoft_graph' => 'email_microsoft_mailbox'] as $provider => $field) {
            $settings = self::REQUIRED + ['email_transport' => $provider, 'email_smtp_server' => 'smtp.example.test'];
            self::assertSame('mfa_admin_no_mail', adminMfaRequirement($settings, self::ADMIN, false));
            self::assertSame('mfa_admin_confirm', adminMfaRequirement($settings + [$field => 'mail@example.test'], self::ADMIN, false));
        }
    }
}
