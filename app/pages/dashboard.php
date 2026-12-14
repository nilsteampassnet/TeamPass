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
 * @file      dashboard.php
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
require_once __DIR__ . '/../sources/main.functions.php';
// init
$session = SessionManager::getSession();
$request = SymfonyRequest::createFromGlobals();
loadClasses('DB');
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
if (
    $checkUserAccess->checkSession() === false
    || $checkUserAccess->userAccessPage('dashboard') === false
    || (int) ($SETTINGS['security_dashboard_enabled'] ?? 0) !== 1
    // Admins have no access to items: the Security posture dashboard does not apply to them.
    || (int) $session->get('user-admin') === 1
) {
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
?>

<!-- Content Header (Page header) -->
<div class="content-header">
    <div class="container-fluid">
        <div class="row mb-2">
            <div class="col-sm-6">
                <h1 class="m-0 text-dark"><i class="fa-solid fa-shield-halved mr-2"></i><?php echo $lang->get('security_dashboard'); ?><a
                        href="#" id="dashboard-page-info" class="dashboard-title-help text-muted ml-2"
                        role="button" tabindex="0" onclick="return false;"
                        title="<?php echo htmlspecialchars($lang->get('security_dashboard_desc'), ENT_QUOTES, 'UTF-8'); ?>"><i
                        class="fa-regular fa-circle-question"></i></a></h1>
            </div>
        </div>
    </div>
</div>

<style>
    .dashboard-card { transition: box-shadow .15s ease, transform .15s ease; }
    .dashboard-card .small-box-footer { background: rgba(0, 0, 0, .12); }
    .dashboard-card.active-filter { box-shadow: 0 0 0 3px rgba(0, 0, 0, .5) inset; transform: translateY(-2px); }
    .dashboard-card-loader { position: absolute; top: 6px; right: 10px; z-index: 5; display: none; color: rgba(255, 255, 255, .9); font-size: .9rem; }
    .dashboard-card.loading .dashboard-card-loader { display: block; }
    /* F10 Personal Security Score gauge (CSS-only, no external library). */
    .score-gauge {
        --score-gauge-track: #e9ecef;
        width: 130px;
        height: 130px;
        border-radius: 50%;
        margin: 0 auto;
        display: flex;
        align-items: center;
        justify-content: center;
        background: conic-gradient(
            var(--score-gauge-color, #adb5bd) var(--score-gauge-angle, 0deg),
            var(--score-gauge-track) var(--score-gauge-angle, 0deg)
        );
        transition: background .4s ease;
    }
    .score-gauge-inner { width: 100px; height: 100px; border-radius: 50%; background: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; }
    .score-gauge-value { font-size: 2.1rem; font-weight: 700; line-height: 1; }
    .score-gauge-max { font-size: .75rem; }
    .dark-mode .score-gauge { --score-gauge-track: #4b545c; }
    .dark-mode .score-gauge-inner { background-color: #343a40; }
    .score-band-excellent { background-color: #28a745; color: #fff; }
    .score-band-good { background-color: #20c997; color: #fff; }
    .score-band-fair { background-color: #ffc107; color: #212529; }
    .score-band-poor { background-color: #dc3545; color: #fff; }
    /* Wider, left-aligned tooltips for the score methodology and the page help. */
    .dashboard-score-tooltip .tooltip-inner,
    .dashboard-help-tooltip .tooltip-inner { max-width: 320px; text-align: left; }
    /* Help icon inside the page title: keep it discreet, not sized like the h1. */
    .dashboard-title-help { font-size: 1rem; vertical-align: middle; }
    .dashboard-title-help:hover, .dashboard-title-help:focus { text-decoration: none; }
    /* Flagged-items filter bar: the three controls must stay on one line. A deep folder
       path would otherwise size the select to its longest option and push the sort away. */
    .dashboard-filter-bar { background-color: rgba(0, 0, 0, .02); }
    .dashboard-filter-search { width: 260px; }
    /* Width paired with the 60-char cap in dashboardShortenPath(). */
    #dashboard-folder-filter { max-width: 400px; text-overflow: ellipsis; }
    @media (max-width: 575px) {
        .dashboard-filter-search { width: 100%; }
        #dashboard-folder-filter { max-width: 100%; }
    }
    /* Anchor for the loading overlay; min-height keeps the spinner visible on a short list. */
    #dashboard-list-wrapper { position: relative; min-height: 120px; }
    /* Explicit class toggle: the AdminLTE overlay is display:flex, which an inline
       style="display:none" plus jQuery .show() would turn into display:block. */
    #dashboard-list-overlay { display: none; }
    #dashboard-list-overlay.is-visible { display: flex; }
    /* Stale rows stay readable but visibly inactive while the next page is loading. */
    .dashboard-list-loading #dashboard-flagged-tbody { opacity: .45; }
</style>

<!-- Main content -->
<section class="content">
    <div class="container-fluid">

        <!-- My security posture -->
        <div class="card card-outline card-primary">
            <div class="card-header">
                <h3 class="card-title"><i class="fa-solid fa-user-shield mr-2"></i><?php echo $lang->get('security_dashboard_my_posture'); ?></h3>
                <div class="card-tools">
                    <span class="mr-3 text-muted small">
                        <?php echo $lang->get('security_dashboard_last_scan'); ?>:
                        <span id="dashboard-last-scan"><?php echo $lang->get('security_dashboard_never'); ?></span>
                    </span>
                    <?php if ((int) ($SETTINGS['hibp_enabled'] ?? 0) === 1) { ?>
                    <label class="mr-2 small mb-0"><input type="checkbox" id="dashboard-include-hibp"> <?php echo $lang->get('security_dashboard_scan_hibp'); ?></label>
                    <?php } ?>
                    <button type="button" class="btn btn-sm btn-primary" id="dashboard-scan-btn">
                        <i class="fa-solid fa-magnifying-glass-chart mr-1"></i><?php echo $lang->get('security_dashboard_scan_button'); ?>
                    </button>
                </div>
            </div>
            <div class="card-body">
                <!-- F10: Personal Security Score (hero) -->
                <div class="row mb-4 align-items-center" id="dashboard-score-wrap">
                    <div class="col-md-4 col-12 text-center mb-3 mb-md-0">
                        <div class="score-gauge" id="dashboard-score-gauge">
                            <div class="score-gauge-inner">
                                <span class="score-gauge-value" id="dashboard-score-value">—</span>
                                <span class="score-gauge-max text-muted">/ 100</span>
                            </div>
                        </div>
                        <div class="mt-2">
                            <span class="badge badge-pill score-band-poor" id="dashboard-score-band" style="display:none;"></span>
                        </div>
                        <div class="mt-1 small" id="dashboard-score-delta" style="display:none;"></div>
                        <p class="text-muted small mt-2 mb-0" id="dashboard-score-hint" style="display:none;"></p>
                        <p class="mt-2 mb-0">
                            <a href="#" id="dashboard-score-info" class="text-muted small" role="button" tabindex="0" onclick="return false;">
                                <i class="fa-solid fa-circle-info mr-1"></i><?php echo $lang->get('security_score_how_calculated'); ?>
                            </a>
                        </p>
                    </div>
                    <div class="col-md-8 col-12">
                        <h5 class="mb-2"><i class="fa-solid fa-list-ol mr-2"></i><?php echo $lang->get('security_score_top3'); ?></h5>
                        <ul class="list-unstyled mb-2" id="dashboard-score-top3">
                            <li class="text-muted"><?php echo $lang->get('security_score_all_good'); ?></li>
                        </ul>
                        <a href="#" id="dashboard-score-fix" class="btn btn-sm btn-outline-danger" style="display:none;">
                            <i class="fa-solid fa-wrench mr-1"></i><?php echo $lang->get('security_nudges_fix_worst'); ?>
                        </a>
                    </div>
                </div>

                <!-- Scan progress -->
                <div id="dashboard-progress-wrap" class="progress mb-3" style="display:none;">
                    <div id="dashboard-progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" role="progressbar" style="width:0%;">0%</div>
                </div>

                <!-- Indicator cards -->
                <div class="row" id="dashboard-cards">
                    <?php
                    $cards = [
                        ['key' => 'weak', 'icon' => 'fa-thermometer-empty', 'color' => 'bg-warning'],
                        ['key' => 'unassessed', 'icon' => 'fa-circle-question', 'color' => 'bg-secondary'],
                        ['key' => 'reused', 'icon' => 'fa-clone', 'color' => 'bg-warning'],
                        ['key' => 'breached', 'icon' => 'fa-triangle-exclamation', 'color' => 'bg-danger'],
                        ['key' => 'overdue', 'icon' => 'fa-clock-rotate-left', 'color' => 'bg-warning'],
                        ['key' => 'no_expiry', 'icon' => 'fa-hourglass-end', 'color' => 'bg-info'],
                        ['key' => 'overshared', 'icon' => 'fa-users', 'color' => 'bg-info'],
                        ['key' => 'orphaned', 'icon' => 'fa-link-slash', 'color' => 'bg-secondary'],
                    ];
                    foreach ($cards as $c) {
                        echo '
                    <div class="col-lg-3 col-6">
                        <div class="small-box ' . $c['color'] . ' dashboard-card" data-flag="' . $c['key'] . '" style="cursor:pointer;" title="' . $lang->get('security_dashboard_filter') . '">
                            <div class="dashboard-card-loader"><i class="fa-solid fa-circle-notch fa-spin"></i></div>
                            <div class="inner">
                                <h3 id="dashboard-count-' . $c['key'] . '">0</h3>
                                <p>' . $lang->get('security_dashboard_' . $c['key']) . '</p>
                            </div>
                            <div class="icon"><i class="fa-solid ' . $c['icon'] . '"></i></div>
                            <span class="small-box-footer">' . $lang->get('security_dashboard_filter') . ' <i class="fa-solid fa-filter ml-1"></i></span>
                        </div>
                    </div>';
                    }
                    ?>
                </div>
                <p class="text-muted small mb-0">
                    <?php echo $lang->get('security_dashboard_total_items'); ?>:
                    <strong id="dashboard-total-items">0</strong>
                </p>
            </div>
        </div>

        <!-- Flagged items list -->
        <div class="card card-outline card-secondary" id="dashboard-list-card">
            <div class="card-header">
                <h3 class="card-title"><i class="fa-solid fa-list-check mr-2"></i><?php echo $lang->get('security_dashboard_flagged_items'); ?>
                    <span id="dashboard-active-flag" class="badge badge-secondary ml-2" style="display:none;"></span>
                </h3>
                <div class="card-tools">
                    <span class="text-muted small mr-2" id="dashboard-list-summary"></span>
                    <button type="button" id="dashboard-clear-filter" class="btn btn-sm btn-default" style="display:none;">
                        <i class="fa-solid fa-xmark mr-1"></i><?php echo $lang->get('security_dashboard_clear_filter'); ?>
                    </button>
                </div>
            </div>
            <!-- Filter bar: free text + grouping + sort. -->
            <div class="card-body py-2 border-bottom dashboard-filter-bar">
                <div class="form-inline">
                    <div class="input-group input-group-sm mr-2 mb-1 dashboard-filter-search">
                        <div class="input-group-prepend">
                            <span class="input-group-text"><i class="fa-solid fa-magnifying-glass"></i></span>
                        </div>
                        <input type="text" id="dashboard-text-filter" class="form-control form-control-sm no-save"
                            autocomplete="off" placeholder="<?php echo $lang->get('security_dashboard_search_placeholder'); ?>">
                        <div class="input-group-append" id="dashboard-text-clear-wrap" style="display:none;">
                            <button type="button" class="btn btn-default" id="dashboard-text-clear" title="<?php echo $lang->get('security_dashboard_clear_filter'); ?>">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>
                    </div>
                    <select id="dashboard-folder-filter" class="form-control form-control-sm no-save mr-2 mb-1" style="width:auto;">
                        <option value="0"><?php echo $lang->get('security_dashboard_all_groupings'); ?></option>
                    </select>
                    <label class="text-muted small mb-1 mr-1" for="dashboard-sort"><?php echo $lang->get('security_dashboard_sort'); ?></label>
                    <select id="dashboard-sort" class="form-control form-control-sm no-save mb-1" style="width:auto;">
                        <option value="severity"><?php echo $lang->get('security_dashboard_sort_severity'); ?></option>
                        <option value="oldest"><?php echo $lang->get('security_dashboard_sort_oldest'); ?></option>
                        <option value="label"><?php echo $lang->get('security_dashboard_sort_label'); ?></option>
                        <option value="folder"><?php echo $lang->get('security_dashboard_sort_folder'); ?></option>
                    </select>
                </div>
            </div>
            <!-- The overlay wraps the table only, so the filter controls above stay usable
                 while a slow folder/flag query is running. -->
            <div class="overlay-wrapper" id="dashboard-list-wrapper">
                <div class="card-body p-0">
                    <table class="table table-sm table-hover mb-0">
                        <thead>
                            <tr>
                                <th><?php echo $lang->get('security_dashboard_item'); ?></th>
                                <th><?php echo $lang->get('security_dashboard_location'); ?></th>
                                <th class="text-nowrap"><?php echo $lang->get('security_dashboard_last_change'); ?></th>
                                <th><?php echo $lang->get('security_dashboard_issues'); ?></th>
                            </tr>
                        </thead>
                        <tbody id="dashboard-flagged-tbody">
                            <tr><td colspan="4" class="text-center text-muted p-3"><?php echo $lang->get('security_dashboard_no_issues'); ?></td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="overlay" id="dashboard-list-overlay">
                    <i class="fa-solid fa-2x fa-circle-notch fa-spin"></i>
                </div>
            </div>
            <div class="card-footer text-center" id="dashboard-load-more-wrap" style="display:none;">
                <button type="button" class="btn btn-sm btn-default" id="dashboard-load-more-btn">
                    <i class="fa-solid fa-chevron-down mr-1"></i><?php echo $lang->get('security_dashboard_load_more'); ?>
                    <span class="badge badge-secondary ml-1" id="dashboard-load-more-count">0</span>
                </button>
            </div>
        </div>

    </div>
</section>
<!-- /.content -->
