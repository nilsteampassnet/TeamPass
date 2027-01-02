<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * Content-Security-Policy of the pages of the new interface: the policy, its three modes, the
 * reports of the browsers and the skeleton of the pages, which must stay free of inline code.
 *
 * @file      CspLogicTest.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/csp_logic.php';

class CspLogicTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(__DIR__ . '/../../' . $path);
    }

    /** @return array<int, string> */
    private static function pages(): array
    {
        $pages = glob(__DIR__ . '/../../app/core/*_v2.php');
        self::assertIsArray($pages);
        self::assertCount(16, $pages);

        return array_map(static fn (string $page): string => 'app/core/' . basename($page), $pages);
    }

    public function testAnUnknownModeOnlyReports(): void
    {
        self::assertSame('off', tpCspMode(['web_csp_mode' => 'off']));
        self::assertSame('enforce', tpCspMode(['web_csp_mode' => 'enforce']));
        self::assertSame('report', tpCspMode(['web_csp_mode' => 'report']));
        self::assertSame('report', tpCspMode([]));
        self::assertSame('report', tpCspMode(['web_csp_mode' => '1']));
    }

    public function testTheModeChoosesTheHeader(): void
    {
        self::assertNull(tpCspHeader('off', 'p'));
        self::assertSame(['Content-Security-Policy-Report-Only', 'p'], tpCspHeader('report', 'p'));
        self::assertSame(['Content-Security-Policy', 'p'], tpCspHeader('enforce', 'p'));
        self::assertNull(tpCspHeader('anything', 'p'));
    }

    public function testScriptsOnlyComeFromTheSite(): void
    {
        $policy = tpCspPolicy([], '/csp-report.php');
        self::assertStringStartsWith("default-src 'none'; script-src 'self'; ", $policy);
        self::assertStringContainsString("connect-src 'self';", $policy);
        self::assertStringContainsString("base-uri 'none'", $policy);
        self::assertStringContainsString("frame-ancestors 'self'", $policy);
        self::assertStringEndsWith('; report-uri /csp-report.php', $policy);
        // Nothing weakens the scripts: no inline code, no eval, no other site
        preg_match("/script-src ([^;]+)/", $policy, $scripts);
        self::assertSame("'self'", $scripts[1]);
        self::assertStringNotContainsString('unsafe-eval', $policy);
        self::assertStringNotContainsString('http', $policy);
        self::assertStringNotContainsString('*', $policy);
    }

    public function testTheReportAddressIsLeftOutWhenItIsNotAPath(): void
    {
        self::assertStringContainsString('report-uri /teampass/csp-report.php', tpCspPolicy([], '/teampass/csp-report.php'));
        self::assertStringNotContainsString('report-uri', tpCspPolicy([], null));
        self::assertStringNotContainsString('report-uri', tpCspPolicy([], "/a; script-src *"));
        self::assertStringNotContainsString('report-uri', tpCspPolicy([], 'https://elsewhere.test/'));
    }

    public function testTheDaemonIsNamedWhereThePagesReachIt(): void
    {
        self::assertSame([], tpCspSocketSources(['websocket_enabled' => '0'], 'vault.test'));
        // Behind the reverse proxy: the host of the page
        self::assertSame(['ws://vault.test', 'wss://vault.test'], tpCspSocketSources(['websocket_enabled' => '1'], 'Vault.test'));
        self::assertSame(
            ['ws://vault.test:8443', 'wss://vault.test:8443'],
            tpCspSocketSources(['websocket_enabled' => 1, 'websocket_host' => 'localhost'], 'vault.test:8443')
        );
        // Listening elsewhere: the pages connect to it directly
        self::assertSame(
            ['ws://10.0.0.5:8080', 'wss://10.0.0.5:8080'],
            tpCspSocketSources(['websocket_enabled' => '1', 'websocket_host' => '10.0.0.5'], 'vault.test')
        );
        self::assertSame(
            ['ws://[2001:db8::1]:9000', 'wss://[2001:db8::1]:9000'],
            tpCspSocketSources(['websocket_enabled' => '1', 'websocket_host' => '2001:db8::1', 'websocket_port' => '9000'], 'vault.test')
        );
        self::assertStringContainsString(
            "connect-src 'self' ws://vault.test wss://vault.test;",
            tpCspPolicy(tpCspSocketSources(['websocket_enabled' => '1'], 'vault.test'), null)
        );
    }

    public function testAHostThatCouldWriteADirectiveIsLeftOut(): void
    {
        foreach (["vault.test; script-src *", 'vault.test evil.test', "vault.test\r\nX-Injected: 1", '*', '', 'vault.test/path', "'unsafe-inline'"] as $host) {
            self::assertSame('', tpCspSafeHost($host), $host);
            self::assertSame([], tpCspSocketSources(['websocket_enabled' => '1'], $host), $host);
        }
        self::assertSame([], tpCspSocketSources(['websocket_enabled' => '1', 'websocket_host' => 'a.test; img-src *'], 'vault.test'));
        self::assertSame('[::1]:8080', tpCspSafeHost('[::1]:8080'));
    }

    public function testAReportBecomesOneCleanLine(): void
    {
        $line = tpCspReportLine((string) json_encode(['csp-report' => [
            'document-uri' => 'https://vault.test/index.php?page=items&group=12&token=secret#here',
            'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'https://evil.test/x.js?steal=1',
            'source-file' => 'https://vault.test/dist/items.js?v=123',
            'line-number' => 42,
            'disposition' => 'enforce',
            'script-sample' => 'alert(document.cookie)',
        ]]));
        self::assertSame(
            'CSP enforce script-src-elem blocked=https://evil.test/x.js page=https://vault.test/index.php?page=items source=https://vault.test/dist/items.js:42',
            $line
        );
    }

    public function testAReportOfAnOlderBrowserIsRead(): void
    {
        $line = tpCspReportLine((string) json_encode(['csp-report' => [
            'document-uri' => 'https://vault.test/',
            'violated-directive' => "script-src 'self'",
            'blocked-uri' => 'inline',
        ]]));
        self::assertSame('CSP report script-src blocked=inline page=https://vault.test/', $line);
    }

    public function testNothingOfAReportCanBreakTheLog(): void
    {
        $line = (string) tpCspReportLine((string) json_encode(['csp-report' => [
            'document-uri' => "https://vault.test/index.php?page=<script>\n",
            'effective-directive' => "img-src\n<b>",
            'blocked-uri' => "data\n<img src=x onerror=alert(1)>",
            'source-file' => 'https://user:password@vault.test/' . str_repeat('a', 500),
        ]]));
        self::assertDoesNotMatchRegularExpression('/[<>\x00-\x1F]/', $line);
        // Anybody can post a report: no part of it may reach the log as markup
        foreach (['blocked-uri', 'document-uri', 'source-file'] as $field) {
            $crafted = (string) tpCspReportLine((string) json_encode(['csp-report' => [
                'document-uri' => 'https://vault.test/',
                'effective-directive' => 'img-src',
                $field => 'https://vault.test/<svg/onload=alert(1)>"\'`&lt;/x.js',
            ]]));
            self::assertStringStartsWith('CSP report img-src ', $crafted, $field);
            self::assertMatchesRegularExpression('#^[A-Za-z0-9 ._~/:\[\]%+@?=-]+$#', $crafted, $field);
        }
        self::assertStringNotContainsString('password', $line);
        self::assertLessThanOrEqual(400, strlen($line));
        self::assertStringStartsWith('CSP report img-srcb blocked=dataimgsrcxonerroralert1 page=https://vault.test/index.php', $line);
    }

    public function testWhatIsNotAReportIsRefused(): void
    {
        self::assertNull(tpCspReportLine(''));
        self::assertNull(tpCspReportLine('not json'));
        self::assertNull(tpCspReportLine('[]'));
        self::assertNull(tpCspReportLine('{"csp-report":"text"}'));
        self::assertNull(tpCspReportLine('{"csp-report":{"document-uri":"https://vault.test/"}}'));
        self::assertNull(tpCspReportLine('{"csp-report":{"effective-directive":"img-src"}}'));
        self::assertNull(tpCspReportLine('{"csp-report":{"effective-directive":["img-src"],"document-uri":"https://vault.test/"}}'));
        self::assertNull(tpCspReportLine((string) json_encode(['csp-report' => [
            'document-uri' => 'https://vault.test/', 'effective-directive' => 'img-src', 'blocked-uri' => str_repeat('a', TP_CSP_REPORT_MAX_BYTES),
        ]])));
    }

    public function testTheSameLineIsWrittenOnceAndTheLogIsNotFlooded(): void
    {
        self::assertTrue(tpCspReportIsLogged(0, false));
        self::assertTrue(tpCspReportIsLogged(TP_CSP_REPORTS_PER_HOUR - 1, false));
        self::assertFalse(tpCspReportIsLogged(TP_CSP_REPORTS_PER_HOUR, false));
        self::assertFalse(tpCspReportIsLogged(0, true));
    }

    /**
     * One inline script, event attribute or style attribute in the skeleton of a page would be
     * refused by the policy, on every page at once.
     */
    public function testNoPageOfTheNewInterfaceWritesInlineCode(): void
    {
        foreach (self::pages() as $page) {
            $source = self::source($page);
            $html = substr($source, (int) strpos($source, '<!DOCTYPE html>'));
            self::assertNotSame('', $html, $page);
            // The data of the page is not a script the browser runs
            preg_match_all('/<script(?![^>]*\bsrc=)[^>]*>/', $html, $inline);
            self::assertSame(['<script type="application/json" id="tp-data">'], $inline[0], $page);
            self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, $page);
            self::assertDoesNotMatchRegularExpression('/\sstyle\s*=|<style/i', $html, $page);
            self::assertDoesNotMatchRegularExpression('/(?:src|href)="(?:https?:)?\/\//', $html, $page);
            self::assertMatchesRegularExpression('/<script src="[^"]*dist\/boot\.js[^"]*"><\/script>\n<\/head>/', $html, $page);
            self::assertMatchesRegularExpression('/<script type="module" src="[^"]+" data-tp-app><\/script>/', $html, $page);
        }
        self::assertStringContainsString("hasAttribute('data-tp-app')", self::source('frontend/static/boot.js'));
        self::assertStringNotContainsString('<script', self::source('app/sources/ui_v2_frame.php'));
    }

    public function testEveryPageOfTheNewInterfaceSendsThePolicy(): void
    {
        foreach (self::pages() as $page) {
            $isSetup = preg_match('/(install|upgrade|recovery)_v2\.php$/', $page) === 1;
            self::assertMatchesRegularExpression(
                $isSetup ? '/\nuiV2SendCsp\(null\);\n\?>\n<!DOCTYPE html>/' : '/\nuiV2SendCsp\(\$SETTINGS\);\n\?>\n<!DOCTYPE html>/',
                self::source($page),
                $page
            );
        }
    }

    public function testTheSettingStartsByReportingOnly(): void
    {
        self::assertStringContainsString("array('admin', 'web_csp_mode', 'report')", self::source('public/install/install-steps/run.step5.php'));
        self::assertStringContainsString("VALUES ('admin', 'web_csp_mode', 'report')", self::source('public/install/upgrade_run_3.2.5.php'));
        self::assertStringContainsString("'values' => ['off', 'report', 'enforce'], 'default' => 'report'", self::source('app/sources/pilot_pages_logic.php'));
    }

    /**
     * The browser posts without a session or a CSRF token: the file must be reachable by itself.
     */
    public function testTheReportsHaveTheirOwnEntryPoint(): void
    {
        self::assertStringContainsString('/app/sources/csp_report.php', self::source('public/csp-report.php'));
        $handler = self::source('app/sources/csp_report.php');
        self::assertStringNotContainsString('SessionManager', $handler);
        self::assertStringContainsString("prefixTable('log_system')", $handler);
        self::assertStringContainsString('tpCspReportIsLogged(', $handler);
    }
}
