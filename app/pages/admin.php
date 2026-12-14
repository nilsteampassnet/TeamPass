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
 * @file      admin.php
 * @author    Nils Laumaillé (nils@teampass.net)
 * @copyright 2009-2026 Teampass.net
 * @license   GPL-3.0
 * @see       https://www.teampass.net
 */

use TeampassClasses\SessionManager\SessionManager;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use TeampassClasses\Language\Language;
use TeampassClasses\PerformChecks\PerformChecks;
use TeampassClasses\ConfigManager\ConfigManager;

// Load functions
require_once __DIR__.'/../sources/main.functions.php';

// init
loadClasses('DB');
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
$lang = new Language($session->get('user-language') ?? 'english');

// Load config
$configManager = new ConfigManager();
$SETTINGS = $configManager->getAllSettings();

// Do checks
$checkUserAccess = new PerformChecks(
    dataSanitizer(
        [
            'type' => htmlspecialchars($request->request->get('type', ''), ENT_QUOTES, 'UTF-8'),
        ],
        [
            'type' => 'trim|escape',
        ],
    ),
    [
        'user_id' => returnIfSet($session->get('user-id'), null),
        'user_key' => returnIfSet($session->get('key'), null),
    ]
);

// Handle the case
echo $checkUserAccess->caseHandler();
if ($checkUserAccess->checkSession() === false || $checkUserAccess->userAccessPage('admin') === false) {
    // Not allowed page
    $session->set('system-error_code', ERR_NOT_ALLOWED);
    include TEAMPASS_ROOT . '/public/error.php';
    exit;
}

// Define Timezone
date_default_timezone_set($SETTINGS['timezone'] ?? 'UTC');

