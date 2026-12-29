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
 * Restoration assistant of the new interface. Included by public/install/recovery.php, which holds the
 * operator session and answers the requests. This file only passes what the server knows to the
 * application built from frontend/ into public/dist/setup.js. The assistant is in English only.
 *
 * @file      recovery_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * @var bool $recoveryV2Closed TeamPass is already installed: nothing is said about the instance
 * @var bool $https
 * @var bool $local
 * @var bool $authorized
 * @var array<string, mixed>|null $initialJob
 * @var string|null $serviceAccount
 * @var string $commandBase
 * @var array<string, string> $scheduler
 * @var string|null $cronServiceCommand
 */

$recoveryV2Data = ['assistant' => 'recovery', 'closed' => $recoveryV2Closed, 'version' => ''];
if ($recoveryV2Closed === false) {
    $recoveryV2Path = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/install/recovery.php', 2));
    $recoveryV2Data = [
        'assistant' => 'recovery',
        'closed' => false,
        'version' => TP_VERSION . '.' . TP_VERSION_MINOR,
        'csrf' => $_SESSION['recovery_csrf'],
        'authorized' => $authorized,
        'initial' => $initialJob,
        'secure' => $https || $local,
        // The restored instance needs HTTPS: an address opened through a tunnel is not the right one
        'url' => $https ? 'https://' . ($_SERVER['HTTP_HOST'] ?? '') . rtrim($recoveryV2Path, '/') : '',
        'windows' => PHP_OS_FAMILY === 'Windows',
        'account' => $serviceAccount,
        'command' => $commandBase,
        'cleanup' => tpRecoveryInstallerCleanupCommand(TEAMPASS_ROOT, PHP_OS_FAMILY),
        'cleanupContainer' => tpRecoveryInstallerCleanupCommand(TEAMPASS_ROOT, PHP_OS_FAMILY, 'container'),
        // An object in JavaScript, even when nothing can be proposed
        'scheduler' => (object) $scheduler,
        'cronService' => $cronServiceCommand,
        'limits' => [
            'file' => ini_parse_quantity((string) ini_get('upload_max_filesize')),
            'total' => ini_parse_quantity((string) ini_get('post_max_size')),
        ],
    ];
}
$recoveryV2Public = TEAMPASS_ROOT . '/public';
$recoveryV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
// The page is one level below the web root
$recoveryV2Asset = static fn (string $path): string => '.' . uiV2AssetUrl($path, $recoveryV2Public);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: SameOrigin');
?>
<!DOCTYPE html>
<html lang="en"<?php echo $recoveryV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TeamPass restoration</title>
    <link rel="icon" href="../favicon.ico">
    <link rel="stylesheet" href="<?php echo $recoveryV2Asset('dist/setup.css'); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="recovery.php?ui=classic">Use the former assistant</a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never prevent a restoration
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $recoveryV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <script type="module" src="<?php echo $recoveryV2Asset('dist/setup.js'); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
