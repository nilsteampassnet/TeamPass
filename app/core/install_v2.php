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
 * Installation assistant of the new interface. Included by public/install/install.php, which has
 * already refused what must be refused and issued the token of the session. This file only passes what
 * the server knows to the application built from frontend/ into public/dist/setup.js. The assistant is
 * in English only.
 *
 * @file      install_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * @var bool $installV2Closed TeamPass is already installed: nothing is said about the instance
 * @var bool $installCompleted Last step, for the session that wrote settings.php
 * @var string $csrf_token
 * @var string $serverUrl
 */

$installV2Data = ['assistant' => 'install', 'closed' => $installV2Closed, 'version' => ''];
if ($installV2Closed === false) {
    // Set by the last operation of the installation
    $installV2Finish = $installCompleted === true && ($_SESSION['setup_permissions_ready'] ?? '') === 'install';
    if ($installV2Finish === true && empty($_SESSION['setup_permissions_csrf'])) {
        $_SESSION['setup_permissions_csrf'] = bin2hex(random_bytes(32));
    }
    $installV2Data = [
        'assistant' => 'install',
        // settings.php is written, but the last operations were interrupted: nothing can finish them here
        'closed' => $installCompleted === true && $installV2Finish === false,
        'version' => TP_VERSION . '.' . TP_VERSION_MINOR,
        'root' => TEAMPASS_ROOT,
        'path' => TEAMPASS_ROOT . '/public',
        'secrets' => TEAMPASS_SECRETS,
        'url' => $serverUrl,
        'csrf' => $csrf_token,
        'actions' => ['step5' => installAllowedActions('step5'), 'step6' => installAllowedActions('step6')],
        'minMysql' => MIN_MYSQL_VERSION,
        'minMariadb' => MIN_MARIADB_VERSION,
        'nextPhp' => version_compare(PHP_VERSION, NEXT_MIN_PHP_VERSION, '<')
            ? ['wanted' => NEXT_MIN_PHP_VERSION, 'from' => NEXT_MIN_PHP_VERSION_FROM, 'current' => PHP_VERSION]
            : null,
        'finish' => $installV2Finish,
        'permissionsCsrf' => $installV2Finish === true ? $_SESSION['setup_permissions_csrf'] : '',
    ];
}
$installV2Public = TEAMPASS_ROOT . '/public';
$installV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
// The page is one level below the web root
$installV2Asset = static fn (string $path): string => '.' . uiV2AssetUrl($path, $installV2Public);
if ($installV2Closed === true) {
    http_response_code(403);
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: SameOrigin');
?>
<!DOCTYPE html>
<html lang="en"<?php echo $installV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TeamPass installation</title>
    <link rel="icon" href="../favicon.ico">
    <link rel="stylesheet" href="<?php echo $installV2Asset('dist/setup.css'); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="install.php?ui=classic">Use the former assistant</a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never prevent an installation
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $installV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <script type="module" src="<?php echo $installV2Asset('dist/setup.js'); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
