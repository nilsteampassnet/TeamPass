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
 * Receives what the Content-Security-Policy of the new pages refused, and writes it in the
 * system log, with the errors.
 *
 * The browser sends the report by itself: no session and no CSRF token come with it, so this
 * file stays out of the front controller and reads neither. Anybody can post here: a report is
 * only ever a line of the log, cleaned and limited by csp_logic.php. The answer never tells
 * what happened to it.
 *
 * @file      csp_report.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\ConfigManager\ConfigManager;

require_once __DIR__ . '/csp_logic.php';

http_response_code(204);
header('Cache-Control: no-store');

$cspReportType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
    || in_array($cspReportType, ['application/csp-report', 'application/json'], true) === false
    || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > TP_CSP_REPORT_MAX_BYTES
) {
    exit;
}
$cspReportLine = tpCspReportLine((string) file_get_contents('php://input', false, null, 0, TP_CSP_REPORT_MAX_BYTES + 1));
if ($cspReportLine === null) {
    exit;
}

try {
    require_once __DIR__ . '/main.functions.php';
    loadClasses('DB');
    $SETTINGS = (new ConfigManager())->getAllSettings();
    if (tpCspMode($SETTINGS) === 'off') {
        exit;
    }
    $cspReportCount = static fn (string $more, string ...$values): int => (int) DB::queryFirstField(
        'SELECT COUNT(*) FROM ' . prefixTable('log_system') . ' WHERE qui = %s AND type = %s AND ' . $more,
        TP_CSP_LOG_WHO,
        'error',
        ...$values
    );
    if (tpCspReportIsLogged(
        $cspReportCount('date > %s', (string) (time() - 3600)),
        $cspReportCount('label = %s AND date > %s', $cspReportLine, (string) (time() - 86400)) > 0
    ) === true) {
        logEvents($SETTINGS, 'error', $cspReportLine, TP_CSP_LOG_WHO, null, getClientIpServer());
    }
} catch (Throwable $exception) {
    // A report that cannot be written is lost: the page that sent it is not concerned
}
