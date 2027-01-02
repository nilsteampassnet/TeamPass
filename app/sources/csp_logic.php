<?php

declare(strict_types=1);

/**
 * Teampass - a collaborative passwords manager.
 * ---
 * This file is part of the TeamPass project.
 *
 * TeamPass is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by
 * the Free Software Foundation, version 3 of the License.
 *
 * TeamPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * Certain components of this file may be under different licenses. For
 * details, see the `licenses` directory or individual file headers.
 * ---
 * DB-free decisions on the Content-Security-Policy of the pages of the new interface, and on
 * the reports browsers send about it.
 *
 * The classic pages have no policy: they are made of inline scripts. The pages of the new
 * interface load files only, so that `script-src 'self'` holds without a nonce or a hash.
 *
 * @file      csp_logic.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/** Values of the setting web_csp_mode: no policy, violations reported only, violations blocked. */
const TP_CSP_MODES = ['off', 'report', 'enforce'];

/** Lines a report may write in the system log per hour, for the whole instance. */
const TP_CSP_REPORTS_PER_HOUR = 60;

/** Largest report read, in bytes. */
const TP_CSP_REPORT_MAX_BYTES = 8192;

/** Who the lines of the reports are written under: a constant, so that the index of the log serves the limit. */
const TP_CSP_LOG_WHO = 'CSP';

/**
 * Mode chosen by the administrator. A missing or unknown value reports only, which blocks nothing.
 *
 * @param array<string, mixed> $SETTINGS
 */
function tpCspMode(array $SETTINGS): string
{
    $mode = (string) ($SETTINGS['web_csp_mode'] ?? 'report');

    return in_array($mode, TP_CSP_MODES, true) === true ? $mode : 'report';
}

/**
 * Host of the request, when it is safe to write in a header. Empty otherwise.
 *
 * @param string $host Header Host of the request
 */
function tpCspSafeHost(string $host): string
{
    return preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9.-]{0,252}[A-Za-z0-9])?|\[[0-9A-Fa-f:.]{2,45}\])(?::\d{1,5})?$/', $host) === 1
        ? strtolower($host)
        : '';
}

/**
 * Where the pages connect to the WebSocket daemon, as sources of connect-src.
 *
 * Behind the reverse proxy the daemon is reached on the host of the page: it is named, because
 * 'self' does not cover ws: and wss: in every browser. When the daemon listens on another
 * address, the pages connect to it directly (uiV2SocketAddress()), by wss: from an HTTPS page.
 * Both schemes are named: the browser never opens ws: from an HTTPS page anyway.
 *
 * @param array<string, mixed> $SETTINGS
 * @param string               $host     Header Host of the request
 *
 * @return array<int, string>
 */
function tpCspSocketSources(array $SETTINGS, string $host): array
{
    if ((int) ($SETTINGS['websocket_enabled'] ?? 0) !== 1) {
        return [];
    }
    $daemonHost = (string) ($SETTINGS['websocket_host'] ?? '127.0.0.1');
    if (in_array($daemonHost, ['127.0.0.1', 'localhost', '::1'], true) === false) {
        // An IPv6 address takes brackets in front of a port
        $host = (str_contains($daemonHost, ':') === true && str_starts_with($daemonHost, '[') === false ? '[' . $daemonHost . ']' : $daemonHost)
            . ':' . (int) ($SETTINGS['websocket_port'] ?? 8080);
    }
    $host = tpCspSafeHost($host);

    return $host === '' ? [] : ['ws://' . $host, 'wss://' . $host];
}

/**
 * The policy of a page of the new interface.
 *
 * Styles keep 'unsafe-inline': Nuxt UI writes the sheet of its colours without a nonce, and the
 * texts users write (descriptions, articles, e-mails) carry style attributes. With nothing
 * allowed outside the site, such a style cannot send anything away.
 *
 * @param array<int, string> $socketSources Given by tpCspSocketSources()
 * @param string|null        $reportUri     Where the browser sends what the policy refuses, null for none
 */
