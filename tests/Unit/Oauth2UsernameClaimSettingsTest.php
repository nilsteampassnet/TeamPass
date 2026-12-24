<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/oauth2_username_claim_logic.php';

/**
 * Settings of the OAuth page that let a generic OpenID Connect provider without a
 * preferred_username claim, such as Google, sign users in: oauth2_username_claim and
 * oauth2_allowed_email_domains.
 *
 * A login derived from an e-mail address is only safe for domains the organization controls:
 * the save must never leave `email` selected with an empty domain list.
 */
class Oauth2UsernameClaimSettingsTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(__DIR__ . '/../../' . $path);
    }

    public function testUsernameClaimAcceptsTheSupportedClaims(): void
    {
        $this->assertSame('preferred_username', tpOauth2UsernameSettingValue('oauth2_username_claim', 'preferred_username', []));
        $this->assertSame('email', tpOauth2UsernameSettingValue('oauth2_username_claim', ' email ', ['oauth2_allowed_email_domains' => 'example.com']));
    }

    public function testEmailUsernameClaimRequiresADomain(): void
    {
        foreach ([[], ['oauth2_allowed_email_domains' => ''], ['oauth2_allowed_email_domains' => ' , ']] as $settings) {
            try {
                tpOauth2UsernameSettingValue('oauth2_username_claim', 'email', $settings);
                $this->fail('email accepted without a domain');
            } catch (InvalidArgumentException $e) {
                $this->assertSame('oauth2_username_claim_requires_domains', $e->getMessage());
            }
        }
    }

    public function testDomainListCannotBeEmptiedWhileEmailIsTheLogin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('oauth2_username_claim_requires_domains');

        tpOauth2UsernameSettingValue('oauth2_allowed_email_domains', ' ', ['oauth2_username_claim' => 'email']);
    }

    public function testDomainListIsNormalized(): void
    {
        $this->assertSame(
            'example.com,example.org,xn--bjland-cua.com',
            tpOauth2UsernameSettingValue('oauth2_allowed_email_domains', " Example.COM; @example.org,\nexample.com xn--bjland-cua.com", [])
        );
        $this->assertSame('', tpOauth2UsernameSettingValue('oauth2_allowed_email_domains', '', ['oauth2_username_claim' => 'preferred_username']));
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: string}>
     */
    public static function refusedValueProvider(): array
    {
        return [
            'unknown claim' => ['oauth2_username_claim', 'sub', 'oauth2_setting_invalid'],
            'empty claim' => ['oauth2_username_claim', '', 'oauth2_setting_invalid'],
            'claim as array' => ['oauth2_username_claim', ['email'], 'oauth2_setting_invalid'],
            'domains as number' => ['oauth2_allowed_email_domains', 12, 'oauth2_setting_invalid'],
            'single label' => ['oauth2_allowed_email_domains', 'localhost', 'oauth2_allowed_email_domains_invalid'],
            'e-mail address' => ['oauth2_allowed_email_domains', 'jane@example.com', 'oauth2_allowed_email_domains_invalid'],
            'wildcard' => ['oauth2_allowed_email_domains', '*.example.com', 'oauth2_allowed_email_domains_invalid'],
            'markup' => ['oauth2_allowed_email_domains', 'example.com,<b>x</b>.org', 'oauth2_allowed_email_domains_invalid'],
            'numeric top-level label' => ['oauth2_allowed_email_domains', '10.0.0.1', 'oauth2_allowed_email_domains_invalid'],
            'other setting' => ['oauth2_client_scopes', 'openid', 'oauth2_setting_invalid'],
        ];
    }

    #[DataProvider('refusedValueProvider')]
    public function testInvalidValuesAreRefused(string $field, mixed $value, string $languageKey): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($languageKey);

        tpOauth2UsernameSettingValue($field, $value, []);
    }

    public function testTheGenericOptionSaveValidatesBothSettings(): void
    {
        $handler = self::source('app/sources/admin.queries.php');
        $start = strpos($handler, "case 'save_option_change':");
        $this->assertNotFalse($start);
        $block = substr($handler, $start, 8000);

        $this->assertStringContainsString("['oauth2_username_claim', 'oauth2_allowed_email_domains']", $block);
        $this->assertStringContainsString('$dataReceived[\'value\'] = tpOauth2UsernameSettingValue(', $block);
        $this->assertLessThan(strpos($block, 'tpEncodeSettingValue('), strpos($block, 'tpOauth2UsernameSettingValue('));
    }

    public function testSettingsHaveSafeDefaultsOnInstallAndUpgrade(): void
    {
        $install = self::source('public/install/install-steps/run.step5.php');
        $this->assertStringContainsString("array('admin', 'oauth2_username_claim', 'preferred_username'),", $install);
        $this->assertStringContainsString("array('admin', 'oauth2_allowed_email_domains', ''),", $install);

        $upgrade = self::source('public/install/upgrade_run_3.2.5.php');
        $this->assertStringContainsString("INSERT IGNORE INTO `\" . \$pre . \"misc`", $upgrade);
        $this->assertStringContainsString("VALUES ('admin', 'oauth2_username_claim', 'preferred_username'), ('admin', 'oauth2_allowed_email_domains', '')", $upgrade);
    }

    public function testOauthPageOffersBothSettings(): void
    {
        $page = self::source('app/pages/oauth.php');
        $this->assertStringContainsString("id='oauth2_username_claim'", $page);
        $this->assertStringContainsString("id='oauth2_allowed_email_domains'", $page);
        $this->assertStringContainsString("htmlspecialchars((string) (\$SETTINGS['oauth2_allowed_email_domains'] ?? ''), ENT_QUOTES, 'UTF-8')", $page);
    }

    public function testRefusedValueIsReplacedByTheStoredOne(): void
    {
        $page = self::source('app/pages/oauth.php');
        $this->assertStringContainsString("id='oauth2_username_claim' data-saved-value='<?php echo \$oauth2UsernameClaim; ?>'", $page);
        $this->assertStringContainsString("data-saved-value='<?php echo htmlspecialchars((string) (\$SETTINGS['oauth2_allowed_email_domains'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>'", $page);

        // Only the fields carrying data-saved-value are put back: the other settings keep the
        // generic behaviour of saveFieldValue()
        $script = self::source('app/pages/admin.js.php');
        $success = strpos($script, "\$field.attr('data-saved-value', value);");
        $restore = strpos($script, "\$field.val(\$field.attr('data-saved-value'));");
        $this->assertNotFalse($success);
        $this->assertNotFalse($restore);
        $this->assertLessThan($restore, $success);
        $this->assertSame(2, substr_count($script, "if (\$field.is('[data-saved-value]') === true) {"));
    }

    public function testEveryNewStringIsInEnglishAndFrench(): void
    {
        $keys = [
            'oauth2_username_claim', 'oauth2_username_claim_tip', 'oauth2_allowed_email_domains',
            'oauth2_allowed_email_domains_tip', 'oauth2_username_claim_requires_domains',
            'oauth2_allowed_email_domains_invalid', 'oauth2_setting_invalid',
        ];
        foreach (['english', 'french'] as $language) {
            $strings = include __DIR__ . '/../../app/includes/language/' . $language . '.php';
            $this->assertIsArray($strings);
            foreach ($keys as $key) {
                $this->assertNotSame('', trim((string) ($strings[$key] ?? '')), $language . ': ' . $key);
            }
        }
    }
}
