<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/new_device_logic.php';

/**
 * Sign-in alert for a browser the account was never opened from.
 */
class NewDeviceLogicTest extends TestCase
{
    private const NOW = 1800000000;

    public function testOnlyAValueTeampassGeneratedIsAccepted(): void
    {
        self::assertTrue(newDeviceTokenIsValid(str_repeat('a1', 32)));
        self::assertFalse(newDeviceTokenIsValid(str_repeat('a1', 31)));
        self::assertFalse(newDeviceTokenIsValid(str_repeat('A1', 32)));
        self::assertFalse(newDeviceTokenIsValid(str_repeat('a1', 32) . "\n"));
        self::assertFalse(newDeviceTokenIsValid(''));
        self::assertFalse(newDeviceTokenIsValid(null));
        self::assertFalse(newDeviceTokenIsValid(['a']));
    }

    public function testTheStoredValueIsNotTheCookieValue(): void
    {
        $token = str_repeat('a1', 32);

        self::assertSame(hash('sha256', $token), newDeviceHash($token));
        self::assertNotSame($token, newDeviceHash($token));
    }

    public function testOnlyAnUnknownBrowserOfAnAccountThatHasSomeAlerts(): void
    {
        self::assertSame('known', newDeviceDecision(true, 3));
        self::assertSame('new', newDeviceDecision(false, 1));
        self::assertSame('first', newDeviceDecision(false, 0));
    }

    public function testBrowsersNotSeenForLongAreForgotten(): void
    {
        $day = 86400;
        $devices = [
            ['increment_id' => 1, 'last_seen_at' => self::NOW - 181 * $day],
            ['increment_id' => 2, 'last_seen_at' => self::NOW - 179 * $day],
            ['increment_id' => 3, 'last_seen_at' => self::NOW],
        ];

        self::assertSame([1], newDeviceIdsToForget($devices, self::NOW));
    }

    public function testTheLastBrowserOfAnAccountIsNeverForgotten(): void
    {
        $devices = [
            ['increment_id' => 1, 'last_seen_at' => self::NOW - 900 * 86400],
            ['increment_id' => 2, 'last_seen_at' => self::NOW - 400 * 86400],
        ];

        self::assertSame([1], newDeviceIdsToForget($devices, self::NOW));
        self::assertSame([], newDeviceIdsToForget([], self::NOW));
    }

    public function testTheLeastRecentlySeenGoBeyondTheLimit(): void
    {
        $devices = [];
        for ($id = 1; $id <= NEW_DEVICE_MAX_PER_USER + 2; $id++) {
            $devices[] = ['increment_id' => (string) $id, 'last_seen_at' => (string) (self::NOW - $id)];
        }
        shuffle($devices);

        self::assertSame(
            [NEW_DEVICE_MAX_PER_USER + 1, NEW_DEVICE_MAX_PER_USER + 2],
            newDeviceIdsToForget($devices, self::NOW)
        );
    }

    public function testTheBrowserAndTheSystemAreNamed(): void
    {
        $cases = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0' => ['Firefox', 'Windows'],
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15' => ['Safari', 'macOS'],
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' => ['Chrome', 'Linux'],
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0' => ['Edge', 'Windows'],
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1' => ['Safari', 'iOS'],
            'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36' => ['Chrome', 'Android'],
            'curl/8.5.0' => ['', ''],
            '' => ['', ''],
        ];

        foreach ($cases as $userAgent => [$browser, $system]) {
            self::assertSame(['browser' => $browser, 'system' => $system], newDeviceDescribeUserAgent($userAgent), $userAgent);
        }
    }

    public function testTheCookieLivesAsLongAsTheBrowserIsRemembered(): void
    {
        $options = newDeviceCookieOptions(self::NOW, true);

        self::assertSame(self::NOW + NEW_DEVICE_KEEP_DAYS * 86400, $options['expires']);
        self::assertTrue($options['httponly']);
        self::assertTrue($options['secure']);
        self::assertSame('Lax', $options['samesite']);
        self::assertFalse(newDeviceCookieOptions(self::NOW, false)['secure']);
    }

    public function testTheTableComesWithTheInstallationAndTheUpgrade(): void
    {
        $sql = newDeviceSchemaSql('tp_users_known_devices');
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `tp_users_known_devices`', $sql);
        self::assertStringContainsString('UNIQUE KEY `uk_user_device` (`user_id`, `device_hash`)', $sql);

        foreach (['public/install/install-steps/run.step5.php', 'public/install/upgrade_run_3.2.5.php'] as $script) {
            $source = (string) file_get_contents(__DIR__ . '/../../' . $script);
            self::assertStringContainsString('newDeviceSchemaSql(', $source, $script);
            self::assertStringContainsString("'new_device_login_alert', '1'", $source, $script);
        }
        self::assertStringContainsString(
            "action: 'users_known_devices'",
            (string) file_get_contents(__DIR__ . '/../../public/install/install-steps/install.js')
        );
    }

    public function testATableNameIsNeverTakenAsIs(): void
    {
        $this->expectException(InvalidArgumentException::class);
        newDeviceSchemaSql('users` (x INT); DROP TABLE `users');
    }

    public function testTheAlertIsSentAfterTheSignInAndNeverStopsIt(): void
    {
        $identify = (string) file_get_contents(__DIR__ . '/../../app/sources/identify.php');
        $call = strpos($identify, 'registerSignInDevice(');
        self::assertNotFalse($call);
        self::assertGreaterThan(strpos($identify, 'function performPostLoginTasks('), $call);
        self::assertMatchesRegularExpression(
            '/try \{\s+registerSignInDevice\(.*?\} catch \(Throwable \$e\)/s',
            $identify
        );
    }

    public function testTheEmailCanBeCustomized(): void
    {
        $catalog = require __DIR__ . '/../../app/config/emails_templates.php';
        $functions = (string) file_get_contents(__DIR__ . '/../../app/sources/main.functions.php');

        self::assertArrayHasKey('user_new_device_login', $catalog);
        foreach ($catalog['user_new_device_login']['tokens'] as $token) {
            self::assertStringContainsString("'" . $token . "'", $functions);
        }
    }
}