// Set header properties
header('Content-type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

// Show the licence block whenever a key is configured; internet check is done async via JS
$extensionLicenceKey = $SETTINGS['browser_extension_key'] ?? '';
$extensionHasLicence = $extensionLicenceKey !== '';

// Collect the pending maintenance operations and the getting-started recommendations.
// The card is only rendered when at least one of them is raised: an empty card is what
// made the dashboard look broken on a fresh installation.
require_once __DIR__ . '/../sources/admin_notices.functions.php';
$adminNotices = adminNoticesCollect($SETTINGS, $lang);

require_once __DIR__ . '/../sources/admin_dashboard.functions.php';
$maintenance = adminDashboardMaintenanceState();
$backupAge = adminDashboardBackupAge(adminDashboardLastBackupTime(), time());
$backupText = $backupAge['days'] === null
    ? $lang->get('never')
    : ($backupAge['days'] === 0
        ? $lang->get('admin_dashboard_backup_today')
        : sprintf($lang->get('admin_dashboard_backup_days'), $backupAge['days']));

// Public listing pages where a star, a like or a review makes TeamPass easier to find.
// Plain links: TeamPass sends and counts nothing; rel="noreferrer" keeps the instance
// URL out of the target site's referrer.
$communityPlatforms = [
    ['id' => 'github', 'name' => 'GitHub', 'icon' => 'fas fa-star', 'url' => 'https://github.com/nilsteampassnet/TeamPass'],
    ['id' => 'alternativeto', 'name' => 'AlternativeTo', 'icon' => 'fas fa-thumbs-up', 'url' => 'https://alternativeto.net/software/teampass/about/'],
    ['id' => 'sourceforge', 'name' => 'SourceForge', 'icon' => 'fas fa-comment-dots', 'url' => 'https://sourceforge.net/projects/communitypasswo/reviews/'],
    ['id' => 'stackshare', 'name' => 'StackShare', 'icon' => 'fas fa-layer-group', 'url' => 'https://stackshare.io/teampass'],
];

require_once __DIR__ . '/../sources/admin_activity_logic.php';

?>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1 class="m-0 text-dark">
                    <i class="fas fa-tachometer-alt"></i> <?php echo $lang->get('dashboard'); ?>
                </h1>
            </div>
        </div>
    </div>
</div>

<!-- Main content -->
<section class="content">
    <div class="container-fluid">
        
        <?php if ($maintenance['enabled'] === true) { ?>
        <div class="alert alert-warning d-flex flex-wrap align-items-center" id="tp-maintenance-banner" role="status">
            <i class="fas fa-triangle-exclamation fa-2x mr-3" aria-hidden="true"></i>
            <div class="flex-grow-1 mr-3">
                <?php if ($maintenance['lock'] === '') { ?>
                <h5 class="mb-0"><?php echo $lang->get('admin_dashboard_maintenance_title'); ?></h5>
                <div>
                    <?php echo $lang->get('admin_dashboard_maintenance_text'); ?>
                    <?php if ($maintenance['since'] > 0) {
                        echo sprintf($lang->get('admin_dashboard_maintenance_since'), date(($SETTINGS['date_format'] ?? 'd/m/Y') . ' ' . ($SETTINGS['time_format'] ?? 'H:i'), $maintenance['since']));
                    } ?>
                </div>
                <?php } else { ?>
                <h5 class="mb-0"><?php echo $lang->get('admin_dashboard_maintenance_forced_title'); ?></h5>
                <div><?php echo $lang->get('admin_dashboard_maintenance_forced_text'); ?></div>
                <?php } ?>
            </div>
            <div class="text-nowrap">
                <a href="index.php?page=options#maintenance_mode" class="btn btn-light mr-2"><?php echo $lang->get('admin_dashboard_see_setting'); ?></a>
                <button type="button" class="btn btn-dark"
                    <?php echo $maintenance['lock'] === '' ? 'data-toggle="modal" data-target="#tp-maintenance-modal"' : 'disabled'; ?>>
                    <?php echo $lang->get('admin_dashboard_maintenance_disable'); ?>
                </button>
            </div>
        </div>
        <?php } ?>

        <!-- Instance identity: version, browser extension and overall status -->
        <div class="card tp-hero">
            <i class="fas fa-shield-halved tp-hero-watermark" aria-hidden="true"></i>
            <div class="card-body">
                <div class="row">
                    <div class="col-lg-4 tp-hero-part">
                        <span class="tp-hero-icon"><i class="fas fa-key" aria-hidden="true"></i></span>
                        <div>
                            <div class="tp-hero-label"><?php echo $lang->get('currently_using_version'); ?></div>
                            <div class="tp-hero-value"><?php echo TP_VERSION . '.' . TP_VERSION_MINOR; ?>
                                <span class="badge badge-success d-none" id="tp-version-current"><i class="fas fa-check mr-1"></i><?php echo $lang->get('admin_dashboard_up_to_date'); ?></span>
                            </div>
                            <div id="tp-admin-version-alert" class="tp-hero-update d-none" role="status" aria-live="polite">
                                <i class="fas fa-circle-up mr-1" aria-hidden="true"></i>
                                <span class="tp-admin-version-alert-text"></span>
                                <a id="tp-admin-version-link" href="#" target="_blank" rel="noopener noreferrer" class="ml-1"></a>
                            </div>
                            <a href="https://github.com/nilsteampassnet/TeamPass/releases" target="_blank" rel="noopener noreferrer">
                                <i class="fab fa-github mr-1"></i><?php echo $lang->get('admin_view_changelog_github'); ?>
                            </a>
                        </div>
                    </div>

                    <div class="col-lg-4 tp-hero-part">
                        <span class="tp-hero-icon"><i class="fas fa-puzzle-piece" aria-hidden="true"></i></span>
                        <div class="flex-grow-1">
                            <div class="tp-hero-label"><?php echo $lang->get('browser_extension'); ?></div>
                            <?php if ($extensionHasLicence): ?>
                            <div id="extension-licence-status">
                                <i class="fas fa-spinner fa-spin mr-1"></i><?php echo $lang->get('loading'); ?>
                            </div>
                            <a href="index.php?page=statistics#tp-ops-licence">
                                <i class="fas fa-chart-bar mr-1"></i><?php echo $lang->get('extension_seats_history_link'); ?>
                            </a>
                            <?php else: ?>
                            <div><?php echo $lang->get('extension_promo_text'); ?></div>
                            <a href="https://documentation.teampass.net/#/misc/extension" target="_blank" rel="noopener noreferrer">
                                <?php echo $lang->get('learn_more'); ?> <i class="fas fa-external-link-alt fa-xs"></i>
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-lg-4 tp-hero-part">
                        <span class="tp-hero-icon"><i class="fas fa-heartbeat" aria-hidden="true"></i></span>
                        <div>
                            <div class="tp-hero-label"><?php echo $lang->get('admin_dashboard_instance_status'); ?></div>
                            <div class="tp-hero-status" id="tp-instance-status" role="status"><i class="fas fa-spinner fa-spin mr-1"></i><?php echo $lang->get('loading'); ?></div>
                            <ul class="tp-hero-problems" id="tp-instance-problems"></ul>
                            <div class="tp-hero-muted"><?php echo $lang->get('admin_last_refresh'); ?>: <span id="last-refresh-time">--:--:--</span></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Main tabs card -->
        <div class="card card-primary card-outline card-outline-tabs">
            <div class="card-body">
                <div class="tab-content" id="admin-tabs-content">
                    
                    <!-- ============================================ -->
                    <!-- DASHBOARD TAB -->
                    <!-- ============================================ -->
                    <div class="tab-pane fade show active" id="tab-dashboard" role="tabpanel" aria-labelledby="tab-dashboard-link">
                        
                        <!-- Statistics Cards Row: the tiles stretch to the tallest one, footers aligned -->
                        <div class="row">
                            <!-- Users Statistics -->
                            <div class="col-lg-3 col-6 d-flex">
                                <div class="small-box bg-info d-flex flex-column w-100">
                                    <div class="inner flex-fill">
                                        <h3 id="stat-users-active">-</h3>
                                        <p><?php echo $lang->get('active_users'); ?></p>
                                        <div class="small text-white">
                                            <div class="d-flex justify-content-between">
                                                <span><?php echo $lang->get('online'); ?>: <strong id="stat-users-online">-</strong></span>
                                                <span><?php echo $lang->get('api_connected_users_short'); ?>: <strong id="stat-users-api-online">-</strong></span>
                                            </div>
                                            <div class="d-flex justify-content-between">
                                                <span><?php echo $lang->get('blocked'); ?>: <strong id="stat-users-blocked">-</strong></span>
                                                <span><?php echo $lang->get('inactive_users_mgmt_badge_warned'); ?>: <strong id="stat-users-warned">-</strong></span>
                                            </div>
                                            <?php if ((int) ($SETTINGS['webauthn_login_mode'] ?? 0) !== 0) { ?>
                                            <div class="infotip" title="<?php echo htmlspecialchars($lang->get('webauthn_login_adoption_tip'), ENT_QUOTES, 'UTF-8'); ?>">
                                                <span><i class="fa-solid fa-fingerprint mr-1"></i><?php echo $lang->get('webauthn_login_passkeys'); ?>: <strong id="stat-users-passkeys">-</strong></span>
                                            </div>
                                            <?php } ?>
                                        </div>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-users"></i>
                                    </div>
                                    <a href="index.php?page=users" class="small-box-footer">
                                        <?php echo $lang->get('admin_dashboard_manage_users'); ?> <i class="fas fa-arrow-circle-right"></i>
                                    </a>
                                    <div class="overlay" id="loading-stat-users" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Items Statistics -->
                            <div class="col-lg-3 col-6 d-flex">
                                <div class="small-box bg-success d-flex flex-column w-100">
                                    <div class="inner flex-fill">
                                        <h3 id="stat-items-total">-</h3>
                                        <p><?php echo $lang->get('total_items'); ?></p>
                                        <div class="small text-white">
                                            <span><?php echo $lang->get('shared'); ?>: <strong id="stat-items-shared">-</strong></span><br>
                                            <span><?php echo $lang->get('personal'); ?>: <strong id="stat-items-personal">-</strong></span>
                                        </div>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-key"></i>
                                    </div>
                                    <a href="index.php?page=statistics" class="small-box-footer">
                                        <?php echo $lang->get('admin_dashboard_see_statistics'); ?> <i class="fas fa-arrow-circle-right"></i>
                                    </a>
                                    <div class="overlay" id="loading-stat-items" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Folders Statistics -->
                            <div class="col-lg-3 col-6 d-flex">
                                <div class="small-box bg-warning d-flex flex-column w-100">
                                    <div class="inner flex-fill">
                                        <h3 id="stat-folders-total">-</h3>
                                        <p><?php echo $lang->get('total_folders'); ?></p>
                                        <div class="small text-white">
                                            <span><?php echo $lang->get('public'); ?>: <strong id="stat-folders-public">-</strong></span><br>
                                            <span><?php echo $lang->get('personal'); ?>: <strong id="stat-folders-personal">-</strong></span>
                                        </div>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-folder-open"></i>
                                    </div>
                                    <a href="index.php?page=folders" class="small-box-footer">
                                        <?php echo $lang->get('admin_dashboard_manage_folders'); ?> <i class="fas fa-arrow-circle-right"></i>
                                    </a>
                                    <div class="overlay" id="loading-stat-folders" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Logs Statistics -->
                            <div class="col-lg-3 col-6 d-flex">
                                <div class="small-box bg-danger d-flex flex-column w-100">
                                    <div class="inner flex-fill">
                                        <h3 id="stat-logs-actions">-</h3>
                                        <p><?php echo $lang->get('logs_24h'); ?></p>
                                        <div class="small text-white">
                                            <span><?php echo $lang->get('accesses'); ?>: <strong id="stat-logs-accesses">-</strong></span><br>
                                            <span><?php echo $lang->get('errors'); ?>: <strong id="stat-logs-errors">-</strong></span>
                                        </div>
                                    </div>
                                    <div class="icon">
                                        <i class="fas fa-file-alt"></i>
                                    </div>
                                    <a href="index.php?page=utilities.logs" class="small-box-footer">
                                        <?php echo $lang->get('admin_dashboard_see_logs'); ?> <i class="fas fa-arrow-circle-right"></i>
                                    </a>
                                    <div class="overlay" id="loading-stat-logs" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <?php if (count($adminNotices) > 0) { ?>
                        <!-- Actions required: what needs the administrator comes first -->
                        <div class="row" id="admin-notices-column">
                            <div class="col-12">
                                <div class="card <?php echo adminNoticesCardClass($adminNotices); ?>">
                                    <div class="card-header">
                                        <h3 class="card-title">
                                            <i class="fa-solid fa-list-check"></i>
                                            <?php echo $lang->get('admin_pending_actions'); ?>
                                        </h3>
                                        <div class="card-tools">
                                            <span class="badge badge-light" id="admin-notices-count"><?php echo count($adminNotices); ?></span>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <ul class="list-group list-group-flush" id="admin-notices-list">
                                            <?php echo adminNoticesRender($adminNotices, $lang); ?>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php } ?>

                        <!-- Health, tasks and live activity -->
                        <div class="row">
                            <!-- System Health Card -->
                            <div class="col-lg-6">
                                <div class="card card-success">
                                    <div class="card-header">
                                        <h3 class="card-title">
                                            <i class="fas fa-heartbeat"></i> 
                                            <?php echo $lang->get('admin_dashboard_health_and_tasks'); ?>
                                        </h3>
                                        <div class="card-tools">
                                            <a href="index.php?page=utilities.health">
                                                <i class="fa-solid fa-arrow-up-right-from-square pointer" id="open-health-system"></i>
                                            </a>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <ul class="list-group list-group-flush tp-health">
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-lock text-success"></i> <?php echo $lang->get('health_encryption'); ?></span>
                                                <span class="badge badge-success" id="health-encryption">-</span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <a href="index.php?page=backups"><i class="fas fa-database text-success"></i> <?php echo $lang->get('admin_dashboard_last_backup'); ?></a>
                                                <span class="badge badge-<?php echo $backupAge['status']; ?>"><?php echo htmlspecialchars($backupText, ENT_QUOTES, 'UTF-8'); ?></span>
                                            </li>
                                            <!--
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-file-code text-success"></i> <?php echo $lang->get('database_integrity'); ?></span>
                                                <span class="badge badge-success" id="health-database-integrity">-</span>
                                            </li>
-->
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-user-clock text-success"></i> <?php echo $lang->get('health_sessions'); ?></span>
                                                <span class="badge badge-info" id="health-sessions">-</span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-history text-success"></i> <?php echo $lang->get('health_cron'); ?></span>
                                                <span>
                                                    <i class="fas fa-info-circle text-muted mr-1" id="health-cron-info" style="display:none; cursor:help;"></i>
                                                    <span class="badge badge-success" id="health-cron">-</span>
                                                </span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-stopwatch text-success"></i> <?php echo $lang->get('system_last_cron'); ?></span>
                                                <span class="font-weight-bold" id="system-last-cron">--</span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <a href="index.php?page=tasks#settings"><i class="fas fa-layer-group text-success"></i> <?php echo $lang->get('tasks_queue'); ?></a>
                                                <span class="font-weight-bold" id="system-tasks">-</span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <a href="index.php?page=utilities.health#health-file-integrity">
                                                    <i class="fas fa-file-shield text-warning"></i> <?php echo $lang->get('health_file_integrity'); ?>
                                                </a>
                                                <span class="badge badge-secondary" id="health-file-integrity">-</span>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-plug text-info"></i> <?php echo $lang->get('websocket'); ?></span>
                                                <span>
                                                    <button class="btn btn-xs btn-default ml-2" id="btn-websocket-action" style="display:none;" title="">
                                                        <i class="fas fa-play"></i>
                                                    </button>
                                                    <button class="btn btn-xs btn-default ml-1" id="btn-websocket-refresh" title="Refresh">
                                                        <i class="fas fa-sync-alt"></i>
                                                    </button>
                                                    <span class="badge badge-secondary align-items-right" id="health-websocket">-</span>
                                                </span>
                                            </li>
                                            <li class="list-group-item small text-muted" id="websocket-details" style="display:none;">
                                                <div id="websocket-details-content"></div>
                                            </li>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><i class="fas fa-clipboard-check text-success"></i> <?php echo $lang->get('health_maintenance'); ?></span>
                                                <span class="badge <?php echo count($adminNotices) === 0 ? 'badge-success' : adminNoticesBadgeClass($adminNotices); ?>" id="health-maintenance">
                                                    <?php
                                                    echo count($adminNotices) === 0
                                                        ? $lang->get('admin_pending_actions_none')
                                                        : count($adminNotices) . ' ' . $lang->get('admin_pending_actions');
                                                    ?>
                                                </span>
                                            </li>
                                        </ul>
                                        <div class="alert alert-warning hidden mt-3" id="task_duration_status"></div>
                                        <?php
// Instantiate the adapter and repository
try {
    // Get last cron execution timestamp
    DB::query(
        'SELECT valeur
        FROM ' . prefixTable('misc') . '
        WHERE type = %s AND intitule = %s and valeur >= %d',
        'admin',
        'last_cron_exec',
        time() - 600 // max 10 minutes
    );

    if (DB::count() === 0) {
        ?>
                                        <div class="row mt-3">
                                            <div class="col-12">
                                            <div class="callout callout-info alert-dismissible mt-3" role="alert">
                                                <h5><i class="fa-solid fa-info mr-2"></i><?php echo $lang->get('information'); ?></h5>
                                                <?php echo str_replace("#teampass_path#", TEAMPASS_ROOT, $lang->get('tasks_information')); ?>
                                                <div class="mt-2">
                                                    <a href="index.php?page=tasks#settings" class="btn btn-info" role="button"><i class="fa-solid fa-arrow-up-right-from-square mr-2"></i><?php echo $lang->get('open_tasks_settings'); ?></a>
                                                </div>
                                            </div>
                                            </div>
                                        </div>
        <?php
    }
}
catch (Exception $e) {
    if (defined('LOG_TO_SERVER') && LOG_TO_SERVER === true) {
        error_log('TEAMPASS Error - admin page - '.$e->getMessage());
    }
    echo 'An error occurred. Please refer to server logs.';
}
?>
                                    </div>
                                    <div class="card-footer">
                                        <a href="index.php?page=tasks#settings" class="btn btn-sm btn-success">
                                            <?php echo $lang->get('view_tasks'); ?>
                                        </a>
                                    </div>
                                    <div class="overlay" id="loading-health" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Live Activity Card -->
                            <div class="col-lg-6">
                                <div class="card card-warning">
                                    <div class="card-header">
                                        <h3 class="card-title">
                                            <i class="fas fa-circle text-danger blink"></i> 
                                            <?php echo $lang->get('live_activity'); ?>
                                        </h3>
                                        <div class="card-tools d-flex align-items-center">
                                            <button type="button" class="btn-link border-0 bg-transparent p-0 mr-2" data-toggle="modal" data-target="#activity-modal" title="<?php echo $lang->get('admin_activity_expand'); ?>" aria-label="<?php echo $lang->get('admin_activity_expand'); ?>"><i class="fa-solid fa-arrow-up-right-from-square pointer"></i></button>
                                            <div class="dropdown d-inline-block">
                                                <button type="button" class="btn-link border-0 bg-transparent p-0 mr-2" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="<?php echo $lang->get('admin_activity_settings'); ?>" aria-label="<?php echo $lang->get('admin_activity_settings'); ?>"><i class="fa-solid fa-gear pointer"></i></button>
                                                <div class="dropdown-menu dropdown-menu-right activity-settings p-3" style="width:280px; max-width:calc(100vw - 32px);">
                                                    <?php adminActivityCategoryControls($lang, (int) ($SETTINGS['enable_kb'] ?? 0) === 1, 'compact'); ?>
                                                </div>
                                            </div>
                                            <span class="badge badge-warning" id="activity-refresh-countdown">10s</span>
                                        </div>
                                    </div>
                                    <div class="card-body p-0" style="max-height: 350px; overflow-y: auto;">
                                        <ul class="list-group list-group-flush" id="live-activity-list" aria-live="off">
                                            <li class="list-group-item text-center text-muted">
                                                <i class="fas fa-sync fa-spin"></i> <?php echo $lang->get('loading'); ?>
                                            </li>
                                        </ul>
                                    </div>
                                    <div class="card-footer clearfix">
                                        <span class="small text-muted activity-failed-count" id="activity-failed-count"></span>
                                        <span class="small text-danger d-block" id="activity-error" role="status" style="display:none;"></span>
                                        <a href="index.php?page=utilities.logs#journals" class="btn btn-sm btn-warning float-right">
                                            <?php echo $lang->get('view_all_logs'); ?>
                                        </a>
                                    </div>
                                    <div class="overlay" id="loading-activity" style="display:none;">
                                        <i class="fas fa-sync fa-spin"></i>
                                    </div>
                                </div>
                            </div>
                            
                        </div>

<?php
// Get server information
$serverVersionFull = DB::serverVersion();
$dbType = (stripos($serverVersionFull, 'MariaDB') !== false) ? 'MariaDB' : 'MySQL';
$versionParts = explode('-', $serverVersionFull);
$dbVersion = $versionParts[0];

// Get database size
$dbSize = DB::queryFirstField(
    "SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size 
    FROM information_schema.TABLES 
    WHERE table_schema = DATABASE()"
);
$dbSizeFormatted = strval($dbSize ?? '0') . ' MB';

// Get other PHP info
$phpVersion = phpversion();
$memoryLimit = ini_get('memory_limit');
$memoryUsage = round(memory_get_usage() / 1024, 2) . ' KB';
$maxExecutionTime = ini_get('max_execution_time') . 's';
$maxUploadSize = ini_get('upload_max_filesize');

// Get OS info
$osInfo = php_uname('s') . ' ' . php_uname('r');

// Get timezone
$timezone = date_default_timezone_get();
$serverTime = date('H:i:s');

?>

                        <!-- Server Information Row -->
                        <div class="row">
                            <div class="col-lg-12">
                                <div class="card card-info">
                                    <div class="card-header">
                                        <h3 class="card-title">
                                            <i class="fas fa-server"></i> 
                                            Server Information
                                        </h3>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <!-- System & Network -->
                                            <div class="col-lg-3 col-md-6 col-sm-12">
                                                <h6 class="text-muted mb-3">
                                                    <i class="fas fa-desktop text-info"></i> System & Network
                                                </h6>
                                                <div class="mb-2">
                                                    <i class="fab fa-linux text-primary"></i>
                                                    <small class="text-muted">OS:</small>
                                                    <span class="float-right"><strong><?php echo $osInfo; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-globe" id="internet-status-icon"></i>
                                                    <small class="text-muted">Internet:</small>
                                                    <span class="float-right">
                                                        <span class="badge" id="internet-status-badge">
                                                            <i class="fas" id="internet-status-check"></i>
                                                            <span id="internet-status-text">...</span>
                                                        </span>
                                                    </span>
                                                </div>
                                            </div>
                                            
                                            <!-- PHP Configuration -->
                                            <div class="col-lg-3 col-md-6 col-sm-12">
                                                <h6 class="text-muted mb-3">
                                                    <i class="fab fa-php text-info"></i> PHP Configuration
                                                </h6>
                                                <div class="mb-2">
                                                    <i class="fas fa-code text-primary"></i>
                                                    <small class="text-muted">Version:</small>
                                                    <span class="float-right"><strong><?php echo $phpVersion; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-memory text-warning"></i>
                                                    <small class="text-muted">Memory limit:</small>
                                                    <span class="float-right"><strong><?php echo $memoryLimit; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-chart-area text-success"></i>
                                                    <small class="text-muted">Memory usage:</small>
                                                    <span class="float-right"><strong><?php echo $memoryUsage; ?></strong></span>
                                                </div>
                                            </div>
                                            
                                            <!-- PHP Limits -->
                                            <div class="col-lg-3 col-md-6 col-sm-12">
                                                <h6 class="text-muted mb-3">
                                                    <i class="fas fa-sliders-h text-info"></i> PHP Limits
                                                </h6>
                                                <div class="mb-2">
                                                    <i class="fas fa-clock text-warning"></i>
                                                    <small class="text-muted">Max execution:</small>
                                                    <span class="float-right"><strong><?php echo $maxExecutionTime; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-file-upload text-primary"></i>
                                                    <small class="text-muted">Max upload:</small>
                                                    <span class="float-right"><strong><?php echo $maxUploadSize; ?></strong></span>
                                                </div>
                                            </div>
                                            
                                            <!-- Database & Time -->
                                            <div class="col-lg-3 col-md-6 col-sm-12">
                                                <h6 class="text-muted mb-3">
                                                    <i class="fas fa-database text-info"></i> Database & Time
                                                </h6>
                                                <div class="mb-2">
                                                    <i class="fas fa-server text-success"></i>
                                                    <small class="text-muted"><?php echo $dbType; ?>:</small>
                                                    <span class="float-right"><strong><?php echo $dbVersion; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-hdd text-warning"></i>
                                                    <small class="text-muted">DB size:</small>
                                                    <span class="float-right"><strong><?php echo $dbSizeFormatted; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-clock text-primary"></i>
                                                    <small class="text-muted">Server time:</small>
                                                    <span class="float-right"><strong><?php echo $serverTime; ?></strong></span>
                                                </div>
                                                <div class="mb-2">
                                                    <i class="fas fa-map-marker-alt text-danger"></i>
                                                    <small class="text-muted">Timezone:</small>
                                                    <span class="float-right"><strong><?php echo $timezone; ?></strong></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Support TeamPass: free visibility actions + funding -->
                        <div class="row">
                            <div class="col-lg-12">
                                <div class="card card-outline card-primary" id="tp-community-card">
                                    <div class="card-header">
                                        <h3 class="card-title">
                                            <i class="fas fa-heart text-danger mr-1"></i>
                                            <?php echo $lang->get('admin_support_teampass'); ?>
                                        </h3>
                                        <div class="card-tools">
                                            <button type="button" class="btn btn-tool" id="tp-community-hide">
                                                <i class="far fa-clock mr-1"></i><?php echo $lang->get('community_hide_6_months'); ?>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-lg-8">
                                                <h5 class="mb-1"><?php echo $lang->get('community_visibility_heading'); ?></h5>
                                                <p class="text-muted"><?php echo $lang->get('community_visibility_intro'); ?></p>
                                                <div class="small text-uppercase font-weight-bold text-muted mb-2">
                                                    <?php echo $lang->get('community_visibility_free_label'); ?>
                                                </div>
                                                <ul class="list-group" id="tp-community-platforms">
                                                    <?php foreach ($communityPlatforms as $platform) {
                                                        $platformKey = 'community_' . $platform['id']; ?>
                                                    <li class="list-group-item d-flex flex-wrap align-items-center" data-platform="<?php echo $platform['id']; ?>">
                                                        <span class="tp-community-icon mr-3"><i class="<?php echo $platform['icon']; ?>" aria-hidden="true"></i></span>
                                                        <div class="flex-grow-1 mr-3">
                                                            <strong><?php echo $lang->get($platformKey . '_action'); ?></strong>
                                                            <span class="text-muted"><?php echo sprintf($lang->get('community_on_platform'), $platform['name']); ?></span>
                                                            <div class="small text-muted"><?php echo $lang->get($platformKey . '_desc'); ?></div>
                                                        </div>
                                                        <a href="<?php echo $platform['url']; ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary tp-community-go">
                                                            <?php echo $lang->get($platformKey . '_cta'); ?><i class="fas fa-external-link-alt fa-xs ml-2" aria-hidden="true"></i>
                                                        </a>
                                                        <button type="button" class="btn btn-link text-success font-weight-bold tp-community-undo d-none"
                                                            title="<?php echo htmlspecialchars($lang->get('community_undo_title'), ENT_QUOTES, 'UTF-8'); ?>">
                                                            <i class="fas fa-check mr-1"></i><?php echo $lang->get('community_done'); ?>
                                                        </button>
                                                    </li>
                                                    <?php } ?>
                                                </ul>
                                                <p class="text-success font-weight-bold mt-2 mb-0 d-none" id="tp-community-all-done">
                                                    <?php echo $lang->get('community_all_done'); ?>
                                                </p>
                                            </div>
                                            <div class="col-lg-4 mt-3 mt-lg-0">
                                                <div class="tp-community-fund rounded p-3">
                                                    <h5><?php echo $lang->get('community_fund_heading'); ?></h5>
                                                    <p class="text-muted"><?php echo $lang->get('community_fund_text'); ?></p>
                                                    <a href="https://github.com/sponsors/nilsteampassnet" target="_blank" rel="noopener noreferrer" class="btn btn-danger btn-block">
                                                        <i class="fab fa-github mr-1"></i><?php echo $lang->get('admin_support_github_sponsors'); ?>
                                                    </a>
                                                    <a href="https://www.paypal.com/donate/?hosted_button_id=XUVWYJ7J92X6L" target="_blank" rel="noopener noreferrer" class="btn btn-primary btn-block">
                                                        <i class="fab fa-paypal mr-1"></i><?php echo $lang->get('admin_support_paypal'); ?>
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer small text-muted">
                                        <i class="fas fa-lock mr-1"></i><?php echo $lang->get('community_privacy_note'); ?>
                                    </div>
                                </div>
                                <div class="card d-none" id="tp-community-hidden">
                                    <div class="card-body py-2 small text-muted">
                                        <?php echo $lang->get('community_hidden_notice'); ?>
                                        <button type="button" class="btn btn-link btn-sm" id="tp-community-show"><?php echo $lang->get('community_show_again'); ?></button>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                    </div>
                    
                </div>
            </div>
        </div>
        
    </div>
</section>

<?php if ($maintenance['enabled'] === true && $maintenance['lock'] === '') { ?>
<div class="modal fade" id="tp-maintenance-modal" tabindex="-1" role="dialog" aria-labelledby="tp-maintenance-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="tp-maintenance-modal-title"><?php echo $lang->get('admin_dashboard_maintenance_confirm_title'); ?></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="<?php echo $lang->get('close'); ?>"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body"><?php echo $lang->get('admin_dashboard_maintenance_confirm_text'); ?></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo $lang->get('cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="tp-maintenance-confirm"><?php echo $lang->get('admin_dashboard_maintenance_confirm_action'); ?></button>
            </div>
        </div>
    </div>
</div>
<?php } ?>

<!-- Expanded administrator activity -->
<div class="modal fade" id="activity-modal" tabindex="-1" role="dialog" aria-labelledby="activity-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="activity-modal-title"><?php echo $lang->get('live_activity'); ?></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="<?php echo $lang->get('close'); ?>"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="px-3 pt-3 border-bottom">
                <div class="d-flex flex-wrap align-items-center mb-2">
                    <label for="activity-minutes" class="mr-2 mb-0"><?php echo $lang->get('admin_activity_period'); ?></label>
                    <select id="activity-minutes" class="custom-select custom-select-sm w-auto mr-2">
                        <?php foreach ([5, 15, 30] as $minutes) { ?>
                        <option value="<?php echo $minutes; ?>"><?php echo str_replace('#minutes#', (string) $minutes, $lang->get('admin_activity_last_minutes')); ?></option>
                        <?php } ?>
                    </select>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="activity-modal-refresh"><?php echo $lang->get('refresh'); ?></button>
                </div>
                <div class="d-flex flex-wrap"><?php adminActivityCategoryControls($lang, (int) ($SETTINGS['enable_kb'] ?? 0) === 1, 'expanded'); ?></div>
                <button type="button" class="btn btn-sm btn-outline-danger activity-failed-count mb-2" id="activity-modal-failed-count" title="<?php echo $lang->get('admin_activity_show_failures'); ?>"></button>
                <button type="button" class="btn btn-sm btn-primary mb-2" id="activity-new-events" style="display:none;"></button>
                <p class="small text-muted mb-2"><?php echo $lang->get('admin_activity_refresh_hint'); ?></p>
            </div>
            <div class="modal-body p-0" id="activity-modal-scroll" style="min-height:120px;">
                <ul class="list-group list-group-flush" id="activity-modal-list" aria-live="off"></ul>
                <div class="text-center p-2" id="activity-modal-loading" role="status" style="display:none;"><i class="fas fa-sync fa-spin"></i> <?php echo $lang->get('loading'); ?></div>
            </div>
            <div class="modal-footer d-block">
                <span class="small text-danger d-block mb-2" id="activity-modal-error" role="status" style="display:none;"></span>
                <div class="d-flex flex-wrap justify-content-between">
                    <button type="button" class="btn btn-outline-secondary mb-1" id="activity-load-older" style="display:none;"><?php echo $lang->get('admin_activity_load_older'); ?></button>
                    <a href="index.php?page=utilities.logs#journals" class="btn btn-warning mb-1"><?php echo $lang->get('view_all_logs'); ?></a>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Info Modal -->
<div class="modal fade" id="info-modal" tabindex="-1" role="dialog" aria-labelledby="info-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header bg-info">
                <h5 class="modal-title" id="info-modal-title">
                    <i class="fas fa-info-circle"></i> <?php echo $lang->get('information'); ?>
                </h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body" id="info-modal-body">
                <!-- Content will be inserted here -->
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">
                    <i class="fas fa-times"></i> <?php echo $lang->get('close'); ?>
                </button>
            </div>
        </div>
    </div>
</div>
