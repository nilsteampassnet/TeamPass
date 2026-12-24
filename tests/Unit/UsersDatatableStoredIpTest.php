<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The address shown in the users list must come from the server and never carry markup.
 *
 * Sign-in stored the "client" field of the request as the user's address, and the list printed
 * it unescaped: any user could run a script in the browser of whoever opens the Users page.
 */
final class UsersDatatableStoredIpTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function storedAddresses(): array
    {
        return [
            'IPv4' => ['192.168.10.5', true],
            'IPv6' => ['2001:db8::5', true],
            'IPv6 starting with a letter' => ['fe80::5', true],
            'never signed in' => ['none', false],
            'empty' => ['', false],
            'markup, quotes escaped for JSON' => ['1\"><img src=x onerror=alert(1)>', false],
            'markup only' => ['1<img src=x onerror=alert(1)>', false],
            'address followed by markup' => ['10.0.0.1<svg onload=alert(1)>', false],
        ];
    }

    /** Runs the line of the list that builds the address icon, with the stored value given. */
    #[DataProvider('storedAddresses')]
    public function testListOnlyPrintsARealAddress(string $stored, bool $shown): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/users.datatable.php');
        self::assertSame(1, preg_match('/^.*fa-street-view.*$/m', $source, $line), 'Address icon not found');

        $record = ['user_ip' => $stored];
        $lang = new class () {
            public function get(string $key): string
            {
                return $key;
            }
        };
        $html = json_decode('"' . eval('return ' . trim($line[0]) . ';') . '"', true, 512, JSON_THROW_ON_ERROR);

        if ($shown === true) {
            self::assertStringContainsString('title="ip: ' . $stored . '"', $html);
        } else {
            self::assertSame('', $html);
        }
    }

    public function testSignInStoresTheAddressSeenByTheServer(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../app/sources/identify.php');

        self::assertStringContainsString("'user_ip' => getClientIpServer(),", $source);
        self::assertStringNotContainsString("\$dataReceived['client']", $source);
    }
}
