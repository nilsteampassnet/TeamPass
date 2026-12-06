<?php

declare(strict_types=1);

/*
 * Part of TeamPass, a collaborative passwords manager.
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use ParagonIE\ConstantTime\Base32;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/otp.functions.php';

/**
 * Regression coverage for the RFC 6238 item TOTP profiles.
 */
final class ItemTotpConfigurationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function rfc6238Vectors(): iterable
    {
        $timestamps = [59, 1111111109, 1111111111, 1234567890, 2000000000, 20000000000];
        $vectors = [
            'sha1' => [
                'secret' => '12345678901234567890',
                'codes' => ['94287082', '07081804', '14050471', '89005924', '69279037', '65353130'],
            ],
            'sha256' => [
                'secret' => '12345678901234567890123456789012',
                'codes' => ['46119246', '68084774', '67062674', '91819424', '90698825', '77737706'],
            ],
            'sha512' => [
                'secret' => '1234567890123456789012345678901234567890123456789012345678901234',
                'codes' => ['90693936', '25091201', '99943326', '93441116', '38618901', '47863826'],
            ],
        ];

        foreach ($vectors as $algorithm => $vector) {
            $secret = Base32::encodeUpper($vector['secret']);
            foreach ($timestamps as $index => $timestamp) {
                yield $algorithm . '-' . $timestamp => [
                    $algorithm,
                    $timestamp,
                    $vector['codes'][$index],
                    $secret,
                ];
            }
        }
    }

    #[DataProvider('rfc6238Vectors')]
    public function testRfc6238Vectors(
        string $algorithm,
        int $timestamp,
        string $expectedCode,
        string $secret
    ): void {
        $totp = createItemTotp($secret, $algorithm, 8, 30);

        self::assertSame($expectedCode, $totp->at($timestamp));
    }

    public function testBareSecretKeepsHistoricalProfileByDefault(): void
    {
        $configuration = normalizeItemTotpConfiguration('jbswy3dpehpk3pxp====');

        self::assertSame('JBSWY3DPEHPK3PXP', $configuration['secret']);
        self::assertSame('sha1', $configuration['algorithm']);
        self::assertSame(6, $configuration['digits']);
        self::assertSame(30, $configuration['period']);
    }

    public function testOmittingTheSecretLeavesOtpAlone(): void
    {
        self::assertNull(prepareItemOtpForm(['otp_is_enabled' => 0]));
    }

    public function testClearingALegacySecretDisablesOtpAndKeepsTheRecoveryPhone(): void
    {
        $stored = $this->legacyOtp();

        self::assertSame([
            'secret' => '', 'algorithm' => 'sha1', 'digits' => 6, 'period' => 30,
            'enabled' => 0, 'phone_number' => '+3301234',
        ], prepareItemOtpForm(['otp_secret' => '  ', 'otp_is_enabled' => 1], $stored));
    }

    public function testAnUnchangedLegacySecretCanBeDisabled(): void
    {
        $stored = $this->legacyOtp();
        $disabled = prepareItemOtpForm(['otp_secret' => 'A', 'otp_is_enabled' => 0], $stored);

        self::assertSame(array_replace($stored, ['enabled' => 0]), $disabled);

        $this->expectException(InvalidArgumentException::class);
        prepareItemOtpForm(['otp_secret' => 'A', 'otp_is_enabled' => 1], $disabled);
    }

    public function testMalformedFieldValueCannotClearTheStoredSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);

        prepareItemOtpForm(['otp_secret' => []], $this->legacyOtp());
    }

    public function testLegacyZeroPhoneAndEmptyFormPhoneDescribeTheSameConfiguration(): void
    {
        $stored = $this->legacyOtp();
        $stored['phone_number'] = normalizeItemOtpPhoneNumber('0');

        self::assertSame($stored, prepareItemOtpForm(['otp_secret' => 'A', 'otp_phone_number' => ''], $stored));
        self::assertSame($stored, prepareItemOtpForm(['otp_secret' => 'A', 'otp_phone_number' => '0'], $stored));
        self::assertSame('001234', normalizeItemOtpPhoneNumber('001234'));
    }

    public function testNewDisabledItemStillValidatesTheSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);

        prepareItemOtpForm(['otp_secret' => 'A', 'otp_is_enabled' => 0]);
    }

    private function legacyOtp(): array
    {
        return [
            'secret' => 'A', 'algorithm' => 'sha512', 'digits' => 8, 'period' => 45,
            'enabled' => 1, 'phone_number' => '+3301234',
        ];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function separatedSecrets(): iterable
    {
        yield 'spaced groups' => ['JBSW Y3DP EHPK 3PXP'];
        yield 'hyphenated groups' => ['JBSWY3DP-EHPK-3PXP'];
        yield 'lowercase spaced groups' => ['jbsw y3dp ehpk 3pxp'];
        yield 'padded and spaced' => ['JBSW Y3DP EHPK 3PXP===='];
        yield 'legacy leading padding' => ['=JBSWY3DPEHPK3PXP'];
    }

    /**
     * Services display the secret in readable groups. Those separators carry no
     * meaning and must not make an otherwise valid secret unusable.
     */
    #[DataProvider('separatedSecrets')]
    public function testDisplaySeparatorsAreStrippedFromTheSecret(string $secret): void
    {
        $configuration = normalizeItemTotpConfiguration($secret);

        self::assertSame('JBSWY3DPEHPK3PXP', $configuration['secret']);
    }

    /** @return iterable<string, array{string}> */
    public static function nonCanonicalSecrets(): iterable
    {
        yield 'short secret with trailing bits' => ['MZ'];
        yield 'ten-character secret' => ['ABCDEFGHIJ'];
        yield 'twenty-six-character secret' => ['ABCDEFGHIJKLMNOPQRSTUVWXYZ'];
        yield 'canonical equivalent length' => ['ABCDEFGHIJKLMNOPQRSTUVWXYA'];
    }

    #[DataProvider('nonCanonicalSecrets')]
    public function testBase32SecretsKeepTheirTrailingBitsAcrossWritePaths(string $secret): void
    {
        $configuration = normalizeItemTotpConfiguration($secret);

        self::assertSame($secret, $configuration['secret']);
        self::assertSame($configuration, normalizeItemTotpConfiguration('otpauth://totp/Demo?secret=' . $secret));
        self::assertSame($configuration, keepassEntryTotpConfiguration(['TimeOtp-Secret-Base32' => $secret]));
    }

    /**
     * A separated secret must generate exactly the same codes as its compact form,
     * so an item stored before the normalization keeps working untouched.
     */
    public function testSeparatedSecretGeneratesTheSameCodeAsTheCompactForm(): void
    {
        $compact = createItemTotp('JBSWY3DPEHPK3PXP');
        $spaced = createItemTotp('JBSW Y3DP EHPK 3PXP');

        self::assertSame($compact->at(1111111111), $spaced->at(1111111111));
    }

    /**
     * Stripping separators must not turn an invalid secret into a valid one.
     */
    public function testSeparatorStrippingDoesNotRescueInvalidSecrets(): void
    {
        $this->expectException(InvalidArgumentException::class);

        normalizeItemTotpConfiguration('NOT-BASE32!');
    }

    public function testNormalizeItemTotpSecretIsIdempotent(): void
    {
        $once = normalizeItemTotpSecret('jbsw y3dp-ehpk 3pxp====');

        self::assertSame('JBSWY3DPEHPK3PXP', $once);
        self::assertSame($once, normalizeItemTotpSecret($once));
    }

    /**
     * The read path skips provisioning URI parsing, but it must keep rejecting a
     * stored profile that could silently produce wrong codes.
     */
    public function testCreateItemTotpRejectsAnUnsupportedStoredProfile(): void
    {
        $this->expectException(InvalidArgumentException::class);

        createItemTotp('JBSWY3DPEHPK3PXP', 'md5', 6, 30);
    }

    /**
     * The read path no longer forces a throw-away decoding, so an unusable stored
     * secret must still surface when the code is actually generated.
     */
    public function testCreateItemTotpSurfacesAnUnusableStoredSecretOnGeneration(): void
    {
        $totp = createItemTotp('NOTBASE32!');

        $this->expectException(Throwable::class);

        $totp->now();
    }

    public function testValidateItemTotpProfileReturnsTheNormalizedProfile(): void
    {
        self::assertSame(
            [
                'algorithm' => 'sha512',
                'digits' => 8,
                'period' => 60,
            ],
            validateItemTotpProfile(' SHA512 ', 8, 60)
        );
    }

    public function testProvisioningUriSuppliesTheCompleteProfile(): void
    {
        $configuration = normalizeItemTotpConfiguration(
            'otpauth://totp/Example:user?secret=JBSWY3DPEHPK3PXP&issuer=Example&algorithm=SHA512&digits=8&period=45'
        );

        self::assertSame('JBSWY3DPEHPK3PXP', $configuration['secret']);
        self::assertSame('sha512', $configuration['algorithm']);
        self::assertSame(8, $configuration['digits']);
        self::assertSame(45, $configuration['period']);
    }

    public function testProvisioningUriDefaultsMatchLegacyProfile(): void
    {
        $configuration = normalizeItemTotpConfiguration(
            'otpauth://totp/Example:user?secret=JBSWY3DPEHPK3PXP&issuer=Example'
        );

        self::assertSame('sha1', $configuration['algorithm']);
        self::assertSame(6, $configuration['digits']);
        self::assertSame(30, $configuration['period']);
    }

    public function testHotpProvisioningUriIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        normalizeItemTotpConfiguration(
            'otpauth://hotp/Example:user?secret=JBSWY3DPEHPK3PXP&counter=0'
        );
    }

    /**
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function invalidProfiles(): iterable
    {
        yield 'unsupported algorithm' => ['JBSWY3DPEHPK3PXP', 'md5', 6, 30];
        yield 'unsupported digits' => ['JBSWY3DPEHPK3PXP', 'sha1', 7, 30];
        yield 'zero period' => ['JBSWY3DPEHPK3PXP', 'sha1', 6, 0];
        yield 'excessive period' => ['JBSWY3DPEHPK3PXP', 'sha1', 6, 86401];
        yield 'invalid Base32' => ['NOT-BASE32!', 'sha1', 6, 30];
        yield 'one Base32 character' => ['A', 'sha1', 6, 30];
        yield 'three Base32 characters' => ['ABC', 'sha1', 6, 30];
        yield 'six Base32 characters' => ['ABCDEF', 'sha1', 6, 30];
    }

    #[DataProvider('invalidProfiles')]
    public function testInvalidProfilesAreRejected(
        string $secret,
        string $algorithm,
        int $digits,
        int $period
    ): void {
        $this->expectException(InvalidArgumentException::class);

        normalizeItemTotpConfiguration($secret, $algorithm, $digits, $period);
    }

    public function testInstallerAndUpgradePreserveLegacyDefaults(): void
    {
        $installer = file_get_contents(
            __DIR__ . '/../../public/install/install-steps/run.step5.php'
        );
        $upgrade = file_get_contents(
            __DIR__ . '/../../public/install/upgrade_run_3.2.1.php'
        );

        self::assertIsString($installer);
        self::assertIsString($upgrade);
        foreach ([
            "DEFAULT 'sha1'",
            'DEFAULT 6',
            'DEFAULT 30',
        ] as $defaultDefinition) {
            self::assertStringContainsString($defaultDefinition, $installer);
            self::assertStringContainsString($defaultDefinition, $upgrade);
        }
    }

    /**
     * The separator tolerance is user-visible behaviour: keep it documented.
     */
    public function testSecretSeparatorToleranceIsDocumented(): void
    {
        $featureDoc = file_get_contents(__DIR__ . '/../../docs/features/items.md');
        $apiDoc = file_get_contents(__DIR__ . '/../../docs/api/api-basic.md');

        self::assertIsString($featureDoc);
        self::assertIsString($apiDoc);
        self::assertStringContainsString('Spaces and hyphens are separators only', $featureDoc);
        self::assertStringContainsString('Spaces and hyphens are stripped', $apiDoc);
    }

    public function testItemPageKeepsTotpPeriodLimitOutsideGeneratedJavascript(): void
    {
        $itemPage = file_get_contents(__DIR__ . '/../../app/pages/items.php');
        $itemScript = file_get_contents(__DIR__ . '/../../app/pages/items.js.php');

        self::assertIsString($itemPage);
        self::assertIsString($itemScript);
        self::assertStringContainsString(
            'max="<?php echo ITEM_TOTP_MAX_PERIOD; ?>"',
            $itemPage
        );
        self::assertStringContainsString(
            "const maxPeriod = Number($('#form-item-otpPeriod').attr('max'))",
            $itemScript
        );
        self::assertStringNotContainsString('const maxPeriod = <?php', $itemScript);
    }

    /**
     * The historical profile is what every importer expects as a bare secret.
     */
    public function testExportOfTheDefaultProfileIsTheBareSecret(): void
    {
        self::assertSame(
            'JBSWY3DPEHPK3PXP',
            formatItemTotpForExport('jbsw y3dp ehpk 3pxp', 'sha1', 6, 30, 'Mail')
        );
    }

    /**
     * A bare secret would lose a non-default profile: the export must carry it,
     * in a form TeamPass reads back to the very same configuration.
     */
    public function testExportOfACustomProfileRoundTripsThroughAProvisioningUri(): void
    {
        $exported = formatItemTotpForExport('JBSWY3DPEHPK3PXP', 'sha256', 8, 60, 'Mail');

        self::assertStringStartsWith('otpauth://totp/Mail?', $exported);
        self::assertSame(
            [
                'secret' => 'JBSWY3DPEHPK3PXP',
                'algorithm' => 'sha256',
                'digits' => 8,
                'period' => 60,
            ],
            normalizeItemTotpConfiguration($exported)
        );
    }

    /**
     * A colon in the item label would make the provisioning URI label invalid.
     */
    public function testExportOfACustomProfileToleratesAColonInTheLabel(): void
    {
        $exported = formatItemTotpForExport('JBSWY3DPEHPK3PXP', 'sha512', 6, 30, 'Mail: admin');

        self::assertStringStartsWith('otpauth://totp/', $exported);
        self::assertSame('sha512', normalizeItemTotpConfiguration($exported)['algorithm']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unexportableSecrets(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'invalid Base32' => ['NOT-BASE32!'];
    }

    #[DataProvider('unexportableSecrets')]
    public function testExportOfAnUnusableSecretIsEmpty(string $secret): void
    {
        self::assertSame('', formatItemTotpForExport($secret));
    }

    public function testKeepassEntryTotpLayoutsAreRecognized(): void
    {
        // Pleasant Password Server, as exported through its KeePass client.
        self::assertSame(
            ['secret' => 'JBSWY3DPEHPK3PXP', 'algorithm' => 'sha1', 'digits' => 8, 'period' => 60],
            keepassEntryTotpConfiguration(['TOTPSecret' => 'jbsw y3dp ehpk 3pxp', 'TOTPDigits' => '8',
                'TOTPPeriod' => '60', 'TOTPIssuer' => ''])
        );
        // KeePass 2.47+ native fields.
        self::assertSame(
            ['secret' => 'JBSWY3DPEHPK3PXP', 'algorithm' => 'sha256', 'digits' => 6, 'period' => 30],
            keepassEntryTotpConfiguration(['TimeOtp-Secret-Base32' => 'JBSWY3DPEHPK3PXP',
                'TimeOtp-Algorithm' => 'HMAC-SHA-256'])
        );
        // KeePassXC provisioning URI, whose parameters win.
        self::assertSame(
            ['secret' => 'JBSWY3DPEHPK3PXP', 'algorithm' => 'sha512', 'digits' => 8, 'period' => 45],
            keepassEntryTotpConfiguration(['otp' => 'otpauth://totp/Mail:bob?secret=JBSWY3DPEHPK3PXP'
                . '&algorithm=SHA512&digits=8&period=45&issuer=Mail', 'TOTPSecret' => 'IGNOREDAAAAAAAAA'])
        );
        // Defaults when only the secret is present.
        self::assertSame(
            ['secret' => 'JBSWY3DPEHPK3PXP', 'algorithm' => 'sha1', 'digits' => 6, 'period' => 30],
            keepassEntryTotpConfiguration(['TOTPSecret' => 'JBSWY3DPEHPK3PXP', 'TOTPDigits' => ''])
        );
    }

    public function testKeepassEntryWithoutTotpReturnsNull(): void
    {
        self::assertNull(keepassEntryTotpConfiguration([]));
        self::assertNull(keepassEntryTotpConfiguration(['Title' => 'x', 'TOTPSecret' => '', 'otp' => []]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unusableKeepassTotps(): iterable
    {
        yield 'invalid Base32' => [['TOTPSecret' => 'NOT-BASE32!']];
        yield 'unsupported digits' => [['TOTPSecret' => 'JBSWY3DPEHPK3PXP', 'TOTPDigits' => '7']];
        yield 'non-numeric period' => [['TOTPSecret' => 'JBSWY3DPEHPK3PXP', 'TOTPPeriod' => 'thirty']];
        yield 'unknown algorithm' => [['TimeOtp-Secret-Base32' => 'JBSWY3DPEHPK3PXP', 'TimeOtp-Algorithm' => 'MD5']];
        yield 'HOTP URI' => [['otp' => 'otpauth://hotp/x?secret=JBSWY3DPEHPK3PXP&counter=1']];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('unusableKeepassTotps')]
    public function testUnusableKeepassTotpIsRefused(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        keepassEntryTotpConfiguration($fields);
    }
}
