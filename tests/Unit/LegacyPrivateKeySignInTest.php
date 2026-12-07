<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Sentinel (#5494): a sign-in whose private key does not open with the verified password.
 *
 * TeamPass 3.1.x let such an account in with no usable key. 3.2 refuses it, which surfaced
 * keys broken for years. The refusal must stay readable by the page, must leave no account data in the
 * session, and must not trap an LDAP account: the directory has just verified its password,
 * so the key is still encrypted with an earlier one, which the re-encryption dialog asks for.
 */
final class LegacyPrivateKeySignInTest extends TestCase
{
    public function testAFailedSignInPutsBackTheSessionOfThePage(): void
    {
        $session = $this->functionBody($this->identifySource(), 'buildUserSession');

        $snapshot = strpos($session, '$attributesBeforeSignIn = $session->all();');
        $migrate = strpos($session, '$session->migrate();');
        $this->assertIsInt($snapshot, 'The session must be saved before it is renewed.');
        $this->assertIsInt($migrate);
        $this->assertLessThan($migrate, $snapshot, 'The saved session must predate the renewed key.');

        $catch = $this->between($session, '} catch (Exception $e) {', 'return [');
        $this->assertStringContainsString(
            '$session->replace($attributesBeforeSignIn);',
            $catch,
            'A failed key opening must give the page back its key and drop the account data.'
        );
    }

    public function testAnLdapAccountWhoseKeyDoesNotOpenReachesTheReEncryptionDialog(): void
    {
        $keys = $this->functionBody($this->identifySource(), 'prepareUserEncryptionKeys');
        $failure = $this->between(
            $keys,
            "if (\$decryptResult['migration_error'] === true) {",
            "throw new Exception('Failed to decrypt private key');"
        );

        $this->assertStringContainsString("if ((\$userInfo['auth_type'] ?? '') === 'ldap') {", $failure);
        $this->assertStringContainsString("'update_keys_in_db' => ['special' => 'recrypt-private-key'],", $failure);
        $this->assertStringContainsString("'private_key_clear' => '',", $failure);
        $this->assertStringContainsString("'ldap_private_key_not_opening'", $failure);
    }

    public function testAPasswordChangeNeverDisablesTheAccount(): void
    {
        $handler = $this->functionBody(
            (string) file_get_contents(__DIR__ . '/../../app/sources/main.functions.php'),
            'handleExternalPasswordChange'
        );

        $this->assertDoesNotMatchRegularExpression("/'disabled'\\s*=>/", $handler);
        // One refusal per reason: each leads to the dialog, which checks the password typed against this hash
        $refusals = substr_count($handler, "return ['success' => false,");
        $this->assertSame(3, $refusals);
        $this->assertSame($refusals, preg_match_all("/'special'\\s+=> 'recrypt-private-key'/", $handler));
        $this->assertSame($refusals, preg_match_all("/'pw'\\s+=> \\\$passwordManager->hashPassword\\(\\\$newPassword\\)/", $handler));
    }

    public function testTheVersionIsReadOnlyFromASuccessfulDecryption(): void
    {
        $keys = $this->functionBody($this->identifySource(), 'prepareUserEncryptionKeys');
        $failed = strpos($keys, "throw new Exception('Failed to decrypt private key');");
        $version = strpos($keys, "\$decryptResult['version_used']");

        $this->assertIsInt($failed);
        $this->assertIsInt($version);
        // A failed decryption returns no version_used: reading it there raised a warning
        $this->assertGreaterThan($failed, $version);
    }

    public function testTheNewAccountStateReachesTheSessionAndTheAnswer(): void
    {
        $identify = $this->identifySource();

        $this->assertStringContainsString(
            "\$session->set('user-special', \$returnKeys['update_keys_in_db']['special'] ?? \$userInfo['special']);",
            $this->functionBody($identify, 'buildUserSession')
        );

        $finish = $this->between($identify, '$sessionData = buildUserSession(', 'buildAuthResponse(');
        $this->assertStringContainsString("\$userInfo['special'] = \$session->get('user-special');", $finish);
    }

    public function testTheDialogWritesABackupTheSignInCanOpen(): void
    {
        $queries = (string) file_get_contents(__DIR__ . '/../../app/sources/main.queries.php');
        $dialog = $this->functionBody($queries, 'changeUserLDAPAuthenticationPassword');

        // The backup key derivation reads its iteration count from the settings
        $this->assertMatchesRegularExpression(
            '/encryptPrivateKeyBackup\([^;]*\$SETTINGS\);/',
            $dialog,
            'Without the settings, a changed iteration count makes the new backup unreadable.'
        );
        $this->assertStringContainsString(
            '$SETTINGS',
            $this->between($queries, 'return changeUserLDAPAuthenticationPassword(', ');')
        );
    }

    public function testTheDialogLooksForTheKeyInTheHistoryToo(): void
    {
        $dialog = $this->functionBody(
            (string) file_get_contents(__DIR__ . '/../../app/sources/main.queries.php'),
            'changeUserLDAPAuthenticationPassword'
        );

        // 3.1.5 could leave an empty key in the users table (behaviour: private_keys_alignment_database.php)
        $this->assertStringContainsString('$privateKey = openPrivateKeyWithPreviousPassword(', $dialog);
        $this->assertStringNotContainsString("empty(\$userData['private_key'])", $dialog);
    }

    private function identifySource(): string
    {
        return (string) file_get_contents(__DIR__ . '/../../app/sources/identify.php');
    }

    private function functionBody(string $source, string $function): string
    {
        $start = strpos($source, 'function ' . $function . '(');
        $this->assertIsInt($start, $function . '() must exist.');
        $end = strpos($source, "\nfunction ", $start + 1);

        return substr($source, $start, $end === false ? null : $end - $start);
    }

    private function between(string $source, string $startMarker, string $endMarker): string
    {
        $start = strpos($source, $startMarker);
        $this->assertIsInt($start, 'Start marker not found: ' . $startMarker);
        $end = strpos($source, $endMarker, $start + strlen($startMarker));
        $this->assertIsInt($end, 'End marker not found: ' . $endMarker);

        return substr($source, $start, $end - $start);
    }
}
