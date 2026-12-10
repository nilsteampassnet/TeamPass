<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/extension_deployment_logic.php';

/**
 * Policy files generated for fleet deployment of the browser extension.
 */
class ExtensionDeploymentLogicTest extends TestCase
{
    public function testOnlyPlainWebAddressesAreAccepted(): void
    {
        self::assertSame('https://tp.example.com/teampass', extensionDeploymentUrl('https://tp.example.com/teampass/'));
        foreach (['', 'tp.example.com', 'https://tp.example.com/"', "https://tp.example.com\r\n[x]",
            'https://user:pw@tp.example.com', 'https://tp.example.com/?a=1', 'https://tp.example.com\\x',
        ] as $url) {
            self::assertSame('', extensionDeploymentUrl($url), $url);
        }
    }

    public function testRegistryFileConfiguresBothChromiumBrowsers(): void
    {
        $reg = extensionDeploymentFiles('https://tp.example.com', true)['teampass-extension-policy.reg'];

        self::assertStringStartsWith("Windows Registry Editor Version 5.00\r\n", $reg);
        self::assertStringContainsString(
            '[HKEY_LOCAL_MACHINE\SOFTWARE\Policies\Google\Chrome\3rdparty\extensions\cnlomomlocpdfojipnpkhhndpdbcolfn\policy]',
            $reg
        );
        self::assertStringContainsString('Microsoft\Edge\3rdparty\extensions\adgkighfbpgjgoldhcdjjjhceicdemem\policy]', $reg);
        self::assertSame(2, substr_count($reg, '"serverUrl"="https://tp.example.com"'));
        self::assertSame(2, substr_count($reg, '"silentAutoConfig"=dword:00000001'));
    }

    public function testSilentModeNeverAppliesToCleartextHttp(): void
    {
        $files = extensionDeploymentFiles('http://tp.example.com', true);

        self::assertStringContainsString('"silentAutoConfig"=dword:00000000', $files['teampass-extension-policy.reg']);
        $firefox = json_decode($files['policies.json'], true);
        self::assertFalse($firefox['policies']['3rdparty']['Extensions']['contact@teampass.net']['silentAutoConfig']);
    }

    public function testDefaultLanguageIsDeployedWhenTheExtensionShipsIt(): void
    {
        self::assertSame(['fr', 'Français'], extensionDeploymentLanguage('french'));
        self::assertNull(extensionDeploymentLanguage('italian'));

        $files = extensionDeploymentFiles('https://tp.example.com', false, 'fr');
        self::assertSame(2, substr_count($files['teampass-extension-policy.reg'], '"defaultLanguage"="fr"'));
        $firefox = json_decode($files['policies.json'], true);
        self::assertSame('fr', $firefox['policies']['3rdparty']['Extensions']['contact@teampass.net']['defaultLanguage']);
    }

    public function testNoLanguageIsWrittenOutsideTheShippedOnes(): void
    {
        foreach (['', 'it', 'fr"' . "\r\n" . '"x"="y'] as $language) {
            $files = extensionDeploymentFiles('https://tp.example.com', false, $language);
            self::assertStringNotContainsString('defaultLanguage', $files['teampass-extension-policy.reg'], $language);
            self::assertStringNotContainsString('defaultLanguage', $files['policies.json'], $language);
        }
    }

    public function testNothingIsGeneratedWithoutAnAddress(): void
    {
        self::assertSame([], extensionDeploymentFiles('', false));
    }
}
