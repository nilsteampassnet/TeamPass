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
 * Upgrade assistant of the new interface. Included by public/install/upgrade.php, which has already
 * checked the files and read the version of the database. This file only passes what the server knows
 * to the application built from frontend/ into public/dist/setup.js. The assistant is in English only.
 *
 * @file      upgrade_v2.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

/**
 * @var string|null $dbVersion
 * @var string|null $dbVersionLabel
 * @var bool $needsMigration320
 * @var bool $phpVersionisOkay
 * @var bool $showPermissionsReview
 */

require_once TEAMPASS_ROOT . '/app/sources/upgrade_v2_logic.php';

// Last step, once the server has recorded the end of the upgrade
$upgradeV2Finish = false;
if ($showPermissionsReview === true) {
    try {
        $upgradeV2Wizard = UpgradeWizardCheckpoint::connect();
        $upgradeV2State = $upgradeV2Wizard->read();
        $upgradeV2Finish = $upgradeV2State !== null && $upgradeV2State['phase'] === 'complete'
            && !$upgradeV2State['pending'] && $upgradeV2Wizard->compatible($upgradeV2State);
    } catch (Throwable $error) {
        error_log('TeamPass could not verify completion for the permission review: ' . get_class($error) . ': ' . $error->getMessage());
    }
    if ($upgradeV2Finish === true) {
        $_SESSION['setup_permissions_ready'] = 'upgrade';
        if (empty($_SESSION['setup_permissions_csrf'])) {
            $_SESSION['setup_permissions_csrf'] = bin2hex(random_bytes(32));
        }
    } else {
        unset($_SESSION['setup_permissions_ready'], $_SESSION['setup_permissions_csrf']);
    }
}

// The files have already been accepted by the administrator: do not ask again
$upgradeV2Classic = 'upgrade.php?ui=classic' . (isset($_GET['skip_file_check']) ? '&skip_file_check=1' : '');
$upgradeV2Data = [
    'from' => (string) $dbVersionLabel,
    'to' => TP_VERSION . '.' . TP_VERSION_MINOR,
    'root' => TEAMPASS_ROOT,
    'secrets' => TEAMPASS_SECRETS,
    'url' => (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST']
        . substr($_SERVER['PHP_SELF'], 0, (int) strrpos($_SERVER['PHP_SELF'], '/') - 8),
    'plan' => upgradeV2Plan(require TEAMPASS_ROOT . '/public/install/upgrade_manifest.php'),
    'legacy' => upgradeV2Legacy($dbVersion === null ? null : (string) $dbVersion),
    'moveFiles' => $needsMigration320,
    'classicUrl' => $upgradeV2Classic,
    'phpTooOld' => $phpVersionisOkay === true ? null : ['wanted' => MIN_PHP_VERSION, 'current' => PHP_VERSION],
    'nextPhp' => version_compare(PHP_VERSION, NEXT_MIN_PHP_VERSION, '<')
        ? ['wanted' => NEXT_MIN_PHP_VERSION, 'from' => NEXT_MIN_PHP_VERSION_FROM, 'current' => PHP_VERSION]
        : null,
    'batch' => (int) NUMBER_ITEMS_IN_BATCH,
    'sessionSalt' => (string) ($_SESSION['encrypt_key'] ?? ''),
    'finish' => $upgradeV2Finish,
    'permissionsCsrf' => $upgradeV2Finish === true ? $_SESSION['setup_permissions_csrf'] : '',
];
$upgradeV2Public = TEAMPASS_ROOT . '/public';
$upgradeV2Dark = ($_COOKIE['teampass_theme'] ?? 'light') === 'dark';
// The page is one level below the web root
$upgradeV2Asset = static fn (string $path): string => '.' . uiV2AssetUrl($path, $upgradeV2Public);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!DOCTYPE html>
<html lang="en"<?php echo $upgradeV2Dark === true ? ' class="dark"' : ''; ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TeamPass upgrade</title>
    <link rel="icon" href="../favicon.ico">
    <link rel="stylesheet" href="<?php echo $upgradeV2Asset('dist/setup.css'); ?>">
</head>
<body>
    <div id="app" class="isolate"></div>
    <div id="tp-classic-page" hidden style="padding:24px;font-family:sans-serif;text-align:center">
        <a href="<?php echo htmlspecialchars($upgradeV2Classic, ENT_QUOTES, 'UTF-8'); ?>">Use the former assistant</a>
    </div>
    <script>
        // An application that does not start (old browser, blocked file) must never prevent an upgrade
        function tpShowClassicPageLink() {
            if (document.documentElement.getAttribute('data-tp-started') !== '1') {
                document.getElementById('tp-classic-page').hidden = false;
            }
        }
        setTimeout(tpShowClassicPageLink, 8000);
    </script>
    <script type="application/json" id="tp-data"><?php
        echo json_encode(
            $upgradeV2Data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        );
    ?></script>
    <script src="js/aes.min.js"></script>
    <script type="module" src="<?php echo $upgradeV2Asset('dist/setup.js'); ?>" onerror="tpShowClassicPageLink()"></script>
</body>
</html>