function tpCspPolicy(array $socketSources, ?string $reportUri): string
{
    $directives = [
        "default-src 'none'",
        "script-src 'self'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob:",
        "font-src 'self'",
        trim("connect-src 'self' " . implode(' ', $socketSources)),
        "manifest-src 'self'",
        "form-action 'self'",
        "base-uri 'none'",
        "frame-ancestors 'self'",
    ];
    if ($reportUri !== null && preg_match('#^/[A-Za-z0-9/._~-]*$#', $reportUri) === 1) {
        $directives[] = 'report-uri ' . $reportUri;
    }

    return implode('; ', $directives);
}

/**
 * Header to send with the page.
 *
 * @return array{0: string, 1: string}|null Name and value, null when the policy is off
 */
function tpCspHeader(string $mode, string $policy): ?array
{
    return match ($mode) {
        'enforce' => ['Content-Security-Policy', $policy],
        'report' => ['Content-Security-Policy-Report-Only', $policy],
        default => null,
    };
}

/**
 * An address of a report, without anything a secret could hide in: no query string but the name
 * of the page, no fragment, no credentials. Only the characters of a plain address are kept.
 */
function tpCspReportAddress(string $address): string
{
    $address = preg_replace('/[\x00-\x20\x7F]+/', '', $address) ?? '';
    // "inline", "eval", "data"... are keywords, not addresses
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $address) !== 1) {
        return mb_substr(preg_replace('/[^A-Za-z0-9_:-]/', '', $address) ?? '', 0, 30);
    }
    $parts = parse_url($address);
    if ($parts === false || isset($parts['host']) === false) {
        return 'unreadable';
    }
    // The log is read in pages: nothing that could be markup is kept, whoever sends the report
    $safe = static fn (string $part): string => preg_replace('#[^A-Za-z0-9._~/:\[\]%+@-]#', '', $part) ?? '';
    $clean = $safe(strtolower((string) ($parts['scheme'] ?? '')) . '://' . strtolower($parts['host'])
        . (isset($parts['port']) === true ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/'));
    parse_str((string) ($parts['query'] ?? ''), $query);
    if (isset($query['page']) === true && is_string($query['page']) === true && preg_match('/^[a-z0-9_]{1,40}$/i', $query['page']) === 1) {
        $clean .= '?page=' . $query['page'];
    }

    return mb_substr($clean, 0, 120);
}

/**
 * Line of the system log for a report sent by a browser.
 *
 * Only the fields listed here are kept, never the sample of the refused script or style. The
 * line is the same for the same violation, whoever meets it: tpCspReportIsLogged() relies on it.
 *
 * @param string $rawBody Body of the request, in the format of report-uri
 *
 * @return string|null Null when the body is not a report
 */
function tpCspReportLine(string $rawBody): ?string
{
    if ($rawBody === '' || strlen($rawBody) > TP_CSP_REPORT_MAX_BYTES) {
        return null;
    }
    $report = json_decode($rawBody, true, 8);
    $report = is_array($report) === true ? ($report['csp-report'] ?? null) : null;
    if (is_array($report) === false) {
        return null;
    }
    $text = static fn (string $field): string => is_scalar($report[$field] ?? null) === true ? (string) $report[$field] : '';
    // Older browsers send the whole directive: its name comes first
    $directive = (string) strtok(trim($text('effective-directive') !== '' ? $text('effective-directive') : $text('violated-directive')), ' ');
    $directive = mb_substr((string) preg_replace('/[^a-z-]/', '', strtolower($directive)), 0, 30);
    if ($directive === '' || $text('document-uri') === '') {
        return null;
    }
    $source = $text('source-file') === '' ? '' : tpCspReportAddress($text('source-file'));
    $line = (int) $text('line-number');

    return 'CSP ' . ($text('disposition') === 'enforce' ? 'enforce' : 'report') . ' ' . $directive
        . ' blocked=' . tpCspReportAddress($text('blocked-uri'))
        . ' page=' . tpCspReportAddress($text('document-uri'))
        . ($source === '' ? '' : ' source=' . $source . ($line > 0 ? ':' . $line : ''));
}

/**
 * Whether a report is written: once a day for the same line, and within the hourly limit.
 *
 * @param int  $linesLastHour Lines of reports written during the last hour
 * @param bool $sameLineToday The same line was written during the last 24 hours
 */
function tpCspReportIsLogged(int $linesLastHour, bool $sameLineToday): bool
{
    return $sameLineToday === false && $linesLastHour < TP_CSP_REPORTS_PER_HOUR;
}
